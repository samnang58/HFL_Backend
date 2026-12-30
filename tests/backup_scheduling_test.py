"""Exercise the scheduling wrapper without running systemd or connecting to MySQL."""

import gzip
import hashlib
import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import unittest


FIXTURE_CLIENT = r'''
import os
from pathlib import Path
import sys
import time

tool = Path(sys.argv[0]).name
args = sys.argv[1:]
credentials = Path(os.environ["CREDENTIALS_DIRECTORY"])
assert "HFL_RESTORE_IDENTITY" not in os.environ

if tool == "age":
    assert args[:2] == ["-r", "fixture-public-recipient"]
    Path(args[-1]).write_bytes(b"mock-age:" + sys.stdin.buffer.read())
else:
    assert args[0] == f"--defaults-file={credentials / 'mysql.cnf'}"
    assert "--ssl-mode=VERIFY_IDENTITY" in args
    assert f"--ssl-ca={credentials / 'mysql-ca.crt'}" in args
    if tool == "mysql":
        print("0" if "COUNT(*)" in args[-1] else "synthetic metadata")
    elif tool == "mysqldump":
        if os.getenv("HOLD_DUMP") == "1":
            Path(os.environ["DUMP_STARTED"]).touch()
            for _ in range(500):
                if Path(os.environ["RELEASE_DUMP"]).exists():
                    break
                time.sleep(0.02)
            else:
                sys.exit("synthetic dump timed out waiting for release")
        print("INSERT INTO fixture VALUES ('synthetic row');")
        if os.getenv("FAIL_DUMP") == "1":
            sys.exit("sensitive synthetic MySQL diagnostic")
    else:
        sys.exit(f"unexpected fixture invocation: {tool}")
'''


class BackupSchedulingTest(unittest.TestCase):
    command = ["bash", str(Path(__file__).resolve().parents[1] / "scripts/hfl-backup-scheduled.sh")]

    def setUp(self):
        self.assertIsNotNone(shutil.which("flock"), "util-linux flock is required")
        root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.state = root / "state"
        self.credentials = root / "credentials"
        self.started = root / "started"
        self.release = root / "release"
        tools = root / "bin"
        for directory in (self.state, self.credentials, tools):
            directory.mkdir(mode=0o700)
        for filename in ("mysql.cnf", "mysql-ca.crt"):
            (self.credentials / filename).touch(mode=0o600)
        for name in ("mysql", "mysqldump", "age"):
            client = tools / name
            client.write_text(f"#!{sys.executable}\n{FIXTURE_CLIENT}")
            client.chmod(0o700)
        self.env = {
            "PATH": f"{tools}:{os.environ['PATH']}",
            "STATE_DIRECTORY": str(self.state),
            "CREDENTIALS_DIRECTORY": str(self.credentials),
            "HFL_BACKUP_DB": "synthetic_backup",
            "HFL_BACKUP_RECIPIENT": "fixture-public-recipient",
            "DUMP_STARTED": str(self.started),
            "RELEASE_DUMP": str(self.release),
        }

    def run_backup(self, **overrides):
        return subprocess.run(
            self.command, env=self.env | overrides, capture_output=True, text=True, timeout=15,
        )

    def test_creates_private_bundle_and_lock(self):
        result = self.run_backup()
        self.assertEqual((result.returncode, result.stdout, result.stderr), (
            0, "HFL encrypted MySQL backup completed\n", "",
        ))
        bundle, = self.state.glob("hfl-*")
        self.assertEqual(stat.S_IMODE(bundle.stat().st_mode), 0o700)
        self.assertEqual(stat.S_IMODE((self.state / ".backup.lock").stat().st_mode), 0o600)
        files = sorted(bundle.iterdir())
        self.assertEqual([file.name for file in files], [
            "artifact.sha256", "schema.sha256", "snapshot.sql.gz.age",
        ])
        for file in files:
            self.assertEqual(stat.S_IMODE(file.stat().st_mode), 0o600)
        artifact = (bundle / "snapshot.sql.gz.age").read_bytes()
        self.assertTrue(artifact.startswith(b"mock-age:"))
        self.assertEqual(gzip.decompress(artifact.removeprefix(b"mock-age:")),
                         b"INSERT INTO fixture VALUES ('synthetic row');\n")
        digest = hashlib.sha256(artifact).hexdigest()
        self.assertEqual((bundle / "artifact.sha256").read_text(), f"{digest}  snapshot.sql.gz.age\n")

    def test_rejects_overlap_and_releases_lock(self):
        with subprocess.Popen(self.command, env=self.env | {"HOLD_DUMP": "1"},
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True) as first:
            try:
                deadline = time.monotonic() + 8
                while not self.started.exists() and first.poll() is None and time.monotonic() < deadline:
                    time.sleep(0.02)
                self.assertTrue(self.started.exists(), "first backup never reached the dump")
                overlap = self.run_backup()
                self.assertEqual((overlap.returncode, overlap.stdout, overlap.stderr), (
                    75, "", "HFL MySQL backup skipped: another backup holds the execution lock\n",
                ))
                self.assertEqual(list(self.state.glob("hfl-*")), [])
            finally:
                self.release.touch()
            _, stderr = first.communicate(timeout=15)
            self.assertEqual(first.returncode, 0, stderr)
        next_run = self.run_backup()
        self.assertEqual(next_run.returncode, 0, next_run.stderr)
        self.assertEqual(len(list(self.state.glob("hfl-*"))), 2)

    def test_failed_dump_sanitizes_logs_and_preserves_existing_backup(self):
        original = self.run_backup()
        self.assertEqual(original.returncode, 0, original.stderr)
        bundle, = self.state.glob("hfl-*")
        previous = {file.name: file.read_bytes() for file in bundle.iterdir()}
        result = self.run_backup(FAIL_DUMP="1")
        self.assertEqual((result.returncode, result.stdout, result.stderr), (
            1, "", "HFL MySQL backup failed: encrypted backup creation did not complete\n",
        ))
        self.assertEqual(list(self.state.glob("hfl-*")), [bundle])
        self.assertEqual(list(self.state.glob(".hfl-*")), [])
        self.assertEqual({file.name: file.read_bytes() for file in bundle.iterdir()}, previous)

    def test_missing_credentials_fail_before_backup(self):
        result = self.run_backup(CREDENTIALS_DIRECTORY=str(self.credentials / "missing"))
        self.assertEqual((result.returncode, result.stdout, result.stderr), (
            1, "", "HFL MySQL backup failed: missing state directory or credentials\n",
        ))
        self.assertEqual(list(self.state.iterdir()), [])


if __name__ == "__main__":
    unittest.main()
