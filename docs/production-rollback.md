# Offline production rollback

Use this runbook for an application-only rollback to the previously verified PHP, Nginx, and frontend images. The validator requires both sealed release handoffs, the same tested MySQL image and platform, and evidence that the previous app works with the current schema and migration ledger. It reads local files and cannot import images, start Compose, run migrations, or restore a database.

## Collect and approve the evidence

1. Retain the current and previous [sealed handoffs](production-release-handoff.md), their independently recorded receipt SHA-256 values, and both full source revisions. Prepare the existing handoff target plan for the **previous** image set using the intended origin and existing configuration paths.
2. Get an operator-reviewed schema inventory from the intended target. In an isolated rehearsal, reproduce that post-release schema and migration ledger, then run the previous image set with synthetic data and without applying migrations. Require backend readiness and authenticated reads and writes, including reads of representative records produced by the current version. Leave production queues, scheduler, and integrations disabled during rehearsal.
3. Obtain an encrypted backup of the current target before rollback, with its independently reviewed backup record and standard-mode restore report. Verify it in a disposable database and record the restored schema and ledger. Preserve any pre-release recovery point separately. Refresh the evidence if the backup is over 30 hours old or the target observation is over 60 minutes old. [Backup handoff requirements](production-release-handoff.md#backup-prerequisites)
4. Confirm the observed target release, origin, persistent MySQL and application storage, and the backup's identity outside this validator. Quiesce writes and background consumers before the approved cutover. Refresh the evidence after any schema, migration, or release change and rerun the validator.

Use the same reviewed, deterministic fingerprint procedure for the current target, rehearsal schema, and isolated restore. Each `schema` object contains three lowercase SHA-256 digests.

| Field | Evidence |
| --- | --- |
| `column_metadata_sha256` | The column metadata digest produced by the existing backup procedure. |
| `schema_definition_sha256` | A canonical schema-only inventory of application objects, including column definitions, indexes, constraints, and any views, triggers, routines, or events. Normalize instance-specific metadata and row counters consistently. |
| `migration_ledger_sha256` | A canonical export of the applied migration names and batches, with stable ordering. |

Have the responsible operators prepare these JSON records outside the release bundles. Protect their checksums through the approval process. Use UTC timestamps in `YYYY-MM-DDTHH:MM:SSZ` format.

| Record | Required fields |
| --- | --- |
| Target state | `schema_version` (1), `origin`, `current_handoff_sha256`, `observed_at`, `schema`, `backup_record_sha256`, and `restored_backup_schema`. Capture the observation after the recovery snapshot and bind it to that backup record. |
| Compatibility rehearsal | `schema_version` (1), `current_handoff_sha256`, `previous_handoff_sha256`, `verified_at`, `schema`, `environment` (`isolated-synthetic`), `result` (`compatible`), and `schema_action` (`none`). The `checks` object requires `backend_readiness` and `authenticated_read_write` to both be `passed`. |
| Rollback plan | `schema_version` (1), `database_action` (`none`), `current` and `previous` release objects (each with `handoff_sha256`, `backend_revision`, and `frontend_revision`), plus `target_plan_sha256`, `target_state_sha256`, `compatibility_sha256`, and `backup_record_sha256`. |

## Validate and decide

```sh
python3 scripts/hfl-release-rollback.py \
  --plan ./rollback.json --plan-sha256 "$approved_rollback_sha256" \
  --current-bundle ./current-handoff --previous-bundle ./previous-handoff \
  --target ./previous-target.json --target-state ./target-state.json \
  --compatibility ./compatibility.json --backup-record ./backup-record.json \
  --backup-dir "$local_backup_dir" --restore-report "$local_restore_report"
```

Use the plan checksum supplied independently by the release approver, with the inputs staged in a stable local directory. Success confirms the offline prerequisites. A separate production approval still controls any cutover. Keep the current images and volumes available, and switch the coordinated application image set only under that approval. Check readiness and authenticated behavior before returning traffic. Resume background processing only after separate review.

If compatibility is unknown, fingerprints differ, or the previous app fails rehearsal, stop the rollback and use the incident recovery process. Preserve the current database and files. Do not run downward migrations or restore onto the existing database or volume. If recovery requires a restore, use an independently approved isolated destination with fresh storage, verify the restored data and authentication, and reconcile writes before any separately approved traffic cutover.
