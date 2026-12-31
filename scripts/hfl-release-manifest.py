#!/usr/bin/env python3
"""Record or verify the image set from the isolated production Compose smoke test."""
import argparse
import hashlib
import json
import re
import sys
from pathlib import Path

PROFILES = {
    "hfl-db": [],
    "hfl-php": [],
    "hfl-backend": [],
    "hfl-frontend": [],
    "hfl-telegram-worker": ["telegram-worker"],
    "hfl-waybill-worker": ["china-waybills"],
    "hfl-scheduler": ["scheduler"],
}
APP_SERVICES = ("hfl-php", "hfl-telegram-worker", "hfl-waybill-worker", "hfl-scheduler")
DIGEST = r"sha256:[0-9a-f]{64}"


class ReleaseError(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise ReleaseError(message)


def load_json(path):
    def unique_object(pairs):
        result = {}
        for key, value in pairs:
            require(key not in result, "duplicate JSON field")
            result[key] = value
        return result

    return json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique_object)


def image_evidence_row(service, reference, running_image_id, inspection):
    require(service in PROFILES, "unexpected evidence service")
    require(isinstance(inspection, list) and len(inspection) == 1 and isinstance(inspection[0], dict),
            "expected one inspected image")
    image = inspection[0]
    image_id = image.get("Id")
    require(isinstance(image_id, str) and re.fullmatch(DIGEST, image_id) and image_id == running_image_id,
            f"tested container and local image differ for {service}")
    platform = f'{image.get("Os")}/{image.get("Architecture")}'
    require(re.fullmatch(r"linux/[a-z0-9]+", platform), f"invalid platform for {service}")
    revision = "-"
    if service != "hfl-db":
        config = image.get("Config")
        labels = config.get("Labels") if isinstance(config, dict) else None
        revision = labels.get("org.opencontainers.image.revision") if isinstance(labels, dict) else None
        require(isinstance(revision, str) and re.fullmatch(r"[0-9a-f]{40}", revision),
                f"missing or invalid build revision label for {service}")
    return "\t".join((service, reference, running_image_id, image_id, platform, revision))


def read_evidence(path):
    """Read service, container reference and ID, local image ID, platform, and build revision."""
    evidence = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        fields = line.split("\t")
        require(len(fields) == 6, "invalid image evidence row")
        service, reference, running_image_id, image_id, platform, revision = fields
        require(service in PROFILES and service not in evidence, "unexpected or duplicate evidence service")
        require(re.fullmatch(DIGEST, running_image_id) and re.fullmatch(DIGEST, image_id),
                f"invalid image ID for {service}")
        require(running_image_id == image_id, f"tested container and local image differ for {service}")
        require(re.fullmatch(r"linux/[a-z0-9]+", platform), f"invalid platform for {service}")
        evidence[service] = (reference, image_id, platform, revision)
    require(evidence.keys() == PROFILES.keys(), "image evidence must cover every Compose service")
    return evidence


def build_manifest(backend, frontend, compose_file, compose_config, evidence):
    require(re.fullmatch(r"[0-9a-f]{40}", backend) and re.fullmatch(r"[0-9a-f]{40}", frontend),
            "source revisions must be full Git commit SHAs")

    require(isinstance(compose_config, dict), "invalid resolved Compose configuration")
    services = compose_config.get("services")
    require(isinstance(services, dict) and services.keys() == PROFILES.keys(),
            "resolved Compose configuration must include all services and profiles")
    require(isinstance(services["hfl-db"], dict), "invalid Compose configuration for hfl-db")
    mysql = services["hfl-db"].get("image")
    require(isinstance(mysql, str) and re.fullmatch(rf"(?:docker\.io/library/)?mysql@{DIGEST}", mysql),
            "MySQL Compose reference must use a repository digest")

    env = {
        "HFL_PHP_IMAGE": f"hfl-php:{backend}",
        "HFL_GATEWAY_IMAGE": f"hfl-api:{backend}",
        "HFL_FRONTEND_IMAGE": f"hfl-frontend:{frontend}",
        "HFL_MYSQL_IMAGE": mysql,
    }
    references = {
        **dict.fromkeys(APP_SERVICES, env["HFL_PHP_IMAGE"]),
        "hfl-backend": env["HFL_GATEWAY_IMAGE"],
        "hfl-frontend": env["HFL_FRONTEND_IMAGE"],
        "hfl-db": env["HFL_MYSQL_IMAGE"],
    }
    images = {}
    platform = evidence["hfl-php"][2]
    for service, reference in references.items():
        config = services[service]
        require(isinstance(config, dict) and config.get("image") == reference,
                f"Compose image reference mismatch for {service}")
        require(config.get("pull_policy") == "never" and config.get("profiles", []) == PROFILES[service],
                f"Compose pull policy or profiles differ for {service}")
        tested_reference, image_id, tested_platform, build_revision = evidence[service]
        require(tested_reference == reference, f"tested image reference mismatch for {service}")
        require(tested_platform == platform, f"tested image platform mismatch for {service}")
        expected_revision = {"hfl-db": "-", "hfl-frontend": frontend}.get(service, backend)
        require(build_revision == expected_revision, f"tested image source revision mismatch for {service}")
        images[service] = {
            "reference": reference,
            "image_id": image_id,
            "source_revision": None if service == "hfl-db" else build_revision,
            "registry_digest": mysql.rsplit("@", 1)[1] if service == "hfl-db" else None,
        }

    require(all(images[service] == images["hfl-php"] for service in APP_SERVICES),
            "workers and scheduler must use the tested backend image ID")
    require(len({item["image_id"] for item in images.values()}) == len(env),
            "distinct release components must have distinct image IDs")

    return {
        "schema_version": 1,
        "revisions": {"backend": backend, "frontend": frontend},
        "platform": platform,
        "compose": {
            "file": "compose.production.yml",
            "sha256": hashlib.sha256(compose_file.read_bytes()).hexdigest(),
            "image_environment": env,
        },
        "services": images,
    }


def canonical_json(value):
    return json.dumps(value, indent=2, sort_keys=True) + "\n"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("mode", choices=("create", "verify"))
    parser.add_argument("--manifest", type=Path, required=True)
    parser.add_argument("--backend-revision", required=True)
    parser.add_argument("--frontend-revision", required=True)
    parser.add_argument("--compose-file", type=Path, default=Path("compose.production.yml"))
    parser.add_argument("--compose-config", type=Path, required=True)
    parser.add_argument("--evidence", type=Path, required=True)
    args = parser.parse_args()
    try:
        expected = canonical_json(build_manifest(
            args.backend_revision, args.frontend_revision, args.compose_file,
            load_json(args.compose_config), read_evidence(args.evidence),
        ))
        if args.mode == "create":
            with args.manifest.open("x", encoding="utf-8", newline="\n") as output:
                output.write(expected)
        else:
            require(canonical_json(load_json(args.manifest)) == expected,
                    "manifest does not match the Compose file, source revisions, or tested image evidence")
    except ReleaseError as error:
        print(f"Release manifest: {error}", file=sys.stderr)
        return 1
    except (OSError, ValueError):
        print("Release manifest: could not read or write release inputs", file=sys.stderr)
        return 1
    print(f"Release manifest {args.mode} passed")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
