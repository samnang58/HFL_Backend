import hashlib
import io
import json
import subprocess
import sys
import tarfile
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CURRENT = {"backend_revision": "a" * 40, "frontend_revision": "b" * 40}
PREVIOUS = {"backend_revision": "c" * 40, "frontend_revision": "d" * 40}
ORIGIN = "https://rollback.example.invalid"


def checksum(data):
    return hashlib.sha256(data).hexdigest()


def write_json(path, obj):
    path.write_text(json.dumps(obj), encoding="utf-8")
    return checksum(path.read_bytes())


def command(script, *args):
    return subprocess.run(
        [sys.executable, str(ROOT / "scripts" / script), *map(str, args)],
        capture_output=True, text=True, check=False,
    )


class ReleaseRollbackTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.current_bundle = self.root / "current"
        self.previous_bundle = self.root / "previous"
        self.current = self.make_release(self.current_bundle, CURRENT)
        self.previous = self.make_release(self.previous_bundle, PREVIOUS)
        self.now = datetime.now(timezone.utc).replace(microsecond=0)
        self.schema = {
            "column_metadata_sha256": "1" * 64,
            "schema_definition_sha256": "2" * 64,
            "migration_ledger_sha256": "3" * 64,
        }
        self.target_plan = self.root / "target.json"
        self.target_state = self.root / "state.json"
        self.compatibility = self.root / "compatibility.json"
        self.backup_record = self.root / "backup-record.json"
        self.plan_file = self.root / "rollback.json"

        app_env = self.root / "app.env"
        mysql_env = self.root / "mysql.env"
        app_env.write_text("APP_KEY=synthetic\nDB_DATABASE=synthetic\nDB_USERNAME=synthetic\n"
                           "DB_PASSWORD=synthetic-private-setting\n")
        mysql_env.write_text("MYSQL_DATABASE=synthetic\nMYSQL_USER=synthetic\nMYSQL_PASSWORD=synthetic\n"
                             "MYSQL_ROOT_PASSWORD=synthetic\n")
        app_env.chmod(0o600)
        mysql_env.chmod(0o600)
        tls = self.root / "tls"
        tls.mkdir()
        for name in ("ca.crt", "server.crt", "server.key"):
            (tls / name).write_text("synthetic TLS material")
            (tls / name).chmod(0o600)
        images = json.loads((self.previous_bundle / "release-manifest.json").read_bytes())["compose"]
        self.target = {
            "platform": "linux/amd64",
            "compose_environment": {
                **images["image_environment"], "HFL_APP_URL": ORIGIN, "HFL_APP_ENV_FILE": str(app_env),
                "HFL_MYSQL_ENV_FILE": str(mysql_env), "HFL_MYSQL_TLS_DIR": str(tls),
            },
        }

        self.backup_dir = self.root / "backup"
        self.report_dir = self.root / "restore-report"
        self.backup_dir.mkdir()
        self.report_dir.mkdir()
        snapshot = b"age-encryption.org/v1\nsynthetic snapshot\n"
        (self.backup_dir / "snapshot.sql.gz.age").write_bytes(snapshot)
        artifact = checksum(snapshot) + "  snapshot.sql.gz.age\n"
        (self.backup_dir / "artifact.sha256").write_text(artifact)
        (self.backup_dir / "schema.sha256").write_text(self.schema["column_metadata_sha256"] + "\n")
        (self.report_dir / "artifact.sha256").write_text(artifact)
        status = f"VERIFIED {self.ago(2)}\ncolumn_metadata=matched\n".encode()
        (self.report_dir / "status").write_bytes(status)
        self.backup = {
            "completed_at": self.ago(10), "snapshot_sha256": checksum(snapshot),
            "schema_sha256": self.schema["column_metadata_sha256"], "restore_status_sha256": checksum(status),
        }
        self.state = {
            "schema_version": 1, "origin": ORIGIN, "current_handoff_sha256": self.current["handoff_sha256"],
            "observed_at": self.ago(1), "schema": self.schema.copy(), "restored_backup_schema": self.schema.copy(),
        }
        self.rehearsal = {
            "schema_version": 1, "environment": "isolated-synthetic", "result": "compatible",
            "current_handoff_sha256": self.current["handoff_sha256"],
            "previous_handoff_sha256": self.previous["handoff_sha256"],
            "verified_at": self.ago(20), "schema": self.schema.copy(), "schema_action": "none",
            "checks": {"backend_readiness": "passed", "authenticated_read_write": "passed"},
        }

    def ago(self, minutes):
        return (self.now - timedelta(minutes=minutes)).strftime("%Y-%m-%dT%H:%M:%SZ")

    def make_release(self, directory, revisions, mysql_digest="f", mysql_content="synthetic-db"):
        directory.mkdir()
        backend = revisions["backend_revision"]
        frontend = revisions["frontend_revision"]
        compose = directory / "compose.production.yml"
        compose.write_bytes((ROOT / compose.name).read_bytes())
        configs, rows, docker_entries = {}, [], []
        components = (
            ("hfl-db", "mysql@sha256:" + mysql_digest * 64, "-", mysql_content),
            ("hfl-php", f"hfl-php:{backend}", backend, backend),
            ("hfl-backend", f"hfl-api:{backend}", backend, backend),
            ("hfl-frontend", f"hfl-frontend:{frontend}", frontend, frontend),
        )
        with tarfile.open(directory / "images.tar", "w") as archive:
            def add(name, data):
                member = tarfile.TarInfo(name)
                member.size = len(data)
                archive.addfile(member, io.BytesIO(data))

            for service, ref, revision, content in components:
                layer = f"{service}:{content}".encode()
                image_config = json.dumps({
                    "os": "linux", "architecture": "amd64", "rootfs": {"diff_ids": ["sha256:" + checksum(layer)]},
                }).encode()
                image_id = "sha256:" + checksum(image_config)
                config_name, layer_name = f"{service}.json", f"{service}/layer.tar"
                add(config_name, image_config)
                add(layer_name, layer)
                docker_entries.append({
                    "Config": config_name, "Layers": [layer_name],
                    "RepoTags": ["mysql:8.4" if service == "hfl-db" else ref],
                })
                configs[service] = {"image": ref, "pull_policy": "never", "profiles": []}
                fields = (ref, image_id, image_id, "linux/amd64", revision, "-")
                rows.append("\t".join((service, *fields)))
                if service == "hfl-php":
                    for worker, profile in (
                        ("hfl-telegram-worker", "telegram-worker"), ("hfl-waybill-worker", "china-waybills"),
                        ("hfl-scheduler", "scheduler"),
                    ):
                        configs[worker] = {**configs[service], "profiles": [profile]}
                        rows.append("\t".join((worker, *fields)))
            add("manifest.json", json.dumps(docker_entries).encode())

        evidence = directory / "image-evidence.tsv"
        evidence.write_text("\n".join(rows) + "\n")
        config = directory / "compose-images.json"
        write_json(config, {"services": configs})
        revision_args = ("--backend-revision", backend, "--frontend-revision", frontend)
        result = command(
            "hfl-release-manifest.py", "create", "--manifest", directory / "release-manifest.json",
            "--compose-file", compose, "--compose-config", config, "--evidence", evidence, *revision_args,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        result = command("hfl-release-handoff.py", "seal", "--bundle", directory, *revision_args)
        self.assertEqual(result.returncode, 0, result.stderr)
        return {**revisions, "handoff_sha256": result.stdout.strip()}

    def approve_plan(self, database_action="none"):
        backup_digest = write_json(self.backup_record, self.backup)
        self.state["backup_record_sha256"] = backup_digest
        plan = {
            "schema_version": 1, "database_action": database_action,
            "current": self.current, "previous": self.previous,
            "target_plan_sha256": write_json(self.target_plan, self.target),
            "target_state_sha256": write_json(self.target_state, self.state),
            "compatibility_sha256": write_json(self.compatibility, self.rehearsal),
            "backup_record_sha256": backup_digest,
        }
        return write_json(self.plan_file, plan)

    def invoke(self, approved_checksum, *extra_args):
        return command(
            "hfl-release-rollback.py", "--plan", self.plan_file, "--plan-sha256", approved_checksum,
            "--current-bundle", self.current_bundle, "--previous-bundle", self.previous_bundle,
            "--target", self.target_plan, "--target-state", self.target_state, "--compatibility", self.compatibility,
            "--backup-dir", self.backup_dir, "--restore-report", self.report_dir, "--backup-record", self.backup_record,
            *extra_args,
        )

    def assert_blocked(self, message, **options):
        result = self.invoke(self.approve_plan(**options))
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn(message, result.stderr)
        self.assertNotIn("synthetic-private-setting", result.stdout + result.stderr)

    def test_validates_rollback_without_writing_files(self):
        approved = self.approve_plan()
        before = {path: (path.read_bytes(), path.stat().st_mtime_ns)
                  for path in self.root.rglob("*") if path.is_file()}
        result = self.invoke(approved)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("No rollback or restore performed", result.stdout)
        self.assertEqual(before, {path: (path.read_bytes(), path.stat().st_mtime_ns)
                                  for path in self.root.rglob("*") if path.is_file()})

    def test_rejects_tampered_previous_handoff_and_untrusted_rehearsal(self):
        approved = self.approve_plan()
        self.target_plan.write_bytes(self.target_plan.read_bytes() + b"\n")
        result = self.invoke(approved)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn("target plan checksum differs", result.stderr)
        approved = self.approve_plan()
        self.compatibility.write_bytes(self.compatibility.read_bytes() + b"\n")
        result = self.invoke(approved)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn("compatibility rehearsal checksum differs", result.stderr)
        (self.previous_bundle / "compose.production.yml").write_text("tampered")
        self.assert_blocked("handoff file checksums differ")

    def test_blocks_unknown_compatibility_schema_or_migration_drift(self):
        self.rehearsal["result"] = "unknown"
        self.assert_blocked("requires a successful isolated rehearsal")
        self.rehearsal["result"] = "compatible"
        for key in ("schema_definition_sha256", "migration_ledger_sha256"):
            with self.subTest(key=key):
                self.rehearsal["schema"][key] = "4" * 64
                self.assert_blocked("target schema or migration ledger differs")
                self.rehearsal["schema"][key] = self.schema[key]
        self.rehearsal["checks"]["authenticated_read_write"] = "unknown"
        self.assert_blocked("authenticated read/write must pass")

    def test_blocks_restore_migration_or_mysql_image_changes(self):
        for action in ("restore", "migrate:rollback"):
            with self.subTest(action=action):
                self.assert_blocked("database to stay untouched", database_action=action)
        self.rehearsal["schema_action"] = "migrate"
        self.assert_blocked("without schema changes")
        self.rehearsal["schema_action"] = "none"
        self.previous_bundle = self.root / "different-mysql"
        self.previous = self.make_release(self.previous_bundle, PREVIOUS, mysql_digest="e", mysql_content="other-db")
        self.assert_blocked("cannot change the tested MySQL image")

    def test_blocks_stale_target_or_mismatched_backup_and_restore_report(self):
        self.state["observed_at"] = self.ago(70)
        self.assert_blocked("target schema observation is stale")
        self.state["observed_at"] = self.ago(1)
        self.state["restored_backup_schema"]["migration_ledger_sha256"] = "4" * 64
        self.assert_blocked("restored backup schema or migration ledger differs")
        self.state["restored_backup_schema"] = self.schema.copy()
        self.backup["completed_at"] = self.ago(2000)
        self.assert_blocked("encrypted backup is stale")
        self.backup["completed_at"] = self.ago(10)
        (self.report_dir / "artifact.sha256").write_text("wrong snapshot")
        self.assert_blocked("restore report refers to a different backup")

    def test_cannot_widen_the_rollback_evidence_age_limits(self):
        approved = self.approve_plan()
        for flag in ("--max-target-age-minutes", "--max-backup-age-hours"):
            with self.subTest(flag=flag):
                result = self.invoke(approved, flag, "999")
                self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
                self.assertIn("unrecognized arguments", result.stderr)

    def test_blocks_rehearsal_for_a_different_release_or_target(self):
        previous = self.rehearsal["previous_handoff_sha256"]
        self.rehearsal["previous_handoff_sha256"] = self.current["handoff_sha256"]
        self.assert_blocked("does not cover the approved release pair")
        self.rehearsal["previous_handoff_sha256"] = previous
        self.state["origin"] = "https://different.example.invalid"
        self.assert_blocked("target state does not match")


if __name__ == "__main__":
    unittest.main()
