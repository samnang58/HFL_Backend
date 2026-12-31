#!/usr/bin/env python3
"""Validate and optionally publish a completed encrypted MySQL backup bundle."""

import argparse
import base64
from contextlib import closing, contextmanager
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import random
import re
import stat
import subprocess
import sys
import tempfile
import time


SNAPSHOT = "snapshot.sql.gz.age"
FILES = (SNAPSHOT, "artifact.sha256", "schema.sha256")
MANIFEST = "complete.json"
AGE_HEADER = b"age-encryption.org/v1\n"
MIB = 1024 ** 2
PART_SIZE = 64 * MIB
MAX_SIZE = 5 * 1024 ** 4 - 5 * 1024 ** 3
RETRYABLE_STATUS = {408, 429, 500, 502, 503, 504}
WRITE_ACTIONS = {"PutObject", "CreateMultipartUpload", "UploadPart", "CompleteMultipartUpload", "AbortMultipartUpload"}
READ_ACTIONS = {"GetObject"}


class BackupError(Exception):
    """A diagnostic suitable for backup logs."""


@contextmanager
def regular_file(path, directory_fd=None, private=False):
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK
    with os.fdopen(os.open(path, flags, dir_fd=directory_fd), "rb") as stream:
        info = os.fstat(stream.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_mode & 0o022:
            raise BackupError("Expected regular files without group or other write permission")
        if private and (info.st_uid != os.geteuid() or info.st_mode & 0o077):
            raise BackupError("Credential files must be owned and readable only by the uploader account")
        yield stream, info


def prepare_bundle(bundle, staging):
    if not re.fullmatch(r"hfl-[A-Za-z0-9]{8}", bundle.name):
        raise BackupError("Select a completed hfl-XXXXXXXX backup directory")
    directory_fd = os.open(bundle, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    records = {}
    try:
        if os.fstat(directory_fd).st_mode & 0o022:
            raise BackupError("Backup directory must disallow group and other writes")
        for name in FILES:
            with regular_file(name, directory_fd) as (source, info):
                limit = MAX_SIZE if name == SNAPSHOT else 256
                if not 0 < info.st_size <= limit:
                    raise BackupError(f"Invalid bundle file size: {name}")
                if name == SNAPSHOT:
                    if source.read(len(AGE_HEADER)) != AGE_HEADER:
                        raise BackupError("Snapshot is missing the age file header")
                    source.seek(0)
                    captured = datetime.fromtimestamp(info.st_mtime, timezone.utc).isoformat(timespec="seconds")
                digest = hashlib.sha256()
                size = 0
                with (staging / name).open("wb") as copy:
                    while chunk := source.read(MIB):
                        size += len(chunk)
                        if size > info.st_size:
                            raise BackupError(f"Bundle file changed while reading: {name}")
                        digest.update(chunk)
                        copy.write(chunk)
                if size != info.st_size:
                    raise BackupError(f"Bundle file changed while reading: {name}")
                records[name] = {"sha256": digest.hexdigest(), "size": size}
    finally:
        os.close(directory_fd)

    expected = f"{records[SNAPSHOT]['sha256']}  {SNAPSHOT}\n".encode()
    if (staging / "artifact.sha256").read_bytes() != expected:
        raise BackupError("Local snapshot SHA-256 differs from artifact.sha256")
    if not re.fullmatch(rb"[a-f0-9]{64}\n", (staging / "schema.sha256").read_bytes()):
        raise BackupError("Invalid schema.sha256")
    try:
        inspection = subprocess.run(["age-inspect", str(staging / SNAPSHOT)], check=False,
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=30)
    except (FileNotFoundError, subprocess.TimeoutExpired):
        raise BackupError("age-inspect is unavailable or timed out") from None
    if inspection.returncode:
        raise BackupError("Staged snapshot is not a structurally valid age file")

    manifest = {"version": 1, "bundle": bundle.name, "snapshot_mtime_utc": captured, "files": records}
    payload = (json.dumps(manifest, sort_keys=True, indent=2) + "\n").encode()
    (staging / MANIFEST).write_bytes(payload)
    records[MANIFEST] = {"sha256": hashlib.sha256(payload).hexdigest(), "size": len(payload)}
    return records


class R2Uploader:
    def __init__(self, writer, reader, bucket, client_error, transport_errors, sleep=time.sleep):
        self.writer = writer
        self.reader = reader
        self.bucket = bucket
        self.client_error = client_error
        self.transport_errors = transport_errors
        self.sleep = sleep

    def retry(self, operation):
        for attempt in range(3):
            try:
                return operation()
            except self.client_error as error:
                status = error.response["ResponseMetadata"]["HTTPStatusCode"]
                code = error.response["Error"]["Code"]
                if attempt == 2 or (status not in RETRYABLE_STATUS and code != "IncompleteBody"):
                    raise
            except self.transport_errors:
                if attempt == 2:
                    raise
            self.sleep(2 ** attempt + random.random())

    def matches_remote(self, key, record):
        def readback():
            try:
                response = self.reader.get_object(Bucket=self.bucket, Key=key)
            except self.client_error as error:
                if error.response["Error"]["Code"] == "NoSuchKey":
                    return False
                raise
            with closing(response["Body"]) as stream:
                if response["ContentLength"] != record["size"]:
                    raise BackupError(f"Remote object size differs: {Path(key).name}")
                digest = hashlib.sha256()
                size = 0
                while chunk := stream.read(MIB):
                    size += len(chunk)
                    if size > record["size"]:
                        raise BackupError(f"Remote object size differs: {Path(key).name}")
                    digest.update(chunk)
                if size != record["size"] or digest.hexdigest() != record["sha256"]:
                    raise BackupError(f"Remote SHA-256 verification failed: {Path(key).name}")
            return True

        return self.retry(readback)

    def write(self, key, path, size):
        target = {"Bucket": self.bucket, "Key": key}
        if size <= PART_SIZE:
            with path.open("rb") as stream:
                self.retry(lambda: self.put(stream, size, target))
            return

        upload_id = self.writer.create_multipart_upload(**target)["UploadId"]
        parts = []
        # R2 accepts at most 10,000 parts. All parts except the last use the same size.
        part_size = max(PART_SIZE, ((size + 10000 * MIB - 1) // (10000 * MIB)) * MIB)
        completed = False
        try:
            with path.open("rb") as stream:
                for number, offset in enumerate(range(0, size, part_size), 1):
                    length = min(part_size, size - offset)
                    with tempfile.TemporaryFile(dir=path.parent) as part:
                        remaining = length
                        while remaining:
                            chunk = stream.read(min(MIB, remaining))
                            if not chunk:
                                raise BackupError("Staged snapshot ended during multipart upload")
                            part.write(chunk)
                            remaining -= len(chunk)
                        result = self.retry(lambda: self.upload_part(part, length, target, upload_id, number))
                        parts.append({"PartNumber": number, "ETag": result["ETag"]})
            self.retry(lambda: self.writer.complete_multipart_upload(
                **target, UploadId=upload_id, MultipartUpload={"Parts": parts}, IfNoneMatch="*",
            ))
            completed = True
        finally:
            if not completed:
                try:
                    self.retry(lambda: self.writer.abort_multipart_upload(**target, UploadId=upload_id))
                except self.client_error as error:
                    if error.response["Error"]["Code"] != "NoSuchUpload":
                        print("Warning: could not abort an incomplete multipart upload", file=sys.stderr)
                except self.transport_errors:
                    print("Warning: could not abort an incomplete multipart upload", file=sys.stderr)

    def put(self, stream, size, target):
        stream.seek(0)
        self.writer.put_object(**target, Body=stream, ContentLength=size, IfNoneMatch="*")

    def upload_part(self, stream, size, target, upload_id, number):
        stream.seek(0)
        return self.writer.upload_part(**target, UploadId=upload_id, PartNumber=number,
                                       Body=stream, ContentLength=size)

    def publish(self, bundle_name, staging, records):
        prefix = f"mysql/{bundle_name}"
        manifest_key = f"{prefix}/{MANIFEST}"
        if self.matches_remote(manifest_key, records[MANIFEST]):
            for name in FILES:
                if not self.matches_remote(f"{prefix}/{name}", records[name]):
                    raise BackupError(f"Completed remote bundle is missing: {name}")
            return manifest_key
        for name in (*FILES, MANIFEST):
            key = f"{prefix}/{name}"
            record = records[name]
            if self.matches_remote(key, record):
                continue
            try:
                self.write(key, staging / name, record["size"])
            except self.client_error as error:
                status = error.response["ResponseMetadata"]["HTTPStatusCode"]
                code = error.response["Error"]["Code"]
                if not (status in RETRYABLE_STATUS or status in {409, 412} or code in {"NoSuchUpload", "IncompleteBody"}):
                    raise
            except self.transport_errors:
                pass
            if not self.matches_remote(key, record):
                raise BackupError(f"Upload is unconfirmed; retry the same bundle: {name}")
        return manifest_key


def load_credentials(path, account, bucket, bundle_prefix, actions):
    with regular_file(path, private=True) as (stream, info):
        if not 0 < info.st_size <= 16384:
            raise BackupError("Invalid backup credential file size")
        values = json.loads(stream.read(16385))
    fields = {"access_key_id", "secret_access_key", "session_token"}
    if not isinstance(values, dict) or values.keys() != fields or not all(
        isinstance(value, str) and value and value == value.strip() for value in values.values()
    ):
        raise BackupError("Backup credential files must contain a scoped temporary session")
    # Check issuer-provided scope locally. R2 authenticates the JWT signature on requests.
    try:
        token = base64.b64decode(values["session_token"], validate=True)
        if not token.startswith(b"jwt/"):
            raise ValueError
        jwt = token[4:]
        header, payload, signature = jwt.split(b".")
        if not header or not signature or not re.fullmatch(rb"[A-Za-z0-9_-]+", payload):
            raise ValueError
        claims = json.loads(base64.urlsafe_b64decode(payload + b"=" * (-len(payload) % 4)))
        prefixes = claims["paths"]["prefixPaths"]
        operations = claims["actions"]
        expiry = claims["exp"]
        if (claims["bucket"] != bucket or claims["sub"] != account
                or claims["iss"] != values["access_key_id"]
                or claims["aud"] != f"{account}.r2.cloudflarestorage.com"
                or "scope" in claims or not isinstance(operations, list) or set(operations) != actions
                or type(expiry) is not int or expiry <= time.time()
                or not isinstance(prefixes, list) or not prefixes or not set(prefixes) <= {"mysql/", bundle_prefix}
                or claims["paths"].get("objectPaths")
                or hashlib.sha256(jwt).hexdigest() != values["secret_access_key"]):
            raise ValueError
    except (ValueError, TypeError, KeyError):
        raise BackupError("Backup session is expired, malformed, or has an unexpected scope") from None
    return {f"aws_{key}": value for key, value in values.items()}


def connect(account, bucket, bundle, write_file, read_file):
    from botocore.config import Config
    from botocore.exceptions import ClientError, ConnectionError, HTTPClientError, IncompleteReadError
    from botocore.session import Session

    bundle_prefix = f"mysql/{bundle}/"
    write = load_credentials(write_file, account, bucket, bundle_prefix, WRITE_ACTIONS)
    read = load_credentials(read_file, account, bucket, bundle_prefix, READ_ACTIONS)
    if write["aws_session_token"] == read["aws_session_token"]:
        raise BackupError("Separate upload and readback sessions are required")
    session = Session()
    session.get_component("config_store").set_config_variable("profile", None)
    session.set_config_variable("config_file", os.devnull)
    session.set_config_variable("credentials_file", os.devnull)
    session.set_config_variable("data_path", "")
    config = Config(signature_version="s3v4", s3={"addressing_style": "path"},
                    retries={"total_max_attempts": 1, "mode": "standard"},
                    connect_timeout=10, read_timeout=60, proxies={}, defaults_mode="legacy",
                    request_checksum_calculation="when_required",
                    response_checksum_validation="when_required")
    settings = {"region_name": "auto", "endpoint_url": f"https://{account}.r2.cloudflarestorage.com",
                "verify": True, "config": config}
    return R2Uploader(session.create_client("s3", **settings, **write),
                      session.create_client("s3", **settings, **read), bucket, ClientError,
                      (ConnectionError, HTTPClientError, IncompleteReadError))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("bundle", type=Path)
    parser.add_argument("--upload", action="store_true", help="Explicitly enable R2 requests for this run")
    parser.add_argument("--account-id")
    parser.add_argument("--bucket")
    parser.add_argument("--write-credentials", type=Path)
    parser.add_argument("--read-credentials", type=Path)
    args = parser.parse_args()
    if args.upload and not (
        re.fullmatch(r"[a-f0-9]{32}", args.account_id or "")
        and re.fullmatch(r"[a-z0-9][a-z0-9-]{1,61}[a-z0-9]", args.bucket or "")
        and args.write_credentials and args.read_credentials
    ):
        parser.error("--upload requires an R2 account ID, bucket, and separate credential files")

    try:
        os.umask(0o077)
        with tempfile.TemporaryDirectory(prefix="hfl-r2-") as directory:
            staging = Path(directory)
            records = prepare_bundle(args.bundle, staging)
            if not args.upload:
                print("Encrypted backup bundle validated locally")
                return 0
            uploader = connect(args.account_id, args.bucket, args.bundle.name, args.write_credentials, args.read_credentials)
            key = uploader.publish(args.bundle.name, staging, records)
            print(f"Verified R2 backup: {key} SHA-256={records[MANIFEST]['sha256']}")
    except BackupError as error:
        print(f"R2 backup failed: {error}", file=sys.stderr)
        return 1
    except Exception:
        # SDK errors can contain signed request details. Keep diagnostics private.
        print("R2 backup failed: check local inputs, SDK setup, or R2 access and connectivity", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
