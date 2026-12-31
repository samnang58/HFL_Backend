#!/usr/bin/env python3
"""Seal a tested release or validate its offline deployment prerequisites."""
import argparse
import gzip
import hashlib
import json
import re
import runpy
import stat
import sys
import tarfile
import zlib
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import urlsplit

release = runpy.run_path(str(Path(__file__).with_name("hfl-release-manifest.py")))
ReleaseError = release["ReleaseError"]
require = release["require"]
load_json = release["load_json"]
canonical_json = release["canonical_json"]

FILES = (
    "release-manifest.json", "compose.production.yml", "compose-images.json",
    "image-evidence.tsv", "images.tar",
)
RECEIPT = "handoff.json"
CONFIG_KEYS = {
    "HFL_APP_URL", "HFL_APP_ENV_FILE", "HFL_MYSQL_ENV_FILE", "HFL_MYSQL_TLS_DIR",
}
BACKUP_FILES = ("snapshot.sql.gz.age", "artifact.sha256", "schema.sha256")
SHA256 = r"[0-9a-f]{64}"
UTC_TIME = r"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ"
OCI_SUBJECT = "io.containerd.manifest.subject"
OCI_ATTESTATION = "application/vnd.docker.attestation.manifest.v1+json"
OCI_STATEMENT_LIMIT = 128 * 1024 * 1024


def sha256(stream):
    digest = hashlib.sha256()
    for chunk in iter(lambda: stream.read(1024 * 1024), b""):
        digest.update(chunk)
    return digest.hexdigest()


def regular_file(path):
    info = path.lstat()
    require(stat.S_ISREG(info.st_mode) and info.st_size > 0, "expected a nonempty regular file")
    return info


def file_digest(path):
    regular_file(path)
    with path.open("rb") as stream:
        return sha256(stream)


def parse_json(data):
    def unique_object(pairs):
        result = {}
        for key, value in pairs:
            require(key not in result, "duplicate JSON field")
            result[key] = value
        return result

    return json.loads(data, object_pairs_hook=unique_object)


def trusted_json(path, expected_sha256, label):
    regular_file(path)
    with path.open("rb") as stream:
        data = stream.read(1024 * 1024 + 1)
    require(len(data) <= 1024 * 1024, f"{label} exceeds the metadata size limit")
    require(re.fullmatch(SHA256, expected_sha256) and hashlib.sha256(data).hexdigest() == expected_sha256,
            f"{label} checksum differs")
    return parse_json(data)


def read_bundle_manifest(bundle, backend, frontend):
    manifest_path, compose, config, evidence, _ = (bundle / name for name in FILES)
    manifest = load_json(manifest_path)
    expected = release["build_manifest"](
        backend, frontend, compose, load_json(config), release["read_evidence"](evidence),
    )
    require(canonical_json(manifest) == canonical_json(expected),
            "release manifest does not match the tested revisions, images, or Compose configuration")
    return expected


def archive_hash(archive, members, name, *, layer=False):
    member = members.get(name)
    require(member is not None and member.isfile(), "archive references a missing image file")
    with archive.extractfile(member) as stream:
        if layer and stream.peek(2).startswith(b"\x1f\x8b"):
            with gzip.GzipFile(fileobj=stream) as uncompressed:
                return sha256(uncompressed)
        return sha256(stream)


def archive_json(archive, members, name, *, limit=10 * 1024 * 1024, kind="image archive metadata"):
    member = members.get(name)
    require(member is not None and member.isfile(), f"missing {kind}")
    require(member.size <= limit, f"{kind} exceeds its size limit ({member.size} bytes)")
    with archive.extractfile(member) as stream:
        return parse_json(stream.read())


def layer_digest(archive, members, cache, name):
    if name not in cache:
        cache[name] = "sha256:" + archive_hash(archive, members, name, layer=True)
    return cache[name]


