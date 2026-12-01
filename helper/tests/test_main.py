import os
import sys
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
import contextlib
import io
import tempfile
import unittest
from unittest import mock

import rivo_helper as H
import rivo_local as L


# NOTE: rivo_helper is loaded twice when run as a script (__main__ + import), so nothing here
# relies on shared module state between the two copies.


class SettingsTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = self.tmp.name

    def write(self, name, text):
        with open(os.path.join(self.root, name), "w") as f:
            f.write(text)

    def test_loads_hub_and_token(self):
        self.write("token", "T0K\n")
        self.write("config.json", '{"hub": "https://hub.example.test"}')
        self.assertEqual(H.load_settings(self.root), ("https://hub.example.test", "T0K"))

    def test_missing_or_bad_files_give_none(self):
        self.assertIsNone(H.load_settings(self.root))
        self.write("token", "T")
        self.write("config.json", "not json")
        self.assertIsNone(H.load_settings(self.root))
        self.write("config.json", '{"hub": ""}')
        self.assertIsNone(H.load_settings(self.root))

    def test_main_without_token_exits_1_and_logs_clearly(self):
        out, slept = io.StringIO(), []
        with mock.patch.dict(os.environ, {"RVO_INSTALL_ROOT": self.root}), contextlib.redirect_stdout(out):
            self.assertEqual(H.main(sleep=slept.append), 1)
        self.assertEqual(out.getvalue().count("Run install.sh again"), 1)
        self.assertEqual(slept, [300])  # pauses before exiting so KeepAlive doesn't spin

    def test_install_root_env(self):
        with mock.patch.dict(os.environ, {"RVO_INSTALL_ROOT": self.root}):
            self.assertEqual(H.install_root(), self.root)


