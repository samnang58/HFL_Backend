#!/usr/bin/env python3
"""Opt-in host checks for the HFL production candidate."""
import fcntl
import json
import os
import re
import shutil
import stat
import subprocess
import tempfile
import time
import urllib.request
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

BASE_SERVICES = ("hfl-db", "hfl-php", "hfl-backend", "hfl-frontend")
PROFILES = {
    "telegram-worker": "hfl-telegram-worker",
    "china-waybills": "hfl-waybill-worker",
    "scheduler": "hfl-scheduler",
}
WORKERS = {
    "hfl-telegram-worker": ("queue:work", "database", "--queue=telegram-notifications"),
    "hfl-waybill-worker": ("china:work",),
}
HEARTBEAT = (
    '$t = @filemtime("/tmp/hfl-scheduler-heartbeat"); $now = time(); '
    'exit($t !== false && $t <= $now && $now - $t <= 180 ? 0 : 1);'
)
BACKEND_PROBE = (
    '$context = stream_context_create(["http" => ["timeout" => 5, "follow_location" => 0]]); '
    '$headers = @get_headers("http://hfl-backend:8080/up", false, $context); '
    'exit(preg_match("~^HTTP/\\S+ 200(?: |$)~", $headers[0] ?? "") ? 0 : 1);'
)
DOCKER = ("docker", "--host", "unix:///var/run/docker.sock")
BACKUP_SERVICE = "hfl-mysql-backup.service"
BACKUP_SUCCESS = "HFL encrypted MySQL backup completed"
BACKUP_DIR = Path("/var/lib/hfl-mysql-backup")
BACKUP_FILES = ("snapshot.sql.gz.age", "artifact.sha256", "schema.sha256")
CHECKS = (
    "cpu", "ram", "disk", "docker", *BASE_SERVICES, *PROFILES.values(),
    "backend-http", "mysql-tls", "telegram-worker-process", "waybill-worker-process",
    "scheduler-heartbeat", "backup-timer", "backup-run", "backup-completion", "backup-artifact",
)


def command(*args):
    try:
        result = subprocess.run(
            args, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            encoding="utf-8", errors="replace", timeout=10, check=True,
        )
        return result.stdout
    except (OSError, subprocess.SubprocessError):
        return None


def cpu_sample():
    fields = Path("/proc/stat").read_text().splitlines()[0].split()
    if fields[0] != "cpu" or len(fields) < 9:
        raise ValueError
    times = [int(value) for value in fields[1:9]]
    return sum(times), times[3] + times[4]


def cpu_usage():
    total, idle = cpu_sample()
    time.sleep(1)
    new_total, new_idle = cpu_sample()
    if not 0 <= new_idle - idle <= new_total - total or new_total <= total:
        raise ValueError
    return 100 * (1 - (new_idle - idle) / (new_total - total))


def ram_usage():
    values = {}
    for line in Path("/proc/meminfo").read_text().splitlines():
        key, _, value = line.partition(":")
        if key in ("MemAvailable", "MemTotal"):
            values[key] = int(value.split()[0])
    return 100 * (1 - values["MemAvailable"] / values["MemTotal"])


def disk_usage(paths):
    usage = [shutil.disk_usage(path) for path in paths]
    return max(100 * (1 - disk.free / disk.total) for disk in usage)


def below(sample, limit):
    try:
        return 0 <= sample() < limit
    except (OSError, ValueError, IndexError, KeyError, ZeroDivisionError):
        return False


def runtime_checks(project, profiles):
    rows = command(
        *DOCKER, "ps", "--all", "--no-trunc",
        "--filter", f"label=com.docker.compose.project={project}",
        "--filter", "label=com.docker.compose.oneoff=False",
        "--format", '{{.ID}}\t{{.Label "com.docker.compose.service"}}\t{{.State}}\t{{.Status}}',
    )
    if rows is None:
        return {"docker": False}
    containers = {}
    for row in rows.splitlines():
        cid, service, state, status = row.split("\t", 3)
        if state == "running" and not status.endswith(("(unhealthy)", "(health: starting)")):
            containers.setdefault(service, []).append(cid)

    expected = (*BASE_SERVICES, *(PROFILES[profile] for profile in profiles))
    checks = {name: len(containers.get(name, [])) == 1 for name in expected}
    checks["docker"] = True

    def run_in(service, *args):
        if not checks[service]:
            return False
        return command(*DOCKER, "exec", containers[service][0], *args) is not None

    checks["backend-http"] = checks["hfl-backend"] and run_in(
        "hfl-php", "php", "-r", BACKEND_PROBE,
    )
    checks["mysql-tls"] = run_in(
        "hfl-php", "php", "artisan", "hfl:readiness", "--database-only", "--no-interaction",
    )
    for service, args in WORKERS.items():
        if service not in checks:
            continue
        # Docker needs the PID column to filter the host process list.
        processes = (
            command(*DOCKER, "top", containers[service][0], "-ww", "-eo", "pid,stat,args")
            if checks[service] else None
        )
        process_prefix = ("php", "artisan", *args)
        process_rows = (line.split() for line in (processes or "").splitlines())
        checks[service.removeprefix("hfl-") + "-process"] = any(
            len(row) >= 3 and row[0].isdigit() and row[1][0] not in "TtZXx"
            and tuple(row[2:2 + len(process_prefix)]) == process_prefix
            for row in process_rows
        )
    if "hfl-scheduler" in checks:
        checks["scheduler-heartbeat"] = run_in("hfl-scheduler", "php", "-r", HEARTBEAT)
    return checks


