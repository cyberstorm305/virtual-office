import os
import sys
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, ".."))
import json
import shlex
import subprocess
import tempfile
import time
import unittest

SCRIPT = os.path.join(HERE, "..", "rivo_statusline.py")
SECRET = "TOP-SECRET-CWD"
STDIN = {"model": {"id": "claude-x", "display_name": "Opus"}, "cwd": f"/Users/x/{SECRET}", "session_id": "abc",
         "rate_limits": {"five_hour": {"used_percentage": 34.2, "resets_at": 1800000000},
                         "seven_day": {"used_percentage": 61, "resets_at": 1800500000}}}


class StatusLineTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = self.tmp.name

    def run_hook(self, stdin, root=None):
        data = stdin if isinstance(stdin, (bytes, str)) else json.dumps(stdin)
        env = dict(os.environ, RVO_INSTALL_ROOT=root or self.root)
        start = time.monotonic()
        res = subprocess.run([sys.executable, "-I", SCRIPT], input=data if isinstance(data, bytes) else data.encode(),
                             capture_output=True, env=env, timeout=10)
        self.elapsed = time.monotonic() - start
        return res

    def plan(self):
        with open(os.path.join(self.root, "plan-usage.json")) as f:
            return json.load(f)

    def previous(self, obj):
        with open(os.path.join(self.root, "previous-statusline.json"), "w") as f:
            json.dump(obj, f)

    def test_writes_only_the_plan_numbers_mode_600(self):
        res = self.run_hook(STDIN)
        self.assertEqual(res.returncode, 0)
        p = self.plan()
        self.assertEqual(set(p), {"fiveHourPct", "fiveHourResetsAt", "sevenDayPct", "sevenDayResetsAt", "observedAt"})
        self.assertEqual((p["fiveHourPct"], p["fiveHourResetsAt"], p["sevenDayPct"], p["sevenDayResetsAt"]),
                         (34.2, 1800000000, 61.0, 1800500000))
        self.assertLess(abs(p["observedAt"] - time.time()), 30)
        self.assertEqual(os.stat(os.path.join(self.root, "plan-usage.json")).st_mode & 0o777, 0o600)
        self.assertNotIn(SECRET, json.dumps(p))
        self.assertEqual(sorted(os.listdir(self.root)), ["plan-usage.json"])  # no temp files left behind

    def test_default_line_when_no_previous_command(self):
        res = self.run_hook(STDIN)
        self.assertEqual(res.stdout.decode().strip(), "Opus · office ✓")
        self.assertNotIn(SECRET, res.stdout.decode())

    def test_missing_window_is_written_as_null_and_no_rate_limits_writes_nothing(self):
        self.run_hook({"rate_limits": {"seven_day": {"used_percentage": 5}}})
        self.assertIsNone(self.plan()["fiveHourPct"])
        os.unlink(os.path.join(self.root, "plan-usage.json"))
        res = self.run_hook({"model": {"display_name": "Sonnet"}})
        self.assertEqual(res.returncode, 0)
        self.assertFalse(os.path.exists(os.path.join(self.root, "plan-usage.json")))

    def test_odd_numbers_are_clamped_or_dropped(self):
        self.run_hook({"rate_limits": {"five_hour": {"used_percentage": 140, "resets_at": "soon"},
                                       "seven_day": {"used_percentage": "61"}}})
        p = self.plan()
        self.assertEqual((p["fiveHourPct"], p["fiveHourResetsAt"], p["sevenDayPct"]), (100.0, None, None))

    def test_runs_the_previous_command_with_the_same_stdin(self):
        out = os.path.join(self.root, "seen")
        cmd = f"cat > {shlex.quote(out)}; printf 'my line\\n'"
        self.previous({"type": "command", "command": cmd, "padding": 0})
        res = self.run_hook(STDIN)
        self.assertEqual(res.stdout, b"my line\n")
        with open(out) as f:
            self.assertEqual(json.load(f), STDIN)

    def test_a_slow_previous_command_times_out_quickly(self):
        self.previous({"type": "command", "command": "sleep 10"})
        res = self.run_hook(STDIN)
        self.assertEqual(res.returncode, 0)
        self.assertLess(self.elapsed, 5)
        self.assertIn("office ✓", res.stdout.decode())

    def test_never_wraps_itself(self):
        self.previous({"type": "command", "command": f"python3 -I {SCRIPT}"})
        res = self.run_hook(STDIN)
        self.assertEqual(res.stdout.decode().strip(), "Opus · office ✓")

    def test_garbage_input_or_missing_root_never_fails(self):
        for stdin in (b"", b"{not json", b"[1,2]", b"\xff\xfe", json.dumps({"rate_limits": "x"}).encode()):
            res = self.run_hook(stdin)
            self.assertEqual(res.returncode, 0)
            self.assertEqual(res.stderr, b"")
        res = self.run_hook(STDIN, root=os.path.join(self.root, "missing"))
        self.assertEqual((res.returncode, res.stderr), (0, b""))

    def test_does_not_write_through_a_planted_symlink(self):
        target = os.path.join(self.root, "victim")
        with open(target, "w") as f:
            f.write("keep")
        os.symlink(target, os.path.join(self.root, "plan-usage.json"))
        self.run_hook(STDIN)
        with open(target) as f:
            self.assertEqual(f.read(), "keep")
        self.assertFalse(os.path.islink(os.path.join(self.root, "plan-usage.json")))


if __name__ == "__main__":
    unittest.main()