class LocalServerKeeperTest(unittest.TestCase):
    def test_retries_every_10th_tick_and_logs_only_first_failure_and_success(self):
        attempts = []

        class Srv:
            def serve_forever(self):
                pass

        def make(state=None, hub_origin=None):
            attempts.append(1)
            if len(attempts) < 3:
                raise OSError("Address already in use")
            return Srv()

        keeper = H.LocalServerKeeper(make, state=None)
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            for _ in range(35):
                keeper.tick()
        self.assertEqual(len(attempts), 3)  # ticks 0, 10, 20; then it is up and stops trying
        self.assertIsNotNone(keeper.server)
        lines = out.getvalue().splitlines()
        self.assertEqual(len(lines), 2)
        self.assertIn("not started", lines[0])
        self.assertIn("is up", lines[1])

    def test_main_loop_survives_and_starts_server_late(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        for name, text in (("token", "T"), ("config.json", '{"hub": "https://hub.example.test"}')):
            with open(os.path.join(tmp.name, name), "w") as f:
                f.write(text)
        made = []
        with mock.patch.dict(os.environ, {"RVO_INSTALL_ROOT": tmp.name}), \
             mock.patch.object(L, "make_server", side_effect=lambda **k: made.append(1) or (_ for _ in ()).throw(OSError("busy"))), \
             mock.patch.object(H, "read_sessions", return_value=None), \
             contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(H.main(sleep=lambda s: None, loops=12), 0)
        self.assertEqual(len(made), 2)  # ticks 0 and 10


class HubOriginTest(unittest.TestCase):
    def test_normalisation(self):
        f = L.hub_origin_of
        self.assertEqual(f("https://VirtualOffice.RivoAgency.com/"), "https://virtualoffice.rivoagency.com")
        self.assertEqual(f("https://hub.example.test:8443/some/path?x=1"), "https://hub.example.test:8443")
        self.assertEqual(f("http://localhost:8000"), "http://localhost:8000")
        self.assertEqual(f("http://127.0.0.1"), "http://127.0.0.1")
        self.assertEqual(f("https://hub.example.test:443"), "https://hub.example.test")
        self.assertEqual(f("http://localhost:80"), "http://localhost")
        for bad in ("https://hub.example.test.", "https://hub.example.test\n", " https://hub.example.test",
                    "https://hub.example.test/a b", "https://hub.example\x00.test", "https://[::1]:8443",
                    "https://hub.example.test\t", "http://hub.example.test", "ftp://hub.example.test", "hub.example.test", "", "https://", None,
                    "https://user:pw@hub.example.test", "https://hub.example.test:0", "http://localhost:0"):
            self.assertIsNone(f(bad), bad)

    def test_main_refuses_non_https_hub(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        for name, text in (("token", "T"), ("config.json", '{"hub": "http://hub.example.test"}')):
            with open(os.path.join(tmp.name, name), "w") as f:
                f.write(text)
        out, slept = io.StringIO(), []
        with mock.patch.dict(os.environ, {"RVO_INSTALL_ROOT": tmp.name}), \
             mock.patch.object(L, "make_server") as make, contextlib.redirect_stdout(out):
            self.assertEqual(H.main(sleep=slept.append, loops=1), 1)
        make.assert_not_called()
        self.assertIn("must be https", out.getvalue())
        self.assertEqual(slept, [300])


class RepairMarkerTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = self.tmp.name
        self.marker = os.path.join(self.root, "needs-repair")

    def write(self, name, text):
        with open(os.path.join(self.root, name), "w") as f:
            f.write(text)

    def test_401_in_main_loop_writes_marker_once_mode_600(self):
        self.write("token", "T")
        self.write("config.json", '{"hub": "https://hub.example.test"}')
        posts = []
        real = H.Reporter
        hooks = []
        mk = lambda hub, token, on_sent=None: hooks.append(on_sent) or real(
            hub, token, post=lambda *a: posts.append(1) or 401, notify=lambda *a: None, on_sent=on_sent)
        import rivo_usage
        with mock.patch.dict(os.environ, {"RVO_INSTALL_ROOT": self.root}), \
             mock.patch.object(H, "Reporter", mk), \
             mock.patch.object(H, "DEFAULT_PROJECTS_ROOT", self.root), \
             mock.patch.object(rivo_usage, "machine_key", return_value=None), \
             mock.patch.object(L, "make_server", side_effect=OSError("busy")), \
             mock.patch.object(H, "read_sessions", return_value=[{"sessionId": "a", "state": "busy"}]), \
             contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(H.main(sleep=lambda s: None, loops=3), 0)
        self.assertEqual(len(posts), 1)  # paused after the 401
        self.assertEqual(getattr(hooks[0], "__name__", None), "acknowledge")  # sent history is acknowledged
        self.assertEqual(os.stat(self.marker).st_mode & 0o777, 0o600)
        with open(self.marker) as f:
            self.assertRegex(f.read(), r"^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d")  # just a timestamp

    def test_marker_is_not_written_through_a_symlink(self):
        target = os.path.join(self.root, "victim")
        with open(target, "w") as f:
            f.write("keep")
        os.symlink(target, self.marker)
        H.mark_needs_repair(self.root)
        with open(target) as f:
            self.assertEqual(f.read(), "keep")

    def test_blank_token_writes_marker(self):
        self.write("token", "  \n")
        self.write("config.json", '{"hub": "https://hub.example.test"}')
        self.assertIsNone(H.load_settings(self.root))
        self.assertTrue(os.path.exists(self.marker))

    def test_no_marker_when_files_are_simply_missing_or_fine(self):
        self.assertIsNone(H.load_settings(self.root))
        self.write("token", "T")
        self.write("config.json", '{"hub": "https://hub.example.test"}')
        self.assertIsNotNone(H.load_settings(self.root))
        self.assertFalse(os.path.exists(self.marker))


class PollOnceTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.state = L.LocalState(os.path.join(self.tmp.name, "parked.json"))
        self.posts = []
        self.reporter = H.Reporter("https://hub.example.test", "T", post=lambda u, t, p: self.posts.append(p) or 200)
        self.notes = []

    def poll(self, raw, prev, usage=None):
        with mock.patch.object(H, "count_subagents", return_value=0), \
             mock.patch.object(L, "count_subagents", return_value=0):
            return H.poll_once(self.reporter, self.state, prev, lambda p, s: L.notify_changes(p, s, notify=lambda *a: self.notes.append(a)),
                               read=lambda: raw, usage=usage)

    def test_usage_is_added_to_the_report(self):
        u = {"tokensToday": {"input": 5, "output": 1, "cacheRead": 0, "cacheCreation": 0, "date": "2026-11-18"}, "plan": None}
        self.poll([{"sessionId": "a", "state": "busy"}], None, usage=lambda: u)
        self.assertEqual(self.posts[0]["usage"], u)

    def test_a_failing_usage_count_never_stops_the_report(self):
        def boom():
            raise RuntimeError("disk")
        with contextlib.redirect_stdout(io.StringIO()):
            self.poll([{"sessionId": "a", "state": "busy"}], None, usage=boom)
        self.assertEqual(len(self.posts), 1)
        self.assertNotIn("usage", self.posts[0])

    def test_reports_and_notifies_only_after_first_snapshot(self):
        s = {"sessionId": "a", "name": "Bob", "state": "busy", "cwd": "/x/proj"}
        prev = self.poll([s], None)
        self.assertEqual(len(self.posts), 1)
        self.assertEqual(self.posts[0]["sessions"][0]["project"], "proj")
        self.assertEqual(self.notes, [])
        prev = self.poll([dict(s, state="waiting")], prev)
        self.assertEqual(len(self.notes), 1)

    def test_failed_read_skips_report_and_keeps_prev(self):
        prev = {"a": "busy"}
        self.assertEqual(self.poll(None, prev), prev)
        self.assertEqual(self.posts, [])
        self.assertIsNotNone(self.state.payload()["error"])


if __name__ == "__main__":
    unittest.main()
