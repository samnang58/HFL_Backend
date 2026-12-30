# Off-site MySQL backups with Cloudflare R2

The uploader is separate from the daily timer. Its default mode validates one completed local `hfl-XXXXXXXX` bundle without reading credential files or making network requests.

```sh
python3 scripts/hfl-backup-r2.py /path/to/hfl-XXXXXXXX
```

## Prepare access before enabling uploads

Use a dedicated private R2 bucket with public `r2.dev` access and custom domains disabled. Install `age-inspect` from age 1.3 or later and use a dedicated Python environment with Boto3 `1.45.10`, which provides the Botocore S3 models used by the uploader. Allow space in the host's private temporary area for one encrypted snapshot and, during a multipart transfer, one additional part. [R2 public bucket settings](https://developers.cloudflare.com/r2/buckets/public-buckets/) · [age inspection](https://github.com/FiloSottile/age/releases/tag/v1.3.0) · [SDK multipart completion](https://docs.aws.amazon.com/boto3/latest/reference/services/s3/client/complete_multipart_upload.html)

Issue separate short-lived sessions through a trusted credential issuer, using R2's locally signed, action-scoped credentials. Keep parent tokens off the backup host. Scope both sessions to the backup bucket and `mysql/`, or to the exact bundle prefix. Use `PutObject`, `CreateMultipartUpload`, `UploadPart`, `CompleteMultipartUpload`, and `AbortMultipartUpload` for the writer. Use `GetObject` for readback. The uploader can abort its incomplete multipart attempts; neither session needs deletion rights for committed objects. Use a separate recovery session with `GetObject` and, if discovery requires it, `ListObjectsV2`. [R2 temporary credential actions and paths](https://developers.cloudflare.com/r2/api/s3/temporary-credentials/)

Supply each session in its own owner-only JSON file owned by the uploader account, with `access_key_id`, `secret_access_key`, and `session_token`. The uploader checks the session's declared account, bucket, prefix, actions, expiry, and derived key before contacting R2. R2 authenticates the signed session. Grant the uploader read-only access to bundles from the trusted backup producer, with group and other writes disabled. Keep MySQL credentials, application storage credentials, and the restore private key outside the uploader's account. `age-inspect` checks the staged snapshot's structure; the isolated restore authenticates and decrypts it. The R2 endpoint uses HTTPS with certificate verification.

Live requests require a separately authorized invocation with `--upload`, `--account-id`, `--bucket`, `--write-credentials`, and `--read-credentials`. Provision the exact account and bucket before using that mode. The daily systemd service has no upload step. A dry run can be performed with just the bundle path.

## Completion, retries, and retention

Each bundle maps to `mysql/<bundle-id>/`. The uploader validates the current three-file bundle locally, uses create-only writes with `If-None-Match: *` on `PutObject` and `CompleteMultipartUpload`, and streams readbacks through SHA-256 using the separate reader. It publishes `complete.json` only after all three files match their local sizes and hashes. The manifest records those values and the source snapshot's UTC modification time. Retrying the same bundle resumes missing objects and accepts byte-identical objects. Preserve the original source modification time if moving a bundle before retry. Conflicting contents stop the upload. [R2 conditional writes](https://developers.cloudflare.com/r2/api/s3/conditional-operations/) · [R2 checksum compatibility](https://developers.cloudflare.com/r2/api/s3/api/#checksum-types)

An unconfirmed upload can be retried with fresh sessions. A failed bundle may leave remote objects without a completion manifest. Ignore those prefixes during recovery. If an upload ID was lost before it could be aborted, review unfinished multipart state through the separately authorized operations process.

Proposed retention is a 30-day R2 bucket lock on the backup prefix, with the starting point and expiry policy approved before activation. Bucket locks and automatic deletion are disabled. Preserve local encrypted copies and monitor disk usage, remote storage growth, and the age of the latest completed off-site copy. [R2 bucket locks](https://developers.cloudflare.com/r2/buckets/bucket-locks/)

## Disaster recovery

1. Record the manifest key and SHA-256 printed by a successful upload in a trusted receipt catalog outside R2. On the authorized restore host, obtain the scoped read-only session and separately held `age` identity. Choose the newest acceptable recovery point from the catalog and validate the downloaded manifest against the recorded digest.
2. Download `complete.json` and its three named files into a private directory. Compare each downloaded size and SHA-256 against the trusted manifest before restoring. Investigate incomplete or mismatched candidates and select an earlier trusted bundle if needed.
3. With the approved MySQL database name and restore identity, run `scripts/hfl-backup-verify.sh` against that directory. Confirm its isolated restore and digest-bound report before an approved cutover. Drill with synthetic data and record the elapsed recovery time. This procedure covers MySQL snapshot recovery.
