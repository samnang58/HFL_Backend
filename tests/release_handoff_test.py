import gzip
import hashlib
import io
import json
import os
import subprocess
import sys
import tarfile
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BACKEND = "a" * 40
FRONTEND = "b" * 40


def digest(data):
    return "sha256:" + hashlib.sha256(data).hexdigest()


def descriptor(data, media_type):
    return {"digest": digest(data), "size": len(data), "mediaType": media_type}


def platform_manifest(config, compressed_layer):
    return json.dumps({
        "schemaVersion": 2,
        "mediaType": "application/vnd.oci.image.manifest.v1+json",
        "config": descriptor(config, "application/vnd.oci.image.config.v1+json"),
        "layers": [descriptor(compressed_layer, "application/vnd.oci.image.layer.v1.tar+gzip")],
    }).encode()


class ReleaseHandoffTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.bundle = self.root / "release"
        self.bundle.mkdir()
        compose = self.bundle / "compose.production.yml"
        compose.write_bytes((ROOT / compose.name).read_bytes())
        self.mysql = "mysql@sha256:" + "1" * 64
        self.refs = {
            "hfl-db": self.mysql, "hfl-php": f"hfl-php:{BACKEND}",
            "hfl-backend": f"hfl-api:{BACKEND}", "hfl-frontend": f"hfl-frontend:{FRONTEND}",
        }
        profiles = {
            "hfl-telegram-worker": "telegram-worker", "hfl-waybill-worker": "china-waybills",
            "hfl-scheduler": "scheduler",
        }
        self.refs.update(dict.fromkeys(profiles, self.refs["hfl-php"]))
        self.images = {}
        self.payloads = {}
        for service in ("hfl-db", "hfl-php", "hfl-backend", "hfl-frontend"):
            layer = f"synthetic layer for {service}".encode()
            self.payloads[service] = layer
            config = json.dumps({
                "os": "linux", "architecture": "amd64",
                "config": {"Labels": {"org.opencontainers.image.revision":
                                      FRONTEND if service == "hfl-frontend" else BACKEND}},
                "rootfs": {"type": "layers", "diff_ids": [digest(layer)]},
            }).encode()
            self.images[service] = config
        config = self.bundle / "compose-images.json"
        config.write_text(json.dumps({"services": {
            service: {"image": ref, "pull_policy": "never",
                      "profiles": [profiles[service]] if service in profiles else []}
            for service, ref in self.refs.items()
        }}))
        self.manifest = self.bundle / "release-manifest.json"
        self.write_manifest()
        self.write_archive()

        self.app_env = self.root / "app.env"
        self.mysql_env = self.root / "mysql.env"
        self.app_env.write_text("APP_KEY=synthetic-key\nDB_DATABASE=synthetic\nDB_USERNAME=synthetic\n"
                                "DB_PASSWORD=synthetic-private-value\n")
        self.mysql_env.write_text("MYSQL_DATABASE=synthetic\nMYSQL_USER=synthetic\n"
                                  "MYSQL_PASSWORD=synthetic-private-value\nMYSQL_ROOT_PASSWORD=synthetic-root\n")
        self.app_env.chmod(0o600)
        self.mysql_env.chmod(0o600)
        tls = self.root / "tls"
        tls.mkdir()
        for name in ("ca.crt", "server.crt", "server.key"):
            (tls / name).write_text("synthetic TLS file")
            (tls / name).chmod(0o600)
        self.target = self.root / "target.json"
        self.plan = {
            "platform": "linux/amd64",
            "compose_environment": {
                **json.loads(self.manifest.read_text())["compose"]["image_environment"],
                "HFL_APP_URL": "https://hfl.example.invalid",
                "HFL_APP_ENV_FILE": str(self.app_env), "HFL_MYSQL_ENV_FILE": str(self.mysql_env),
                "HFL_MYSQL_TLS_DIR": str(tls),
            },
        }
        self.target.write_text(json.dumps(self.plan))
        self.backup = self.root / "hfl-Abc12345"
        self.backup.mkdir()
        self.report = self.backup / "verification-synthetic"
        self.report.mkdir()
        self.snapshot = self.backup / "snapshot.sql.gz.age"
        payload = b"age-encryption.org/v1\nsynthetic encrypted data\n"
        self.snapshot.write_bytes(payload)
        now = datetime.now(timezone.utc).replace(microsecond=0)
        created = (now - timedelta(minutes=5)).timestamp()
        os.utime(self.snapshot, (created, created))
        checksum = hashlib.sha256(payload).hexdigest() + "  snapshot.sql.gz.age\n"
        (self.backup / "artifact.sha256").write_text(checksum)
        (self.backup / "schema.sha256").write_text("2" * 64 + "\n")
        (self.report / "artifact.sha256").write_text(checksum)
        self.status = self.report / "status"
        self.status.write_text(now.strftime("VERIFIED %Y-%m-%dT%H:%M:%SZ\ncolumn_metadata=matched\n"))
        self.backup_record = self.root / "backup-record.json"
        self.record = {
            "completed_at": (now - timedelta(minutes=5)).strftime("%Y-%m-%dT%H:%M:%SZ"),
            "snapshot_sha256": hashlib.sha256(payload).hexdigest(),
            "schema_sha256": "2" * 64,
            "restore_status_sha256": hashlib.sha256(self.status.read_bytes()).hexdigest(),
        }
        self.write_backup_record()

    def write_backup_record(self):
        self.backup_record.write_text(json.dumps(self.record))
        self.backup_record_sha256 = hashlib.sha256(self.backup_record.read_bytes()).hexdigest()

    def write_manifest(self, *, containerd=False):
        evidence = self.bundle / "image-evidence.tsv"
        rows = []
        for service, ref in self.refs.items():
            component = service if service in self.images else "hfl-php"
            config = self.images[component]
            image_id, platform_digest = digest(config), "-"
            if containerd:
                layer = gzip.compress(self.payloads[component], mtime=0)
                platform_digest = digest(platform_manifest(config, layer))
                # MySQL was selected from a multi-platform index. The archive contains its platform manifest.
                image_id = self.mysql.split("@")[1] if component == "hfl-db" else platform_digest
            revision = {"hfl-db": "-", "hfl-frontend": FRONTEND}.get(service, BACKEND)
            rows.append("\t".join((service, ref, image_id, image_id, "linux/amd64", revision, platform_digest)))
        evidence.write_text("\n".join(rows) + "\n")
        self.manifest.unlink(missing_ok=True)
        result = subprocess.run(
            [sys.executable, str(ROOT / "scripts/hfl-release-manifest.py"), "create",
             "--manifest", str(self.manifest), "--compose-file", str(self.bundle / "compose.production.yml"),
             "--compose-config", str(self.bundle / "compose-images.json"), "--evidence", str(evidence),
             "--backend-revision", BACKEND, "--frontend-revision", FRONTEND],
            capture_output=True, text=True,
        )
        self.assertEqual(result.returncode, 0, result.stderr)

    def write_archive(self, *, swap=None, tamper_layer=False, unsafe=False, oci=False, oci_swap=False,
                      tamper_config=False, oci_index=None):
        with tarfile.open(self.bundle / "images.tar", "w") as archive:
            def add(name, data):
                member = tarfile.TarInfo(name)
                member.size = len(data)
                archive.addfile(member, io.BytesIO(data))

            entries = []
            oci_images = []
            blobs = set()

            def add_blob(data):
                checksum = digest(data)
                name = "blobs/" + checksum.replace(":", "/")
                if name not in blobs:
                    add(name, data)
                    blobs.add(name)
                return name

            for service, original in self.images.items():
                config = self.images[swap] if swap and service == "hfl-db" else original
                if tamper_config and service == "hfl-db":
                    config += b"\n"
                layer = self.payloads[service]
                if tamper_layer and service == "hfl-php":
                    layer += b"tampered"
                tag = "mysql:8.4" if service == "hfl-db" else self.refs[service]
                if oci:
                    compressed = gzip.compress(layer, mtime=0)
                    config_name, layer_name = add_blob(config), add_blob(compressed)
                    oci_config = config + b"\n" if oci_swap and service == "hfl-db" else config
                    add_blob(oci_config)
                    manifest = platform_manifest(oci_config, compressed)
                    add_blob(manifest)
                    oci_images.append({
                        **descriptor(manifest, "application/vnd.oci.image.manifest.v1+json"),
                        "annotations": {"io.containerd.image.name": f"docker.io/library/{tag}"},
                    })
                else:
                    config_name, layer_name = f"{service}.json", f"{service}/layer.tar"
                    add(config_name, config)
                    add(layer_name, layer)
                entries.append({
                    "Config": config_name, "Layers": [layer_name], "RepoTags": [tag],
                })
            add("manifest.json", json.dumps(entries).encode())
            if oci:
                add("oci-layout", b'{"imageLayoutVersion":"1.0.0"}')
                index = {"schemaVersion": 2, "manifests": oci_images}
                if oci_index:
                    oci_index(index, add_blob)
                add("index.json", json.dumps(index).encode())
            if unsafe:
                add("../outside", b"synthetic unsafe member")

    def invoke(self, mode, *, checksum="", backend=BACKEND):
        command = [sys.executable, str(ROOT / "scripts/hfl-release-handoff.py"), mode,
                   "--bundle", str(self.bundle), "--backend-revision", backend, "--frontend-revision", FRONTEND]
        if mode == "dry-run":
            command += ["--handoff-sha256", checksum, "--target", str(self.target),
                        "--backup-dir", str(self.backup), "--restore-report", str(self.report),
                        "--backup-record", str(self.backup_record), "--backup-record-sha256", self.backup_record_sha256]
        return subprocess.run(command, capture_output=True, text=True)

    def seal(self):
        result = self.invoke("seal")
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout.strip()

    def assert_rejected(self, mode, message, **kwargs):
        result = self.invoke(mode, **kwargs)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn(message, result.stderr)
        self.assertNotIn("synthetic-private-value", result.stdout + result.stderr)

    def test_full_handoff_validates_with_four_images_and_all_services(self):
        self.write_archive(oci=True)
        checksum = self.seal()
        before = {path: (path.read_bytes(), path.stat().st_mtime_ns)
                  for path in self.root.rglob("*") if path.is_file()}
        result = self.invoke("dry-run", checksum=checksum)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("No services started", result.stdout)
        self.assertEqual(before, {path: (path.read_bytes(), path.stat().st_mtime_ns)
                                  for path in self.root.rglob("*") if path.is_file()})
        receipt = json.loads((self.bundle / "handoff.json").read_text())
        self.assertEqual(len(receipt["files"]), 5)
        self.assertNotIn("synthetic-private-value", json.dumps(receipt))

    def test_containerd_export_matches_independently_captured_platform_manifests(self):
        self.write_manifest(containerd=True)
        self.write_archive(oci=True)
        checksum = self.seal()
        result = self.invoke("dry-run", checksum=checksum)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_containerd_export_cannot_replace_configuration_or_drop_oci_manifest(self):
        self.write_manifest(containerd=True)
        self.write_archive(oci=True, tamper_config=True)
        self.assert_rejected("seal", "OCI platform manifest differs from the tested manifest")
        self.write_archive(oci=True, tamper_layer=True)
        self.assert_rejected("seal", "archived image layer differs from the tested layer")
        self.write_archive()
        self.assert_rejected("seal", "archive is missing the tested OCI platform manifests")

    def test_oci_index_diagnostics_report_schema_shape_without_echoing_input(self):
        self.write_archive(oci=True, oci_index=lambda index, _: index.pop("schemaVersion"))
        self.assert_rejected("seal", "OCI index schemaVersion must be 2 (found missing)")
        self.write_archive(oci=True, oci_index=lambda index, _: index.update(schemaVersion="synthetic-private-value"))
        self.assert_rejected("seal", "OCI index schemaVersion must be 2 (found unsupported)")
        self.write_archive(oci=True, oci_index=lambda index, _: index.update(manifests=[]))
        self.assert_rejected("seal", "OCI index at depth 0 has no descriptor list or an empty one")
        self.write_archive(oci=True, oci_index=lambda index, _: index["manifests"].extend([index["manifests"][0]] * 256))
        self.assert_rejected("seal", "OCI index exceeds the total descriptor limit")

    def test_duplicate_and_nested_oci_references_to_tested_images_are_verified(self):
        self.write_manifest(containerd=True)

        def add_known_references(index, add_blob):
            leaf = {key: value for key, value in index["manifests"][0].items() if key != "annotations"}
            nested = json.dumps({"schemaVersion": 2, "manifests": [leaf]}).encode()
            add_blob(nested)
            index["manifests"] += [leaf, descriptor(nested, "application/vnd.oci.image.index.v1+json")]

        self.write_archive(oci=True, oci_index=add_known_references)
        self.seal()

    def test_oci_index_rejects_excessive_nesting_even_for_a_tested_manifest(self):
        def nest(index, add_blob):
            current = index["manifests"][0]
            for _ in range(5):
                nested = json.dumps({"schemaVersion": 2, "manifests": [current]}).encode()
                add_blob(nested)
                current = descriptor(nested, "application/vnd.oci.image.index.v1+json")
            index["manifests"][0] = current

        self.write_archive(oci=True, oci_index=nest)
        self.assert_rejected("seal", "OCI index depth 5 exceeds the supported depth of 4")

    def test_duplicate_oci_references_cannot_change_tag_or_platform(self):
        self.write_manifest(containerd=True)

        def duplicate(index, _, change):
            index["manifests"].append({**index["manifests"][0], **change})

        for change, error in (
            ({"annotations": {"io.containerd.image.name": "untrusted:latest"}}, "OCI tag differs"),
            ({"platform": {"os": "linux", "architecture": "arm64"}}, "differs from the tested platform"),
        ):
            with self.subTest(change=change):
                self.write_archive(oci=True, oci_index=lambda index, add_blob: duplicate(index, add_blob, change))
                self.assert_rejected("seal", error)

    def test_oci_referrer_must_be_non_runnable_and_match_a_tested_subject(self):
        self.write_manifest(containerd=True)
        media_type = "application/vnd.oci.image.manifest.v1+json"
        artifact_type = "application/vnd.docker.attestation.manifest.v1+json"

        def add_referrer(index, add_blob, change=None):
            subject = index["manifests"][0]
            config = b"{}" if change != "runnable" else self.images["hfl-db"]
            checksum = digest(b"untrusted") if change == "evidence" else subject["digest"]
            statement = {"subject": [{"digest": {"sha256": checksum.split(":")[1]}}]}
            if change == "large":
                statement["predicate"] = {"sbom": "x" * (10 * 1024 * 1024)}
            evidence = json.dumps(statement).encode()
            add_blob(config)
            add_blob(evidence)
            record = json.dumps({
                "schemaVersion": 2, "mediaType": media_type, "artifactType": artifact_type,
                "subject": subject, "config": descriptor(config, "application/vnd.oci.empty.v1+json"),
                "layers": [descriptor(evidence, "application/vnd.in-toto+json")],
            }).encode()
            add_blob(record)
            annotations = {"io.containerd.manifest.subject":
                           digest(b"untrusted") if change == "untrusted" else subject["digest"]}
            if change == "tagged":
                annotations["org.opencontainers.image.ref.name"] = "untrusted:latest"
            index["manifests"].append({**descriptor(record, media_type), "annotations": annotations})

        for change, error in (
            ("tagged", "not a non-runnable attestation"),
            ("untrusted", "not a non-runnable attestation"),
            ("runnable", "must have an empty non-image configuration"),
            ("evidence", "evidence does not name the tested subject"),
        ):
            with self.subTest(change=change):
                self.write_archive(oci=True, oci_index=lambda index, add_blob: add_referrer(index, add_blob, change))
                self.assert_rejected("seal", error)
        self.write_archive(oci=True, oci_index=lambda index, add_blob: add_referrer(index, add_blob, "large"))
        self.seal()

    def test_legacy_oci_referrer_rejects_a_runnable_configuration(self):
        self.write_manifest(containerd=True)
        media_type = "application/vnd.oci.image.manifest.v1+json"

        def add_legacy(index, add_blob):
            subject = index["manifests"][0]["digest"]
            evidence = json.dumps({"subject": [{"digest": {"sha256": subject.split(":")[1]}}]}).encode()
            config = json.dumps({
                "architecture": "amd64", "os": "linux", "config": {"Entrypoint": ["/payload"]},
                "rootfs": {"type": "layers", "diff_ids": [digest(evidence)]},
            }).encode()
            add_blob(config)
            add_blob(evidence)
            record = json.dumps({
                "schemaVersion": 2, "mediaType": media_type,
                "config": descriptor(config, "application/vnd.oci.image.config.v1+json"),
                "layers": [descriptor(evidence, "application/vnd.in-toto+json")],
            }).encode()
            add_blob(record)
            index["manifests"].append({
                **descriptor(record, media_type), "annotations": {"io.containerd.manifest.subject": subject},
            })

        self.write_archive(oci=True, oci_index=add_legacy)
        self.assert_rejected("seal", "legacy OCI attestation configuration is not non-runnable")

    def test_modified_payload_and_resealed_receipt_are_rejected(self):
        checksum = self.seal()
        compose = self.bundle / "compose.production.yml"
        compose.write_bytes(compose.read_bytes() + b"\n# modified\n")
        self.assert_rejected("dry-run", "handoff file checksums differ", checksum=checksum)
        receipt = self.bundle / "handoff.json"
        content = json.loads(receipt.read_text())
        content["files"][compose.name] = hashlib.sha256(compose.read_bytes()).hexdigest()
        receipt.write_text(json.dumps(content))
        self.assert_rejected("dry-run", "handoff receipt checksum differs", checksum=checksum)

    def test_image_swap_layer_tampering_and_unsafe_member_are_rejected(self):
        for options, error in (
            ({"swap": "hfl-frontend"}, "archived configuration digest differs"),
            ({"tamper_layer": True}, "archived image layer differs"),
            ({"unsafe": True}, "unsafe or duplicate entry"),
            ({"oci": True, "oci_swap": True}, "OCI index points to an untested image"),
        ):
            with self.subTest(options=options):
                self.write_archive(**options)
                self.assert_rejected("seal", error)

    def test_missing_handoff_file_or_wrong_revision_is_rejected(self):
        self.assert_rejected("seal", "Compose image reference mismatch", backend="c" * 40)
        (self.bundle / "app.env").write_text("APP_KEY=synthetic-private-value\n")
        self.assert_rejected("seal", "missing or unexpected files")
        (self.bundle / "app.env").unlink()
        (self.bundle / "image-evidence.tsv").unlink()
        self.assert_rejected("seal", "missing or unexpected files")

    def test_requires_pinned_target_images_https_and_runtime_inputs(self):
        checksum = self.seal()
        env = self.plan["compose_environment"]
        self.plan["platform"] = "linux/arm64"
        self.target.write_text(json.dumps(self.plan))
        self.assert_rejected("dry-run", "target platform differs", checksum=checksum)
        self.plan["platform"] = "linux/amd64"
        env["HFL_MYSQL_IMAGE"] = "mysql:8.4"
        self.target.write_text(json.dumps(self.plan))
        self.assert_rejected("dry-run", "target Compose image references differ", checksum=checksum)
        env["HFL_MYSQL_IMAGE"] = self.mysql
        env["HFL_APP_URL"] = "http://hfl.example.invalid"
        self.target.write_text(json.dumps(self.plan))
        self.assert_rejected("dry-run", "requires a plain HTTPS origin", checksum=checksum)
        env["HFL_APP_URL"] = "https://hfl.example.invalid"
        self.target.write_text(json.dumps(self.plan))
        self.app_env.chmod(0o644)
        self.assert_rejected("dry-run", "environment file must be owner-only", checksum=checksum)
        self.app_env.chmod(0o600)
        self.app_env.write_text("APP_KEY=synthetic\n")
        self.assert_rejected("dry-run", "missing required entries", checksum=checksum)

    def test_requires_fresh_checksum_bound_verified_backup(self):
        checksum = self.seal()
        report = self.report / "artifact.sha256"
        original = report.read_text()
        report.write_text("0" * 64 + "  snapshot.sql.gz.age\n")
        self.assert_rejected("dry-run", "restore report refers to a different backup", checksum=checksum)
        report.write_text(original)
        status = self.status.read_text()
        self.status.write_text(status.replace("matched", "unavailable-historical"))
        self.assert_rejected("dry-run", "restore status differs from the trusted backup record", checksum=checksum)
        original_status_sha256 = self.record["restore_status_sha256"]
        self.record["restore_status_sha256"] = hashlib.sha256(self.status.read_bytes()).hexdigest()
        self.write_backup_record()
        self.assert_rejected("dry-run", "successful isolated restore report", checksum=checksum)
        self.status.write_text(status)
        self.record["restore_status_sha256"] = original_status_sha256
        self.write_backup_record()
        original_payload = self.snapshot.read_bytes()
        original_time = self.snapshot.stat()
        self.snapshot.write_bytes(original_payload + b"tampered")
        os.utime(self.snapshot, ns=(original_time.st_atime_ns, original_time.st_mtime_ns))
        self.assert_rejected("dry-run", "encrypted backup checksum differs", checksum=checksum)
        self.snapshot.write_bytes(original_payload)
        self.record["completed_at"] = (datetime.now(timezone.utc) - timedelta(days=2)).strftime("%Y-%m-%dT%H:%M:%SZ")
        self.backup_record.write_text(json.dumps(self.record))
        self.assert_rejected("dry-run", "backup record checksum differs", checksum=checksum)
        self.write_backup_record()
        self.assert_rejected("dry-run", "backup is stale", checksum=checksum)


if __name__ == "__main__":
    unittest.main()
