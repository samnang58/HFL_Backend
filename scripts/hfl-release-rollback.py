#!/usr/bin/env python3
"""Validate an application-only rollback from independently reviewed local evidence."""
import argparse
import re
import runpy
import sys
import tarfile
import zlib
from datetime import datetime, timedelta, timezone
from pathlib import Path

handoff = runpy.run_path(str(Path(__file__).with_name("hfl-release-handoff.py")))
ReleaseError = handoff["ReleaseError"]
require = handoff["require"]
trusted_json = handoff["trusted_json"]
SHA256 = handoff["SHA256"]
UTC_TIME = handoff["UTC_TIME"]

SCHEMA_FIELDS = {"column_metadata_sha256", "schema_definition_sha256", "migration_ledger_sha256"}
REHEARSAL_CHECKS = {"backend_readiness", "authenticated_read_write"}
MAX_TARGET_AGE = timedelta(minutes=60)
MAX_BACKUP_AGE_HOURS = 30


def exact_object(value, keys, label):
    require(isinstance(value, dict) and value.keys() == keys, f"invalid {label}")


def digest(value, pattern=SHA256):
    return isinstance(value, str) and re.fullmatch(pattern, value) is not None


def timestamp(value, label):
    require(isinstance(value, str) and re.fullmatch(UTC_TIME, value), f"invalid {label} timestamp")
    return datetime.strptime(value, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)


def check_plan(plan):
    exact_object(plan, {
        "schema_version", "database_action", "current", "previous", "target_plan_sha256",
        "target_state_sha256", "compatibility_sha256", "backup_record_sha256",
    }, "rollback plan")
    require(type(plan["schema_version"]) is int and plan["schema_version"] == 1,
            "unsupported rollback plan version")
    require(plan["database_action"] == "none", "rollback requires the database to stay untouched")
    require(all(digest(plan[field]) for field in (
        "target_plan_sha256", "target_state_sha256", "compatibility_sha256", "backup_record_sha256",
    )), "rollback plan must pin all evidence checksums")
    for side in ("current", "previous"):
        release = plan[side]
        exact_object(release, {"handoff_sha256", "backend_revision", "frontend_revision"}, f"{side} release")
        require(digest(release["handoff_sha256"])
                and all(digest(release[key], r"[0-9a-f]{40}") for key in ("backend_revision", "frontend_revision")),
                f"invalid {side} release checksum or revisions")
    require(plan["current"]["handoff_sha256"] != plan["previous"]["handoff_sha256"],
            "current and previous releases must be distinct")


def verify_release(bundle, reference):
    return handoff["verify_bundle"](
        bundle, reference["handoff_sha256"], reference["backend_revision"], reference["frontend_revision"],
    )


def schema_fingerprints(value):
    exact_object(value, SCHEMA_FIELDS, "schema compatibility fingerprints")
    require(all(digest(checksum) for checksum in value.values()), "schema compatibility is unknown")
    return value


def check_compatibility(plan, target, rehearsal, origin, now):
    exact_object(target, {
        "schema_version", "origin", "current_handoff_sha256", "observed_at", "schema",
        "backup_record_sha256", "restored_backup_schema",
    }, "target state")
    exact_object(rehearsal, {
        "schema_version", "environment", "result", "current_handoff_sha256", "previous_handoff_sha256",
        "verified_at", "schema", "schema_action", "checks",
    }, "compatibility rehearsal")
    require(all(type(item["schema_version"]) is int and item["schema_version"] == 1 for item in (target, rehearsal)),
            "unsupported rollback evidence version")
    require(target["origin"] == origin and target["current_handoff_sha256"] == plan["current"]["handoff_sha256"],
            "target state does not match the rollback target and current release")
    require(target["backup_record_sha256"] == plan["backup_record_sha256"],
            "target state binds a different recovery backup")
    require(rehearsal["current_handoff_sha256"] == plan["current"]["handoff_sha256"]
            and rehearsal["previous_handoff_sha256"] == plan["previous"]["handoff_sha256"],
            "compatibility rehearsal does not cover the approved release pair")
    require(rehearsal["environment"] == "isolated-synthetic" and rehearsal["result"] == "compatible"
            and rehearsal["schema_action"] == "none",
            "schema compatibility requires a successful isolated rehearsal without schema changes")
    exact_object(rehearsal["checks"], REHEARSAL_CHECKS, "compatibility rehearsal checks")
    require(all(result == "passed" for result in rehearsal["checks"].values()),
            "previous release readiness and authenticated read/write must pass on the current schema")

    observed = timestamp(target["observed_at"], "target observation")
    require(now - MAX_TARGET_AGE <= observed <= now, "target schema observation is stale or in the future")
    require(timestamp(rehearsal["verified_at"], "compatibility rehearsal") <= now,
            "compatibility rehearsal is in the future")
    schema = schema_fingerprints(target["schema"])
    require(schema == schema_fingerprints(rehearsal["schema"]),
            "target schema or migration ledger differs from the validated rehearsal")
    require(schema == schema_fingerprints(target["restored_backup_schema"]),
            "restored backup schema or migration ledger differs from the current target")
    return schema, observed


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("plan", "current-bundle", "previous-bundle", "target", "target-state", "compatibility",
                 "backup-dir", "restore-report", "backup-record"):
        parser.add_argument(f"--{name}", type=Path, required=True)
    parser.add_argument("--plan-sha256", required=True, help="Independently approved rollback plan checksum")
    args = parser.parse_args()

    try:
        plan = trusted_json(args.plan, args.plan_sha256, "rollback plan")
        check_plan(plan)
        current = verify_release(args.current_bundle, plan["current"])
        previous = verify_release(args.previous_bundle, plan["previous"])
        require(current["platform"] == previous["platform"], "release platforms differ")
        require(current["services"]["hfl-db"] == previous["services"]["hfl-db"],
                "application-only rollback cannot change the tested MySQL image")
        require(any(current["services"][service] != previous["services"][service]
                    for service in ("hfl-php", "hfl-backend", "hfl-frontend")),
                "previous release does not provide a different application image set")
        origin = handoff["check_target"](args.target, previous, plan["target_plan_sha256"])

        target = trusted_json(args.target_state, plan["target_state_sha256"], "target state")
        rehearsal = trusted_json(args.compatibility, plan["compatibility_sha256"], "compatibility rehearsal")
        now = datetime.now(timezone.utc)
        schema, observed = check_compatibility(plan, target, rehearsal, origin, now)

        backup = trusted_json(args.backup_record, plan["backup_record_sha256"], "backup record")
        completed = handoff["check_backup"](
            args.backup_dir, args.restore_report, backup, MAX_BACKUP_AGE_HOURS, now,
        )
        require(backup["schema_sha256"] == schema["column_metadata_sha256"],
                "recovery backup column metadata differs from the current schema observation")
        require(completed <= observed, "target state must be observed after the recovery backup")
    except ReleaseError as error:
        print(f"Rollback validation: {error}", file=sys.stderr)
        return 1
    except (OSError, ValueError, OverflowError, EOFError, tarfile.TarError, zlib.error):
        print("Rollback validation: could not read or validate local inputs", file=sys.stderr)
        return 1

    print("Application rollback prerequisites verified. No rollback or restore performed.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
