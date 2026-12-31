"""Exercise upload and recovery decisions without an SDK, credentials, or network."""

import base64
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
import time
import unittest
from unittest.mock import patch


SCRIPT = Path(__file__).resolve().parents[1] / "scripts/hfl-backup-r2.py"
spec = importlib.util.spec_from_file_location("backup_r2", SCRIPT)
backup = importlib.util.module_from_spec(spec)
spec.loader.exec_module(backup)


class StoreError(Exception):
    def __init__(self, code, status):
        self.response = {"Error": {"Code": code}, "ResponseMetadata": {"HTTPStatusCode": status}}


class MockR2:
    def __init__(self):
        self.objects = {}
        self.writes = []
        self.events = []
        self.parts = {}
        self.fail_before_commit = None
        self.lose_response = None
        self.corrupt = None

    def get_object(self, *, Bucket, Key):
        self.events.append(("get", Key))
        if Key not in self.objects:
            raise StoreError("NoSuchKey", 404)
        payload = self.objects[Key]
        return {"Body": io.BytesIO(payload), "ContentLength": len(payload)}

    def commit(self, key, condition, payload):
        assert condition == "*"
        self.events.append(("write", key))
        if key == self.fail_before_commit:
            raise TimeoutError("synthetic timeout before commit")
        if key in self.objects:
            raise StoreError("PreconditionFailed", 412)
        if key == self.corrupt:
            payload = payload[:-1] + bytes([payload[-1] ^ 1])
        self.objects[key] = payload
        self.writes.append(key)
        if key == self.lose_response:
            self.lose_response = None
            raise TimeoutError("synthetic lost response after commit")

    def put_object(self, *, Bucket, Key, Body, ContentLength, IfNoneMatch):
        payload = Body.read()
        assert len(payload) == ContentLength
        self.commit(Key, IfNoneMatch, payload)

    def create_multipart_upload(self, *, Bucket, Key):
        self.parts[Key] = {}
        return {"UploadId": Key}

    def upload_part(self, *, Bucket, Key, UploadId, PartNumber, Body, ContentLength):
        payload = Body.read()
        assert len(payload) == ContentLength
        self.parts[UploadId][PartNumber] = payload
        return {"ETag": f'"part-{PartNumber}"'}

    def complete_multipart_upload(self, *, Bucket, Key, UploadId, MultipartUpload, IfNoneMatch):
        if UploadId not in self.parts:
            raise StoreError("NoSuchUpload", 404)
        payload = b"".join(self.parts[UploadId][part["PartNumber"]] for part in MultipartUpload["Parts"])
        try:
            self.commit(Key, IfNoneMatch, payload)
        finally:
            if Key in self.objects:
                self.parts.pop(UploadId)

    def abort_multipart_upload(self, *, Bucket, Key, UploadId):
        self.parts.pop(UploadId, None)


