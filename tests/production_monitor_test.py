import contextlib
import io
import json
import os
import runpy
import subprocess
import tempfile
import unittest
from datetime import datetime
from pathlib import Path
from unittest.mock import MagicMock, patch

SCRIPT = Path(__file__).resolve().parents[1] / "scripts/hfl-monitor.py"
monitor = runpy.run_path(str(SCRIPT))["main"].__globals__


class MonitorTest(unittest.TestCase):
    def run_monitor(self, env):
        output = io.StringIO()
        with patch.dict(os.environ, env, clear=True), contextlib.redirect_stdout(output):
            code = monitor["main"]()
        return code, output.getvalue()

    def test_disabled_does_not_check_hosts_read_credentials_or_send(self):
        with patch.dict(monitor, {
            key: MagicMock(side_effect=AssertionError(key))
            for key in ("settings", "cpu_usage", "command", "send_telegram")
        }):
            self.assertEqual(self.run_monitor({"HFL_MONITOR_TELEGRAM_ENABLED": "1"}),
                             (0, "HFL monitoring disabled\n"))

    def test_runtime_checks_use_existing_probes_and_detect_unhealthy_processes(self):
        rows = (
            "db\thfl-db\trunning\tUp\nphp\thfl-php\trunning\tUp\n"
            "api\thfl-backend\trunning\tUp\nweb\thfl-frontend\trunning\tUp (unhealthy)\n"
            "w1\thfl-telegram-worker\trunning\tUp\nw2\thfl-waybill-worker\trunning\tUp\n"
            "sch\thfl-scheduler\trunning\tUp\n"
        )
        shell = MagicMock(side_effect=[rows, "", None,
                                       "PID STAT COMMAND\n101 S php artisan queue:work database --queue=telegram-notifications\n",
                                       "PID STAT COMMAND\n102 S sh -ec php artisan china:work\n", None])
        with patch.dict(monitor, {"command": shell}):
            checks = monitor["runtime_checks"]("synthetic", tuple(monitor["PROFILES"]))
        self.assertEqual({name for name, healthy in checks.items() if not healthy},
                         {"hfl-frontend", "mysql-tls", "waybill-worker-process", "scheduler-heartbeat"})
        calls = [call.args for call in shell.call_args_list]
        self.assertIn("label=com.docker.compose.project=synthetic", calls[0])
        self.assertIn("label=com.docker.compose.oneoff=False", calls[0])
        self.assertIn("http://hfl-backend:8080/up", calls[1][-1])
        self.assertIn('"follow_location" => 0', calls[1][-1])
        self.assertIn("--database-only", calls[2])
        self.assertIn("filemtime", calls[-1][-1])

    def test_worker_process_checks_require_live_artisan_processes(self):
        profiles = ("telegram-worker", "china-waybills")
        commands = (
            "php artisan queue:work database --queue=telegram-notifications --sleep=3",
            "php artisan china:work",
        )
        for container_state, process_state, expected in (
            ("running", "Ss", True),
            ("running", "T", False),
            ("running", "Z", False),
            ("running", None, False),
            ("exited", None, False),
        ):
            with self.subTest(container_state=container_state, process_state=process_state):
                listings = [
                    "PID STAT COMMAND\n100 Ss /sbin/docker-init -- php artisan\n"
                    + (f"101 {process_state} {worker}\n" if process_state else "")
                    for worker in commands
                ]
                shell = MagicMock(side_effect=[
                    f"w1\thfl-telegram-worker\t{container_state}\tSynthetic\n"
                    f"w2\thfl-waybill-worker\t{container_state}\tSynthetic\n",
                    *listings,
                ])
                with patch.dict(monitor, {"command": shell}):
                    checks = monitor["runtime_checks"]("synthetic", profiles)
                self.assertEqual(checks["telegram-worker-process"], expected)
                self.assertEqual(checks["waybill-worker-process"], expected)
                top_calls = [call.args[len(monitor["DOCKER"]):] for call in shell.call_args_list[1:]]
                expected_calls = [
                    ("top", container, "-ww", "-eo", "pid,stat,args") for container in ("w1", "w2")
                ] if container_state == "running" else []
                self.assertEqual(top_calls, expected_calls)

    def test_runtime_checks_detect_missing_base_services_and_allow_disabled_profiles(self):
        shell = MagicMock(return_value="")
        with patch.dict(monitor, {"command": shell}):
            checks = monitor["runtime_checks"]("synthetic", ())
        self.assertTrue(checks.pop("docker"))
        self.assertEqual(set(checks), {*monitor["BASE_SERVICES"], "backend-http", "mysql-tls"})
        self.assertFalse(any(checks.values()))
        shell.assert_called_once()

    def test_docker_failure_is_reported_without_exec(self):
        with patch.dict(monitor, {"command": MagicMock(return_value=None)}):
            self.assertEqual(monitor["runtime_checks"]("synthetic", ()), {"docker": False})

    def test_command_timeout_and_error_output_are_suppressed(self):
        with patch("subprocess.run", side_effect=subprocess.TimeoutExpired("private", 10)) as run:
            self.assertIsNone(monitor["command"]("synthetic"))
        self.assertEqual(run.call_args.kwargs["timeout"], 10)
        self.assertEqual(run.call_args.kwargs["stderr"], subprocess.DEVNULL)

    def test_resource_threshold_and_missing_disk(self):
        with patch.dict(monitor, {"cpu_sample": MagicMock(side_effect=[(100, 20), (200, 30)])}), patch("time.sleep"):
            self.assertEqual(monitor["cpu_usage"](), 90)
        self.assertFalse(monitor["below"](lambda: 90, 90))
        self.assertTrue(monitor["below"](lambda: 89, 90))
        with tempfile.TemporaryDirectory() as directory:
            self.assertFalse(monitor["below"](lambda: monitor["disk_usage"]([Path(directory) / "missing"]), 90))

    def test_backup_deadline_and_failed_run_are_independent(self):
        for hour, minute, day, result, completion, expected in (
            (6, 14, 14, "exit-code", monitor["BACKUP_SUCCESS"], (False, True)),
            (6, 15, 15, "success", "-- No entries --", (True, False)),
            (6, 16, 15, "timeout", "-- No entries --", (False, False)),
        ):
            with self.subTest(hour=hour, minute=minute):
                shell = MagicMock(side_effect=[result, completion, ""])
                artifact = MagicMock(return_value=False)
                with patch.dict(monitor, {"command": shell, "backup_artifact": artifact}):
                    now = datetime.fromisoformat(f"2026-01-15T{hour:02}:{minute:02}:00+07:00")
                    checks = monitor["backup_checks"](now)
                self.assertTrue(checks["backup-timer"])
                self.assertEqual((checks["backup-run"], checks["backup-completion"]), expected)
                start = datetime.fromisoformat(f"2026-01-{day:02}T02:00:00+07:00")
                end = min(now, datetime.fromisoformat("2026-01-15T02:00:00+07:00")) if day == 14 else now
                self.assertIn(f"--since=@{int(start.timestamp())}", shell.call_args_list[1].args)
                self.assertIn(f"--until=@{end.timestamp() - 0.000001:.6f}", shell.call_args_list[1].args)
                self.assertIn("MESSAGE=" + monitor["BACKUP_SUCCESS"], shell.call_args_list[1].args)
                artifact.assert_called_once_with(int(start.timestamp()), end.timestamp())
                self.assertFalse(checks["backup-artifact"])

    def test_backup_artifact_requires_a_fresh_complete_published_bundle(self):
        with tempfile.TemporaryDirectory() as directory, patch.dict(monitor, {"BACKUP_DIR": Path(directory)}):
            bundle = Path(directory) / ".hfl-Abc12345"
            bundle.mkdir()
            for name in monitor["BACKUP_FILES"]:
                (bundle / name).write_text("synthetic")
            snapshot = bundle / monitor["BACKUP_FILES"][0]
            os.utime(snapshot, (200, 200))
            self.assertFalse(monitor["backup_artifact"](100, 300))
            published = bundle.rename(bundle.with_name("hfl-Abc12345"))
            snapshot = published / snapshot.name
            self.assertFalse(monitor["backup_artifact"](201, 300))
            self.assertFalse(monitor["backup_artifact"](100, 200))
            self.assertTrue(monitor["backup_artifact"](100, 300))
            snapshot.unlink()
            snapshot.symlink_to(published / "schema.sha256")
            self.assertFalse(monitor["backup_artifact"](100, 300))

    def test_alerts_are_opt_in_sanitized_and_rate_limited_across_runs(self):
        with tempfile.TemporaryDirectory() as directory:
            env = {"HFL_MONITOR_ENABLED": "1", "STATE_DIRECTORY": directory,
                   "HFL_MONITOR_SCOPE": "runtime", "HFL_MONITOR_DISK_PATHS": directory,
                   "TELEGRAM_BOT_TOKEN": "synthetic-customer-token"}
            send = MagicMock(side_effect=ValueError("discard synthetic private diagnostic"))
            with patch.dict(monitor, {
                "runtime_checks": MagicMock(return_value={"mysql-tls": False, "private-output": False}),
                "send_telegram": send, "cpu_usage": lambda: 0, "ram_usage": lambda: 0,
                "disk_usage": lambda paths: 0,
            }), patch("time.time", return_value=5000) as now:
                self.assertEqual(self.run_monitor(env), (1, "HFL production monitoring failed: mysql-tls\n"))
                send.assert_not_called()
                env["HFL_MONITOR_TELEGRAM_ENABLED"] = "1"
                self.assertIn("Telegram alert failed", self.run_monitor(env)[1])
                self.assertIn("Telegram alert rate limited", self.run_monitor(env)[1])
                now.return_value -= 600
                self.assertIn("Telegram alert rate limited", self.run_monitor(env)[1])
                send.assert_called_once_with("HFL production monitoring failed: mysql-tls")
                now.return_value = 8600
                self.assertIn("Telegram alert failed", self.run_monitor(env)[1])
                self.assertEqual(send.call_count, 2)

    def test_telegram_transport_uses_dedicated_credentials_and_plain_text(self):
        with tempfile.TemporaryDirectory() as directory:
            credentials = Path(directory)
            (credentials / "telegram-token").write_text("123:synthetic-token")
            (credentials / "telegram-chat-id").write_text("-456")
            opener = MagicMock()
            opener.open.return_value.__enter__.return_value.read.return_value = b'{"ok":true}'
            with patch.dict(os.environ, {"CREDENTIALS_DIRECTORY": directory}, clear=True), patch(
                "urllib.request.build_opener", return_value=opener
            ) as build:
                monitor["send_telegram"]("HFL synthetic notice")
            self.assertIsNone(build.call_args.args[1].redirect_request(None, None, 302, "", {}, ""))
            request = opener.open.call_args.args[0]
            self.assertEqual(request.full_url, "https://api.telegram.org/bot123:synthetic-token/sendMessage")
            self.assertEqual(json.loads(request.data), {"chat_id": "-456", "text": "HFL synthetic notice"})


if __name__ == "__main__":
    unittest.main()