def verify_oci_index(archive, members, images, layer_hashes, platform):
    if "index.json" not in members and "oci-layout" not in members:
        require(all(platform_digest is None for _, _, platform_digest in images.values()),
                "archive is missing the tested OCI platform manifests")
        return
    require(archive_json(archive, members, "oci-layout") == {"imageLayoutVersion": "1.0.0"},
            "invalid OCI image layout")
    seen = set()
    attestations = set()
    raw_hashes = {}
    remaining_descriptors = 256
    tested_manifests = {digest for _, _, digest in images.values() if digest is not None}

    def blob(descriptor):
        require(isinstance(descriptor, dict) and not descriptor.get("urls"), "invalid OCI image descriptor")
        digest = descriptor.get("digest")
        require(isinstance(digest, str) and re.fullmatch(rf"sha256:{SHA256}", digest),
                "invalid OCI blob digest")
        path = "blobs/" + digest.replace(":", "/")
        member = members.get(path)
        require(member is not None and member.isfile() and member.size == descriptor.get("size"),
                "missing or mismatched OCI blob")
        if path not in raw_hashes:
            raw_hashes[path] = "sha256:" + archive_hash(archive, members, path)
        require(raw_hashes[path] == digest, "OCI blob checksum differs")
        return path

    def verify_attestation(descriptor, record, subject, names):
        artifact_type = record.get("artifactType")
        require(isinstance(subject, str) and subject in tested_manifests and not names
                and descriptor.get("platform") is None
                and descriptor.get("mediaType") == record.get("mediaType") == "application/vnd.oci.image.manifest.v1+json"
                and artifact_type in (None, OCI_ATTESTATION)
                and descriptor.get("artifactType", artifact_type) == artifact_type,
                "OCI referrer is not a non-runnable attestation for a tested manifest")
        target = record.get("subject")
        if target is not None or artifact_type == OCI_ATTESTATION:
            require(isinstance(target, dict) and target.get("digest") == subject,
                    "OCI attestation subject differs from the tested manifest")
            blob(target)
        layers = record.get("layers")
        require(isinstance(layers, list) and layers, "OCI attestation has no evidence blobs")
        for layer in layers:
            require(isinstance(layer, dict) and layer.get("mediaType") == "application/vnd.in-toto+json",
                    "OCI attestation contains an unsupported blob type")
            # Complete SBOMs are much larger than OCI indexes, manifests, and configs.
            statement = archive_json(archive, members, blob(layer),
                                     limit=OCI_STATEMENT_LIMIT, kind="OCI attestation statement")
            subjects = statement.get("subject") if isinstance(statement, dict) else None
            require(isinstance(subjects, list) and any(
                isinstance(item, dict) and isinstance(item.get("digest"), dict)
                and item["digest"].get("sha256") == subject.removeprefix("sha256:")
                for item in subjects
            ), "OCI attestation evidence does not name the tested subject")
        config = record.get("config")
        config_path = blob(config)
        if artifact_type == OCI_ATTESTATION:
            require(config.get("mediaType") == "application/vnd.oci.empty.v1+json"
                    and config.get("digest") == "sha256:" + hashlib.sha256(b"{}").hexdigest(),
                    "OCI attestation must have an empty non-image configuration")
        else:
            # Legacy BuildKit wraps in-toto statements in an unknown/unknown image config.
            expected = {"architecture": "unknown", "os": "unknown", "config": {},
                        "rootfs": {"type": "layers", "diff_ids": [layer["digest"] for layer in layers]}}
            require(config.get("mediaType") == "application/vnd.oci.image.config.v1+json"
                    and archive_json(archive, members, config_path) == expected,
                    "legacy OCI attestation configuration is not non-runnable")
        attestations.add(descriptor["digest"])

    def visit(descriptors, depth=0, names=()):
        nonlocal remaining_descriptors
        require(depth <= 4, f"OCI index depth {depth} exceeds the supported depth of 4")
        require(isinstance(descriptors, list) and descriptors,
                f"OCI index at depth {depth} has no descriptor list or an empty one")
        # A Docker export can refer to the same manifest by name and by ID.
        # Bound the entire traversal and still verify every reference's identity and tags.
        remaining_descriptors -= len(descriptors)
        require(remaining_descriptors >= 0, "OCI index exceeds the total descriptor limit of 256")
        for descriptor in descriptors:
            path = blob(descriptor)
            advertised_platform = descriptor.get("platform")
            require(advertised_platform is None or (isinstance(advertised_platform, dict)
                    and f'{advertised_platform.get("os")}/{advertised_platform.get("architecture")}' == platform),
                    f"OCI descriptor at depth {depth} differs from the tested platform")
            annotations = descriptor.get("annotations", {})
            require(isinstance(annotations, dict), "invalid OCI descriptor annotations")
            refs = names + tuple(annotations[key] for key in (
                "io.containerd.image.name", "org.opencontainers.image.ref.name",
            ) if key in annotations)
            record = archive_json(archive, members, path)
            require(isinstance(record, dict) and type(record.get("schemaVersion")) is int
                    and record["schemaVersion"] == 2,
                    "invalid OCI image manifest")
            if OCI_SUBJECT in annotations:
                verify_attestation(descriptor, record, annotations[OCI_SUBJECT], refs)
                continue
            if "manifests" in record:
                visit(record["manifests"], depth + 1, refs)
                continue
            config = blob(record.get("config"))
            image_id = "sha256:" + config.rsplit("/", 1)[1]
            require(image_id in images, f"OCI index points to an untested image at depth {depth}")
            tag, diff_ids, platform_digest = images[image_id]
            require(platform_digest is None or descriptor["digest"] == platform_digest,
                    "OCI platform manifest differs from the tested manifest")
            require(all(ref in (tag, f"docker.io/library/{tag}", tag.rsplit(":", 1)[1]) for ref in refs),
                    "OCI tag differs from the tested archive tag")
            oci_layers = record.get("layers")
            require(isinstance(oci_layers, list) and len(oci_layers) == len(diff_ids)
                    and [layer_digest(archive, members, layer_hashes, blob(layer)) for layer in oci_layers] == diff_ids,
                    "OCI layers differ from the tested Docker image")
            seen.add(image_id)

    index = archive_json(archive, members, "index.json")
    require(isinstance(index, dict), "OCI index root must be an object")
    version = index.get("schemaVersion")
    version_summary = "missing" if "schemaVersion" not in index else "unsupported"
    if type(version) is int and 0 <= version <= 99:
        version_summary = str(version)
    require(type(version) is int and version == 2, f"OCI index schemaVersion must be 2 (found {version_summary})")
    visit(index.get("manifests"))
    require(seen == images.keys(), "OCI index is missing tested images")
    if len(index["manifests"]) > len(images):
        print(f"Verified {len(index['manifests'])} OCI index references for {len(seen)} tested images "
              f"and {len(attestations)} non-runnable attestations.", file=sys.stderr)