def backup_artifact(start, end):
    try:
        for bundle in BACKUP_DIR.iterdir():
            if not re.fullmatch(r"hfl-[A-Za-z0-9]{8}", bundle.name):
                continue
            try:
                if not stat.S_ISDIR(bundle.lstat().st_mode):
                    continue
                files = [(bundle / name).lstat() for name in BACKUP_FILES]
            except FileNotFoundError:
                continue
            if start <= files[0].st_mtime < end and all(
                stat.S_ISREG(file.st_mode) and file.st_size > 0 for file in files
            ):
                return True
    except OSError:
        return False
    return False


def backup_checks(now):
    local_now = now.astimezone(ZoneInfo("Asia/Phnom_Penh"))
    # Daily 02:00 start, four-hour timeout, and 15 minutes of grace.
    start = local_now.replace(hour=2, minute=0, second=0, microsecond=0)
    if local_now < start + timedelta(hours=4, minutes=15):
        start -= timedelta(days=1)
    # A new window's early completion must not satisfy the previous window.
    start_at = int(start.timestamp())
    end_at = min(now.timestamp(), (start + timedelta(days=1)).timestamp())
    result = command("systemctl", "show", "--property=Result", "--value", BACKUP_SERVICE)
    completed = command(
        "journalctl", "--no-pager", "--output=cat", "--lines=1",
        f"--unit={BACKUP_SERVICE}", f"--since=@{start_at}",
        f"--until=@{end_at - 0.000001:.6f}", f"MESSAGE={BACKUP_SUCCESS}",
    )
    return {
        "backup-timer": command("systemctl", "is-active", "--quiet", "hfl-mysql-backup.timer") is not None,
        "backup-run": result is not None and result.strip() == "success",
        "backup-completion": completed is not None and completed.strip() == BACKUP_SUCCESS,
        "backup-artifact": backup_artifact(start_at, end_at),
    }


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def send_telegram(message):
    credentials = Path(os.environ["CREDENTIALS_DIRECTORY"])
    token = (credentials / "telegram-token").read_text().strip()
    chat = (credentials / "telegram-chat-id").read_text().strip()
    if not re.fullmatch(r"[0-9]{1,20}:[A-Za-z0-9_-]{1,100}", token) or not re.fullmatch(r"-?[0-9]{1,20}", chat):
        raise ValueError
    request = urllib.request.Request(
        f"https://api.telegram.org/bot{token}/sendMessage",
        data=json.dumps({"chat_id": chat, "text": message}).encode(),
        headers={"Content-Type": "application/json"},
    )
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    with opener.open(request, timeout=10) as response:
        if json.loads(response.read(8192))["ok"] is not True:
            raise ValueError


def alert(state, message, now, interval):
    last = state / "last-telegram-attempt"
    try:
        elapsed = now - int(last.read_text())
    except FileNotFoundError:
        elapsed = interval
    if elapsed < interval:
        print("Telegram alert rate limited")
        return
    # Record the attempt before contacting Telegram to bound retries on errors.
    with tempfile.NamedTemporaryFile(mode="w", dir=state, delete=False) as output:
        try:
            output.write(str(now))
            output.flush()
            os.replace(output.name, last)
        finally:
            Path(output.name).unlink(missing_ok=True)
    try:
        send_telegram(message)
    except Exception:
        # Provider exceptions can include the credential-bearing URL.
        print("Telegram alert failed")
    else:
        print("Telegram alert sent")


def settings():
    scope = os.getenv("HFL_MONITOR_SCOPE", "all")
    project = os.getenv("HFL_MONITOR_COMPOSE_PROJECT", "hfl-production-candidate")
    profiles = tuple(filter(None, os.getenv("HFL_MONITOR_PROFILES", "").split(",")))
    if (scope not in ("all", "runtime", "backup")
            or not re.fullmatch(r"[a-z0-9][a-z0-9_-]*", project)
            or set(profiles) - PROFILES.keys()):
        raise ValueError
    paths = ["/"]
    if scope in ("all", "runtime"):
        paths.append("/var/lib/docker")
    if scope in ("all", "backup"):
        paths.append(str(BACKUP_DIR))
    paths = os.getenv("HFL_MONITOR_DISK_PATHS", ",".join(paths)).split(",")
    if not all(Path(path).is_absolute() for path in paths):
        raise ValueError
    limits = [int(os.getenv(f"HFL_MONITOR_{resource}_PERCENT", "90")) for resource in ("CPU", "RAM", "DISK")]
    interval = int(os.getenv("HFL_MONITOR_ALERT_INTERVAL", "3600"))
    if not all(1 <= limit <= 100 for limit in limits) or interval < 300:
        raise ValueError
    state = Path(os.environ["STATE_DIRECTORY"])
    if not state.is_absolute():
        raise ValueError
    return scope, project, profiles, paths, limits, interval, state


def main():
    if os.getenv("HFL_MONITOR_ENABLED") != "1":
        print("HFL monitoring disabled")
        return 0
    try:
        scope, project, profiles, paths, limits, interval, state = settings()
        with (state / "monitor.lock").open("a") as lock:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                print("HFL monitor already running")
                return 0
            checks = {
                "cpu": below(cpu_usage, limits[0]),
                "ram": below(ram_usage, limits[1]),
                "disk": below(lambda: disk_usage(paths), limits[2]),
            }
            if scope in ("all", "runtime"):
                checks.update(runtime_checks(project, profiles))
            if scope in ("all", "backup"):
                checks.update(backup_checks(datetime.now().astimezone()))
            failed = [name for name in CHECKS if name in checks and not checks[name]]
            if not failed:
                print("HFL monitor healthy")
                return 0
            message = "HFL production monitoring failed: " + ", ".join(failed)
            print(message)
            if os.getenv("HFL_MONITOR_TELEGRAM_ENABLED") == "1":
                alert(state, message, int(time.time()), interval)
            return 1
    except (OSError, ValueError, KeyError):
        print("HFL monitor could not complete")
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
