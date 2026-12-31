# Offline production release handoff

Production Runtime CI prepares the handoff after the isolated Compose smoke test passes. The handoff contains these five payload files.

| File | Contents |
| --- | --- |
| `release-manifest.json` | Phase 5.1 record with both Git revisions, the tested platform, image IDs and MySQL repository digest. |
| `compose.production.yml` | The Compose template bound to the tested release. |
| `compose-images.json` | The resolved image references, pull policies and profiles for all seven services. |
| `image-evidence.tsv` | Image IDs, references and revision labels captured from the tested containers. |
| `images.tar` | A Docker image archive for the exact PHP, Nginx, frontend and MySQL image IDs. Workers and scheduler share PHP. |

The archive uses the local `mysql:8.4` tag. The release manifest preserves the upstream MySQL repository digest used by the smoke test. The archive verifier matches each classic configuration digest to the tested Docker ID. For containerd images it matches the archive's platform manifest to the digest inspected from the tested image before export, then verifies that manifest's configuration and layer content. The archive's Docker and OCI records must agree on image content and tags. Image export, manifest files and the receipt stay in the CI runner's temporary directory.

To seal a reviewed local handoff, use the tested revisions from CI. The command verifies the inputs, creates `handoff.json` with the payload checksums and prints the receipt's SHA-256. Record that digest and the tested revisions through a trusted review channel independent of the handoff. A checksum supplied by the bundle sender alongside the payload cannot authorize it.

```sh
python3 scripts/hfl-release-handoff.py seal --bundle ./handoff \
  --backend-revision "$tested_backend_sha" --frontend-revision "$tested_frontend_sha"
```

## Deployment dry run

Provide a separate local target plan. Use the manifest's `platform` and copy its four `compose.image_environment` entries into `compose_environment`. Add `HFL_APP_URL` as the HTTPS origin and absolute paths for `HFL_APP_ENV_FILE`, `HFL_MYSQL_ENV_FILE`, and `HFL_MYSQL_TLS_DIR`. The image references must match the manifest. The Compose template keeps the database private and the optional profiles off by default.

The owner-only app environment file needs nonempty assignments for `APP_KEY`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`. The owner-only MySQL file needs `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`, and `MYSQL_ROOT_PASSWORD`. The TLS directory needs regular, nonempty `ca.crt`, `server.crt` and `server.key` files, with owner-only access for the key. These prerequisites check local configuration presence. Certificate validity, file ownership inside containers, credential compatibility and host capacity remain staging checks. Keep settings, credentials, TLS files and backups outside the release handoff.

### Backup prerequisites

- **Existing database** (including a seeded database or restored volume). Take a recent encrypted backup of the intended target before any migration or cutover. Verify that exact snapshot with the standard isolated restore procedure and retain the backup and report. A staging, synthetic, or unrelated database backup cannot satisfy the production gate.
- **First install on a confirmed empty target.** The release approver verifies that the target has no existing data or reused volume. The isolated installation rehearsal uses a synthetic baseline backup and restore report. The approved bootstrap plan must establish and verify an encrypted baseline of the initialized target database before traffic or business data is admitted. The validator always requires verified backup evidence and provides no skip option. If the target has any pre-existing data, use the existing-database procedure.

Have the backup custodian record the UTC backup completion time (`completed_at`, in `YYYY-MM-DDTHH:MM:SSZ` format), the digest of the encrypted snapshot (`snapshot_sha256`), the digest recorded in the schema checksum file (`schema_sha256`), and the SHA-256 of the restore report's `status` file (`restore_status_sha256`) in a separate JSON record. Supply lowercase hexadecimal digests. Keep the record and its independently approved SHA-256 outside the handoff. The dry run uses the recorded completion time, so copying or touching a stale snapshot cannot refresh it. The default maximum age is 30 hours, adjustable with `--max-backup-age-hours` for the agreed recovery policy. The approver also confirms the backup's target identity and availability. [Backup scheduling](mysql-backup-scheduling.md) · [Restore and off-site backup runbook](mysql-backup-r2.md)

```sh
python3 scripts/hfl-release-handoff.py dry-run --bundle ./handoff \
  --backend-revision "$tested_backend_sha" --frontend-revision "$tested_frontend_sha" \
  --handoff-sha256 "$reviewed_handoff_sha256" --target ./target.json \
  --backup-dir "$local_backup_dir" --restore-report "$local_restore_report" \
  --backup-record "$local_backup_record" --backup-record-sha256 "$approved_backup_record_sha256"
```

The validator reads local files and exits on a mismatch. It does not load images, start services, connect to MySQL, or contact a host.

## Future receiver and production approval

- Rehearse the process on staging with synthetic data. Reuse PR #2's commit-bound handoff and pinned SSH host key. Provision a dedicated account with a forced receive command, bounded input, no interactive shell or forwarding, and write access limited to private staging. Give the receiver no deployment privileges. Accept an independently approved receipt checksum and both revisions. Verify the immutable staged copy before any image import.
- Require a separate protected production approval for the exact receipt and revisions. Confirm the target, disk headroom, backup and restore evidence, and migration and rollback steps. Retain the prior image set. After any separately approved import, verify IDs again against the manifest before starting Compose. Confirm how the MySQL registry reference will resolve to the approved local image, since a Docker archive's tag does not preserve the upstream digest association.
- Leave publication, the SSH receiver, production deployment and live integrations disabled until a separate implementation and approval. This phase adds no SSH receiver, GitHub environment changes or deployment command.