class R2BackupTest(unittest.TestCase):
    def setUp(self):
        root = Path(self.enterContext(TemporaryDirectory()))
        self.bundle = root / "hfl-Ab12Cd34"
        self.bundle.mkdir()
        self.staging = root / "staging"
        self.staging.mkdir()
        self.store = MockR2()
        self.uploader = backup.R2Uploader(self.store, self.store, "fixture", StoreError, (TimeoutError,),
                                           sleep=lambda _: None)
        self.snapshot = backup.AGE_HEADER + b"-> synthetic-recipient\nsynthetic ciphertext"
        inspector = root / "age-inspect"
        inspector.write_text(f"#!{sys.executable}\n" + """
from pathlib import Path
import sys
with Path(sys.argv[1]).open('rb') as snapshot:
    valid = snapshot.readline() == b'age-encryption.org/v1\\n' and snapshot.readline() == b'-> synthetic-recipient\\n'
sys.exit(0 if valid else 1)
""")
        inspector.chmod(0o700)
        self.enterContext(patch.dict(os.environ, {"PATH": f"{root}:{os.environ['PATH']}"}))
        self.write_bundle(self.snapshot)

    def write_bundle(self, ciphertext):
        (self.bundle / backup.SNAPSHOT).write_bytes(ciphertext)
        digest = hashlib.sha256(ciphertext).hexdigest()
        (self.bundle / "artifact.sha256").write_text(f"{digest}  {backup.SNAPSHOT}\n")
        (self.bundle / "schema.sha256").write_text("f" * 64 + "\n")

    def key(self, name):
        return f"mysql/{self.bundle.name}/{name}"

    def publish(self):
        records = backup.prepare_bundle(self.bundle, self.staging)
        return self.uploader.publish(self.bundle.name, self.staging, records)

    def test_interrupted_upload_resumes_without_overwrite(self):
        self.store.fail_before_commit = self.key("artifact.sha256")
        with self.assertRaisesRegex(backup.BackupError, "Upload is unconfirmed"):
            self.publish()
        self.assertEqual(self.store.writes, [self.key(backup.SNAPSHOT)])
        self.assertEqual(self.store.events.count(("write", self.key("artifact.sha256"))), 3)
        self.assertNotIn(self.key(backup.MANIFEST), self.store.objects)
        self.store.fail_before_commit = None
        result = self.publish()
        self.assertEqual(result, self.key(backup.MANIFEST))
        self.assertEqual(self.store.writes, [self.key(name) for name in (*backup.FILES, backup.MANIFEST)])
        manifest = json.loads(self.store.objects[result])
        for name, record in manifest["files"].items():
            body = self.store.objects[self.key(name)]
            self.assertEqual(record, {"sha256": hashlib.sha256(body).hexdigest(), "size": len(body)})
            self.assertGreater(self.store.events.index(("write", result)),
                               max(i for i, event in enumerate(self.store.events) if event == ("get", self.key(name))))

    def test_lost_response_reconciles_conditional_write(self):
        key = self.key(backup.SNAPSHOT)
        self.store.lose_response = key
        self.publish()
        self.assertEqual(self.store.writes.count(key), 1)
        self.assertEqual(self.store.events.count(("write", key)), 2)

    def test_corrupt_local_snapshot_never_reaches_store(self):
        (self.bundle / backup.SNAPSHOT).write_bytes(self.snapshot + b"changed")
        with self.assertRaisesRegex(backup.BackupError, "Local snapshot SHA-256 differs"):
            self.publish()
        self.assertEqual(self.store.events, [])

    def test_plaintext_with_age_magic_and_matching_checksum_is_rejected(self):
        self.write_bundle(backup.AGE_HEADER + b"SELECT sensitive_data FROM fixture;\n")
        with self.assertRaisesRegex(backup.BackupError, "not a structurally valid age file"):
            self.publish()
        self.assertEqual(self.store.events, [])

    def test_symlinked_or_group_writable_bundle_member_is_rejected(self):
        sidecar = self.bundle / "schema.sha256"
        sidecar.chmod(0o660)
        with self.assertRaisesRegex(backup.BackupError, "without group or other write permission"):
            self.publish()
        moved = self.bundle / "original.sha256"
        sidecar.rename(moved)
        sidecar.symlink_to(moved)
        with self.assertRaises(OSError):
            self.publish()
        self.assertEqual(self.store.events, [])

    def test_credentials_reject_broader_scope_and_unrelated_secrets(self):
        account = "a" * 32
        bucket = "fixture"
        bundle_prefix = self.key("")
        credential_file = self.bundle / "fixture-credentials.json"
        claims = {"sub": account, "iss": "fixture-key", "aud": f"{account}.r2.cloudflarestorage.com",
                  "bucket": bucket, "exp": int(time.time()) + 300, "actions": ["GetObject"],
                  "paths": {"prefixPaths": [bundle_prefix]}}

        def write_fixture(data, unrelated_key=False):
            payload = base64.urlsafe_b64encode(json.dumps(data).encode()).rstrip(b"=")
            jwt = b"fixture-header." + payload + b".fixture-signature"
            credential_file.write_text(json.dumps({"access_key_id": "fixture-key",
                                                  "secret_access_key": "unrelated" if unrelated_key else hashlib.sha256(jwt).hexdigest(),
                                                  "session_token": base64.b64encode(b"jwt/" + jwt).decode()}))
            credential_file.chmod(0o600)

        def load():
            return backup.load_credentials(credential_file, account, bucket, bundle_prefix, backup.READ_ACTIONS)

        write_fixture(claims)
        self.assertEqual(load()["aws_access_key_id"], "fixture-key")
        for overrides in ({"actions": ["GetObject", "DeleteObject"]},
                          {"paths": {"prefixPaths": ["other/"]}}, {"exp": 0}):
            write_fixture(claims | overrides)
            with self.assertRaisesRegex(backup.BackupError, "unexpected scope"):
                load()
        write_fixture(claims, unrelated_key=True)
        with self.assertRaisesRegex(backup.BackupError, "unexpected scope"):
            load()
        write_fixture(claims)
        credential_file.chmod(0o644)
        with self.assertRaisesRegex(backup.BackupError, "owned and readable only"):
            load()

    def test_corrupt_remote_snapshot_has_no_completion_manifest(self):
        self.store.corrupt = self.key(backup.SNAPSHOT)
        with self.assertRaisesRegex(backup.BackupError, "Remote SHA-256 verification failed"):
            self.publish()
        self.assertNotIn(self.key(backup.MANIFEST), self.store.objects)

    def test_duplicate_is_idempotent_and_conflicting_contents_are_rejected(self):
        self.assertEqual(self.publish(), self.publish())
        writes = list(self.store.writes)
        self.assertEqual(len(writes), 4)
        self.write_bundle(self.snapshot[:-1] + b"!")
        with self.assertRaisesRegex(backup.BackupError, "Remote SHA-256 verification failed"):
            self.publish()
        self.assertEqual(self.store.writes, writes)

    def test_multipart_lost_completion_response_checks_stored_snapshot(self):
        ciphertext = self.snapshot + b"x" * (2 * backup.MIB)
        self.write_bundle(ciphertext)
        key = self.key(backup.SNAPSHOT)
        self.store.lose_response = key
        with patch.object(backup, "PART_SIZE", backup.MIB):
            self.publish()
        self.assertEqual(self.store.objects[key], ciphertext)
        self.assertEqual(self.store.writes.count(key), 1)
        self.assertEqual(self.store.parts, {})

    def test_interrupted_multipart_aborts_only_the_incomplete_attempt(self):
        self.write_bundle(self.snapshot + b"x" * (2 * backup.MIB))
        key = self.key(backup.SNAPSHOT)
        self.store.fail_before_commit = key
        with patch.object(backup, "PART_SIZE", backup.MIB):
            with self.assertRaisesRegex(backup.BackupError, "Upload is unconfirmed"):
                self.publish()
            self.assertEqual(self.store.parts, {})
            self.assertEqual(self.store.objects, {})
            self.store.fail_before_commit = None
            self.publish()
        self.assertEqual(self.store.writes.count(key), 1)
        self.assertIn(self.key(backup.MANIFEST), self.store.objects)

    def test_missing_object_in_completed_bundle_is_not_silently_repaired(self):
        self.publish()
        original_writes = list(self.store.writes)
        del self.store.objects[self.key("schema.sha256")]
        with self.assertRaisesRegex(backup.BackupError, "Completed remote bundle is missing"):
            self.publish()
        self.assertEqual(self.store.writes, original_writes)

    def test_default_mode_ignores_credential_paths(self):
        result = subprocess.run([sys.executable, str(SCRIPT), str(self.bundle),
                                 "--write-credentials", str(self.bundle / "missing")],
                                capture_output=True, text=True, timeout=10)
        self.assertEqual((result.returncode, result.stdout, result.stderr),
                         (0, "Encrypted backup bundle validated locally\n", ""))


if __name__ == "__main__":
    unittest.main()