def check_images(path, manifest):
    # Docker saves the upstream image under its local tag. The manifest keeps its tested
    # repository digest and binds this tag to the same image ID.
    expected = {
        ("mysql:8.4" if service == "hfl-db" else image["reference"]): image
        for service, image in manifest["services"].items()
    }
    with tarfile.open(path, mode="r:") as archive:
        members = {}
        for member in archive:
            name = member.name.rstrip("/")
            components = name.split("/")
            require(all(part not in ("", ".", "..") for part in components)
                    and "\\" not in name and (member.isdir() or (member.isfile() and member.name == name))
                    and name not in members,
                    "image archive contains an unsafe or duplicate entry")
            members[name] = member
        entries = archive_json(archive, members, "manifest.json")
        require(isinstance(entries, list) and len(entries) == len(expected),
                "image archive must contain every tested image exactly once")
        seen = set()
        layer_hashes = {}
        images = {}
        for entry in entries:
            require(isinstance(entry, dict), "invalid image archive entry")
            sources = entry.get("LayerSources") or {}
            require(isinstance(sources, dict) and all(
                isinstance(source, dict) and not source.get("urls") and not source.get("URLs")
                for source in sources.values()
            ), "external image layers are unsupported")
            tags = entry.get("RepoTags")
            require(isinstance(tags, list) and len(tags) == 1 and isinstance(tags[0], str),
                    "image archive must have one tag per tested image")
            tag = tags[0].removeprefix("docker.io/library/")
            require(tag in expected and tag not in seen,
                    "image archive has a missing, unexpected, or duplicate tag")
            seen.add(tag)
            config_name = entry.get("Config")
            require(isinstance(config_name, str), "missing archived image configuration")
            config_digest = "sha256:" + archive_hash(archive, members, config_name)
            platform_digest = expected[tag]["platform_manifest_digest"]
            require(platform_digest is not None or config_digest == expected[tag]["image_id"],
                    "archived configuration digest differs from the tested image ID")
            require(config_digest not in images, "archive reuses an image configuration across components")

            # Docker's image ID commits to the ordered uncompressed layer digests.
            config = archive_json(archive, members, config_name)
            require(isinstance(config, dict)
                    and f'{config.get("os")}/{config.get("architecture")}' == manifest["platform"],
                    "archived image configuration differs from the tested platform")
            rootfs = config.get("rootfs") if isinstance(config, dict) else None
            diff_ids = rootfs.get("diff_ids") if isinstance(rootfs, dict) else None
            layers = entry.get("Layers")
            require(isinstance(diff_ids, list) and isinstance(layers, list) and len(diff_ids) == len(layers),
                    "archived image is missing its tested layer list")
            for name, diff_id in zip(layers, diff_ids):
                require(isinstance(name, str), "invalid archived layer reference")
                require(layer_digest(archive, members, layer_hashes, name) == diff_id,
                        "archived image layer differs from the tested layer")
            images[config_digest] = (tag, diff_ids, platform_digest)
        verify_oci_index(archive, members, images, layer_hashes, manifest["platform"])


