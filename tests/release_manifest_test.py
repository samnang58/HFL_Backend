import hashlib
import json
from pathlib import Path
import runpy
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
BACKEND = "a" * 40
FRONTEND = "b" * 40


def digest(character):
    return "sha256:" + character * 64


class ReleaseManifestTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.directory = Path(temporary.name)
        self.compose = self.directory / "compose.production.yml"
        self.compose.write_bytes((ROOT / self.compose.name).read_bytes())
        self.config_file = self.directory / "compose-images.json"
        self.evidence_file = self.directory / "image-evidence.tsv"
        self.manifest = self.directory / "release-manifest.json"
        self.services = {}
        self.evidence = {}

        def add(service, reference, image_id, profile=None):
            self.services[service] = {"image": reference, "pull_policy": "never"}
            if profile:
                self.services[service]["profiles"] = [profile]
            revision = {"hfl-db": "-", "hfl-frontend": FRONTEND}.get(service, BACKEND)
            self.evidence[service] = [reference, image_id, image_id, "linux/amd64", revision, "-"]

        add("hfl-db", "mysql@" + digest("1"), digest("2"))
        add("hfl-php", f"hfl-php:{BACKEND}", digest("3"))
        add("hfl-backend", f"hfl-api:{BACKEND}", digest("4"))
        add("hfl-frontend", f"hfl-frontend:{FRONTEND}", digest("5"))
        add("hfl-telegram-worker", f"hfl-php:{BACKEND}", digest("3"), "telegram-worker")
        add("hfl-waybill-worker", f"hfl-php:{BACKEND}", digest("3"), "china-waybills")
        add("hfl-scheduler", f"hfl-php:{BACKEND}", digest("3"), "scheduler")

    def invoke(self, mode, *, backend=BACKEND, frontend=FRONTEND):
        self.config_file.write_text(json.dumps({"services": self.services}))
        self.evidence_file.write_text("".join(
            "\t".join((service, *fields)) + "\n" for service, fields in self.evidence.items()
        ))
        return subprocess.run(
            [sys.executable, str(ROOT / "scripts/hfl-release-manifest.py"), mode,
             "--manifest", str(self.manifest), "--backend-revision", backend,
             "--frontend-revision", frontend, "--compose-file", str(self.compose),
             "--compose-config", str(self.config_file), "--evidence", str(self.evidence_file)],
            capture_output=True, text=True, check=False,
        )

    def assert_rejected(self, mode, message, **revisions):
        result = self.invoke(mode, **revisions)
        self.assertEqual(result.returncode, 1, result.stdout)
        self.assertIn(message, result.stderr)

    def test_manifest_is_deterministic_and_verifies_offline(self):
        result = self.invoke("create")
        self.assertEqual(result.returncode, 0, result.stderr)
        original = self.manifest.read_bytes()
        manifest = json.loads(original)
        self.assertEqual(manifest["revisions"], {"backend": BACKEND, "frontend": FRONTEND})
        self.assertEqual(manifest["platform"], "linux/amd64")
        self.assertEqual(manifest["compose"]["sha256"], hashlib.sha256(self.compose.read_bytes()).hexdigest())
        self.assertEqual(manifest["compose"]["image_environment"]["HFL_MYSQL_IMAGE"], "mysql@" + digest("1"))
        self.assertEqual(manifest["services"]["hfl-db"]["registry_digest"], digest("1"))
        self.assertEqual(manifest["services"]["hfl-db"]["image_id"], digest("2"))
        self.assertIsNone(manifest["services"]["hfl-db"]["source_revision"])
        self.assertEqual(manifest["services"]["hfl-backend"]["image_id"], digest("4"))
        self.assertEqual(manifest["services"]["hfl-backend"]["source_revision"], BACKEND)
        self.assertEqual(manifest["services"]["hfl-frontend"]["source_revision"], FRONTEND)
        self.assertIsNone(manifest["services"]["hfl-scheduler"]["registry_digest"])
        self.assertEqual(manifest["services"]["hfl-scheduler"], manifest["services"]["hfl-php"])
        self.assert_rejected("create", "could not read or write")
        self.manifest.unlink()
        self.services = dict(reversed(self.services.items()))
        self.evidence = dict(reversed(self.evidence.items()))
        result = self.invoke("create")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.manifest.read_bytes(), original)
        result = self.invoke("verify")
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_missing_compose_service_or_image_evidence_is_rejected(self):
        frontend = self.services.pop("hfl-frontend")
        self.assert_rejected("create", "include all services and profiles")
        self.services["hfl-frontend"] = frontend
        del self.evidence["hfl-frontend"]
        self.assert_rejected("create", "image evidence must cover every Compose service")

    def test_running_image_must_match_local_digest_and_release_reference(self):
        self.evidence["hfl-frontend"][1] = digest("6")
        self.assert_rejected("create", "tested container and local image differ for hfl-frontend")
        self.evidence["hfl-frontend"][1] = digest("5")
        self.evidence["hfl-frontend"][0] = f"hfl-frontend:{BACKEND}"
        self.assert_rejected("create", "tested image reference mismatch for hfl-frontend")

    def test_stale_revisions_and_unpinned_mysql_are_rejected(self):
        self.assert_rejected("create", "source revisions must be full Git commit SHAs", backend=BACKEND[:7])
        self.assert_rejected("create", "Compose image reference mismatch", frontend="c" * 40)
        self.services["hfl-db"]["image"] = "mysql:8.4"
        self.assert_rejected("create", "MySQL Compose reference must use a repository digest")

    def test_correct_tags_cannot_mask_missing_or_wrong_build_revisions(self):
        for service, revision in (("hfl-backend", ""), ("hfl-frontend", BACKEND)):
            with self.subTest(service=service):
                original = self.evidence[service][4]
                self.evidence[service][4] = revision
                self.assert_rejected("create", f"tested image source revision mismatch for {service}")
                self.evidence[service][4] = original

    def test_inspect_json_accepts_missing_mysql_labels_and_requires_hfl_labels(self):
        release = runpy.run_path(str(ROOT / "scripts/hfl-release-manifest.py"))
        for config in ({}, {"Labels": None}, {"Labels": {}}):
            with self.subTest(config=config):
                mysql_image = [{"Id": digest("2"), "Os": "linux", "Architecture": "amd64", "Config": config}]
                row = release["image_evidence_row"]("hfl-db", "mysql@" + digest("1"), digest("2"), mysql_image)
                self.assertEqual(row.split("\t"), ["hfl-db", *self.evidence["hfl-db"]])
                backend_image = [{**mysql_image[0], "Id": digest("3")}]
                with self.assertRaisesRegex(release["ReleaseError"], "missing or invalid build revision label"):
                    release["image_evidence_row"]("hfl-php", f"hfl-php:{BACKEND}", digest("3"), backend_image)

    def test_inspect_json_checks_image_identity_and_records_only_the_revision_label(self):
        release = runpy.run_path(str(ROOT / "scripts/hfl-release-manifest.py"))
        image = [{"Id": digest("3"), "Os": "linux", "Architecture": "amd64", "Config": {
            "Labels": {"org.opencontainers.image.revision": BACKEND, "unrelated": "synthetic-private-value"},
        }}]
        with self.assertRaisesRegex(release["ReleaseError"], "tested container and local image differ"):
            release["image_evidence_row"]("hfl-php", f"hfl-php:{BACKEND}", digest("4"), image)
        row = release["image_evidence_row"]("hfl-php", f"hfl-php:{BACKEND}", digest("3"), image)
        self.assertEqual(row.split("\t"), ["hfl-php", *self.evidence["hfl-php"]])

    def test_containerd_evidence_pins_platform_manifest_separately_from_index(self):
        release = runpy.run_path(str(ROOT / "scripts/hfl-release-manifest.py"))
        original = {
            "Id": digest("2"), "Os": "linux", "Architecture": "amd64",
            "Descriptor": {"digest": digest("2"), "mediaType": "application/vnd.oci.image.index.v1+json"},
        }
        selected = {
            **original, "Id": digest("6"),
            "Descriptor": {"digest": digest("6"), "mediaType": "application/vnd.docker.distribution.manifest.v2+json"},
        }
        reference = self.services["hfl-db"]["image"]
        for invalid in ([original], [{**selected, "Architecture": "arm64"}]):
            with self.assertRaisesRegex(release["ReleaseError"], "invalid tested platform manifest"):
                release["image_evidence_row"]("hfl-db", reference, digest("2"), [original], invalid)
        row = release["image_evidence_row"]("hfl-db", reference, digest("2"), [original], [selected])
        self.evidence["hfl-db"] = row.split("\t")[1:]
        result = self.invoke("create")
        self.assertEqual(result.returncode, 0, result.stderr)
        image = json.loads(self.manifest.read_bytes())["services"]["hfl-db"]
        self.assertEqual(image["image_id"], digest("2"))
        self.assertEqual(image["platform_manifest_digest"], digest("6"))
        self.assertEqual(image["registry_digest"], digest("1"))

    def test_does_not_copy_environment_or_echo_rejected_metadata(self):
        marker = "synthetic-private-value"
        self.services["hfl-frontend"]["environment"] = {"PRIVATE_SETTING": marker}
        result = self.invoke("create")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn(marker, self.manifest.read_text())
        self.evidence["hfl-frontend"][4] = marker
        result = self.invoke("verify")
        self.assertEqual(result.returncode, 1, result.stdout)
        self.assertIn("tested image source revision mismatch", result.stderr)
        self.assertNotIn(marker, result.stdout + result.stderr)

    def test_platform_and_worker_digest_must_match_backend(self):
        self.evidence["hfl-waybill-worker"][3] = "linux/arm64"
        self.assert_rejected("create", "tested image platform mismatch")
        self.evidence["hfl-waybill-worker"][3] = "linux/amd64"
        self.evidence["hfl-waybill-worker"][1:3] = [digest("6"), digest("6")]
        self.assert_rejected("create", "workers and scheduler must use the tested backend image ID")

    def test_changed_compose_settings_and_manifest_are_rejected(self):
        result = self.invoke("create")
        self.assertEqual(result.returncode, 0, result.stderr)
        original = self.compose.read_bytes()
        self.compose.write_bytes(original + b"\n# drift\n")
        self.assert_rejected("verify", "manifest does not match")
        self.compose.write_bytes(original)
        config = self.services["hfl-scheduler"].copy()
        self.services["hfl-scheduler"]["profiles"] = []
        self.assert_rejected("verify", "Compose pull policy or profiles differ")
        self.services["hfl-scheduler"] = config
        self.services["hfl-frontend"]["pull_policy"] = "always"
        self.assert_rejected("verify", "Compose pull policy or profiles differ")
        self.services["hfl-frontend"]["pull_policy"] = "never"
        manifest = json.loads(self.manifest.read_bytes())
        manifest["services"]["hfl-backend"]["image_id"] = digest("7")
        self.manifest.write_text(json.dumps(manifest))
        self.assert_rejected("verify", "manifest does not match")


if __name__ == "__main__":
    unittest.main()