def read_private_environment(path, required):
    info = regular_file(path)
    require(not info.st_mode & 0o077, "environment file must be owner-only")
    found = set()
    for line in path.read_text(encoding="utf-8").splitlines():
        key, separator, value = line.strip().partition("=")
        key = key.removeprefix("export ").strip()
        if key in required:
            content = value.strip()
            require(key not in found and separator and content and not content.startswith("#")
                    and not re.fullmatch(r"""(?:''|"")\s*(?:#.*)?""", content),
                    "missing, empty, or duplicate required environment entry")
            found.add(key)
    require(found == required, "environment file is missing required entries")


def check_target(path, manifest, expected_sha256=None):
    regular_file(path)
    plan = (load_json(path) if expected_sha256 is None
            else trusted_json(path, expected_sha256, "target plan"))
    require(isinstance(plan, dict) and plan.keys() == {"platform", "compose_environment"},
            "invalid target plan")
    require(plan["platform"] == manifest["platform"], "target platform differs from the tested platform")
    env = plan["compose_environment"]
    images = manifest["compose"]["image_environment"]
    require(isinstance(env, dict) and env.keys() == CONFIG_KEYS | images.keys()
            and all(isinstance(value, str) and value for value in env.values()),
            "target plan is missing required Compose settings or has unexpected settings")
    require(all(env[key] == reference for key, reference in images.items()),
            "target Compose image references differ from the tested release")
    url = urlsplit(env["HFL_APP_URL"])
    require(url.scheme == "https" and url.hostname and url.username is None and url.password is None
            and (url.port is None or url.port > 0)
            and url.path in ("", "/") and not url.query and not url.fragment
            and "\\" not in env["HFL_APP_URL"]
            and not any(char.isspace() for char in env["HFL_APP_URL"]), "target requires a plain HTTPS origin")

    app_env = Path(env["HFL_APP_ENV_FILE"])
    mysql_env = Path(env["HFL_MYSQL_ENV_FILE"])
    tls = Path(env["HFL_MYSQL_TLS_DIR"])
    require(all(item.is_absolute() for item in (app_env, mysql_env, tls)),
            "target environment and TLS paths must be absolute")
    read_private_environment(app_env, {"APP_KEY", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD"})
    read_private_environment(mysql_env, {"MYSQL_DATABASE", "MYSQL_USER", "MYSQL_PASSWORD", "MYSQL_ROOT_PASSWORD"})
    for name in ("ca.crt", "server.crt", "server.key"):
        info = regular_file(tls / name)
        if name == "server.key":
            require(not info.st_mode & 0o077, "MySQL TLS key must be owner-only")
    return env["HFL_APP_URL"]


def check_backup(bundle, report, record, age_hours, now):
    require(isinstance(record, dict) and record.keys() == {
        "completed_at", "snapshot_sha256", "schema_sha256", "restore_status_sha256",
    }, "invalid trusted backup record")
    require(all(isinstance(record[key], str) and re.fullmatch(SHA256, record[key])
                for key in ("snapshot_sha256", "schema_sha256", "restore_status_sha256"))
            and isinstance(record["completed_at"], str) and re.fullmatch(UTC_TIME, record["completed_at"]),
            "invalid trusted backup digests or timestamp")
    completed = datetime.strptime(record["completed_at"], "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)
    oldest = now - timedelta(hours=age_hours)
    require(oldest <= completed <= now, "encrypted backup is stale or has a future timestamp")
    snapshot, checksum, schema = (bundle / name for name in BACKUP_FILES)
    regular_file(snapshot)
    regular_file(checksum)
    regular_file(schema)

    with snapshot.open("rb") as stream:
        require(stream.readline(32) == b"age-encryption.org/v1\n", "backup must be an age-encrypted snapshot")
        stream.seek(0)
        snapshot_sha256 = sha256(stream)
    expected = record["snapshot_sha256"] + "  snapshot.sql.gz.age\n"
    require(snapshot_sha256 == record["snapshot_sha256"] and checksum.read_text(encoding="utf-8") == expected,
            "encrypted backup checksum differs")
    require(schema.read_text(encoding="utf-8") == record["schema_sha256"] + "\n", "backup schema checksum differs")

    artifact = report / "artifact.sha256"
    status = report / "status"
    regular_file(artifact)
    regular_file(status)
    require(artifact.read_text(encoding="utf-8") == expected, "restore report refers to a different backup")
    status_bytes = status.read_bytes()
    require(hashlib.sha256(status_bytes).hexdigest() == record["restore_status_sha256"],
            "restore status differs from the trusted backup record")
    verified = re.fullmatch(rf"VERIFIED ({UTC_TIME})\ncolumn_metadata=matched\n", status_bytes.decode("utf-8"))
    require(verified, "backup requires a successful isolated restore report with a schema match")
    restored = datetime.strptime(verified[1], "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)
    require(completed <= restored <= now, "restore report time falls outside the backup window")
    return completed


def bundle_receipt(bundle, sealed):
    require(stat.S_ISDIR(bundle.lstat().st_mode), "handoff must be a local directory")
    allowed = set(FILES) | ({RECEIPT} if sealed else set())
    require({item.name for item in bundle.iterdir()} == allowed, "handoff contains missing or unexpected files")
    return {"schema_version": 1, "files": {name: file_digest(bundle / name) for name in FILES}}


def verify_bundle(bundle, receipt_sha256, backend, frontend):
    require(stat.S_ISDIR(bundle.lstat().st_mode), "handoff must be a local directory")
    expected = trusted_json(bundle / RECEIPT, receipt_sha256, "handoff receipt")
    require(canonical_json(bundle_receipt(bundle, sealed=True)) == canonical_json(expected),
            "handoff file checksums differ")
    manifest = read_bundle_manifest(bundle, backend, frontend)
    check_images(bundle / "images.tar", manifest)
    return manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest="mode", required=True)
    for mode in ("seal", "dry-run"):
        command = modes.add_parser(mode)
        command.add_argument("--bundle", type=Path, required=True)
        command.add_argument("--backend-revision", required=True)
        command.add_argument("--frontend-revision", required=True)
    dry_run = modes.choices["dry-run"]
    dry_run.add_argument("--handoff-sha256", required=True, help="Trusted receipt checksum from outside the bundle")
    dry_run.add_argument("--target", type=Path, required=True)
    dry_run.add_argument("--backup-dir", type=Path, required=True)
    dry_run.add_argument("--restore-report", type=Path, required=True)
    dry_run.add_argument("--backup-record", type=Path, required=True)
    dry_run.add_argument("--backup-record-sha256", required=True, help="Independently trusted backup record checksum")
    dry_run.add_argument("--max-backup-age-hours", type=int, default=30)
    args = parser.parse_args()
    try:
        receipt_path = args.bundle / RECEIPT
        if args.mode == "seal":
            receipt = bundle_receipt(args.bundle, sealed=False)
            manifest = read_bundle_manifest(args.bundle, args.backend_revision, args.frontend_revision)
            check_images(args.bundle / "images.tar", manifest)
            with receipt_path.open("x", encoding="utf-8", newline="\n") as output:
                output.write(canonical_json(receipt))
            print(file_digest(receipt_path))
        else:
            manifest = verify_bundle(args.bundle, args.handoff_sha256, args.backend_revision, args.frontend_revision)
            require(args.max_backup_age_hours > 0, "maximum backup age must be positive")
            check_target(args.target, manifest)
            backup_record = trusted_json(args.backup_record, args.backup_record_sha256, "backup record")
            check_backup(args.backup_dir, args.restore_report, backup_record,
                         args.max_backup_age_hours, datetime.now(timezone.utc))
            print("Release dry run passed. No services started.")
    except ReleaseError as error:
        print(f"Release handoff: {error}", file=sys.stderr)
        return 1
    except (OSError, ValueError, OverflowError, EOFError, tarfile.TarError, zlib.error):
        print("Release handoff: could not read or validate local inputs", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
