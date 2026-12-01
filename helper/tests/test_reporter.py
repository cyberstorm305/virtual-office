import os
import sys
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
import unittest
from unittest import mock

import rivo_helper as h

S = {"sessionId": "u", "id": "a", "name": "N", "kind": "interactive", "state": "busy",
     "project": "p", "startedAt": 1, "subagents": 0}


class ReporterTest(unittest.TestCase):
    def setUp(self):
        self.posts, self.status, self.t, self.notes = [], 204, 0.0, []
        quiet = mock.patch.object(h, "print", create=True)  # Reporter logs via print()
        quiet.start()
        self.addCleanup(quiet.stop)

    def fake_post(self, url, token, payload, timeout=10):
        self.posts.append((url, token, payload))
        return self.status

    def make(self):
        return h.Reporter("https://hub/", "t", post=self.fake_post, now=lambda: self.t,
                          notify=lambda title, msg: self.notes.append((title, msg)))

    def test_failed_read_is_never_reported_as_empty(self):
        r = self.make()
        self.assertEqual(r.tick(None), "skipped")
        self.assertEqual(self.posts, [])

    def test_sends_on_change_and_heartbeats_every_30s(self):
        r = self.make()
        self.assertEqual(r.tick([S]), "sent")
        self.assertEqual(self.posts[0][0], "https://hub/api/v1/report")
        self.t = 29
        self.assertEqual(r.tick([S]), "unchanged")
        self.t = 30
        self.assertEqual(r.tick([S]), "sent")
        self.assertEqual(r.tick([S, dict(S, sessionId="v")]), "sent")

    def test_usage_rides_along_and_alone_is_sent_at_most_every_60s(self):
        u1 = {"tokensToday": {"input": 1, "output": 0, "cacheRead": 0, "cacheCreation": 0, "date": "2026-11-18"}, "plan": None}
        u2 = dict(u1, tokensToday=dict(u1["tokensToday"], input=2))
        r = self.make()
        self.assertEqual(r.tick([S], u1), "sent")
        self.assertEqual(self.posts[-1][2], {"sessions": [S], "usage": u1})
        self.t = 10
        self.assertEqual(r.tick([S], u2), "unchanged")      # only usage changed, too soon
        self.t = 20
        self.assertEqual(r.tick([S, dict(S, sessionId="v")], u2), "sent")   # sessions changed: usage goes too
        self.assertEqual(self.posts[-1][2]["usage"], u2)
        self.t = 30
        u3 = dict(u2, plan={"fiveHourPct": 3.0})
        self.assertEqual(r.tick([S, dict(S, sessionId="v")], u3), "unchanged")
        self.t = 50   # heartbeat (30 s after the last send) carries the latest usage
        self.assertEqual(r.tick([S, dict(S, sessionId="v")], u3), "sent")
        self.assertEqual(self.posts[-1][2]["usage"], u3)

    def test_usage_only_change_is_sent_after_60s_without_heartbeat_noise(self):
        u1, u2 = {"plan": None, "tokensToday": None}, {"plan": None, "tokensToday": {"input": 9}}
        with mock.patch.object(h, "HEARTBEAT_SECONDS", 1000):
            r = self.make()
            r.tick([S], u1)
            self.t = 59
            self.assertEqual(r.tick([S], u2), "unchanged")
            self.t = 60
            self.assertEqual(r.tick([S], u2), "sent")
            self.t = 200
            self.assertEqual(r.tick([S], u2), "unchanged")

    def test_no_usage_key_without_usage(self):
        self.make().tick([S])
        self.assertNotIn("usage", self.posts[0][2])

    def test_order_independent(self):
        r = self.make()
        a, b = S, dict(S, sessionId="v")
        r.tick([a, b])
        self.assertEqual(r.tick([b, a]), "unchanged")

    def test_401_pauses_and_notifies_once(self):
        self.status = 401
        r = self.make()
        self.assertEqual(r.tick([S]), "unauthorised")
        self.assertTrue(r.paused)
        self.assertEqual(r.tick([S]), "unauthorised")
        self.assertEqual(len(self.posts), 1)
        self.assertEqual([m for _, m in self.notes], ["Office helper needs re-pairing. Run the installer again."])

    def test_network_error_backs_off(self):
        self.status = 0
        r = self.make()
        self.assertEqual(r.tick([S]), "error")
        for expected in (3, 6, 12, 24, 48, 60, 60):
            self.assertEqual(r.tick([S]), "waiting")
            self.t += expected - 0.5
            self.assertEqual(r.tick([S]), "waiting")
            self.t += 0.5
            self.assertEqual(r.tick([S]), "error")

    def test_422_and_403_are_errors_and_recover(self):
        for st in (422, 403, 429):
            self.posts.clear()
            self.status, self.t = st, 0.0
            r = self.make()
            self.assertEqual(r.tick([S]), "error")
            self.assertEqual(r.tick([S]), "waiting")
            self.status, self.t = 204, 3.0
            self.assertEqual(r.tick([S]), "sent")

    def test_attention_changes_only_new_entries(self):
        w = dict(S, state="waiting")
        self.assertEqual(h.attention_changes({"u": "busy"}, [w]), [w])
        self.assertEqual(h.attention_changes({"u": "waiting"}, [w]), [])
        self.assertEqual(h.attention_changes({}, [w, S]), [w])
        self.assertEqual(h.attention_changes({"u": "waiting"}, [dict(S, state="done")]), [])


    def test_post_json_does_not_follow_redirects(self):
        import threading
        from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
        hits = []

        class H(BaseHTTPRequestHandler):
            def log_message(self, *a):
                pass

            def do_POST(self):
                hits.append(self.path)
                self.rfile.read(int(self.headers.get("Content-Length", "0")))
                self.send_response(302 if self.path == "/api/v1/report" else 204)
                self.send_header("Location", "/elsewhere")
                self.send_header("Content-Length", "0")
                self.end_headers()

            do_GET = do_POST

        srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
        threading.Thread(target=srv.serve_forever, kwargs={"poll_interval": 0.05}, daemon=True).start()
        try:
            url = f"http://127.0.0.1:{srv.server_address[1]}/api/v1/report"
            self.assertEqual(h.post_json(url, "t", {"sessions": []}), 302)
            self.assertEqual(hits, ["/api/v1/report"])
        finally:
            srv.shutdown()
            srv.server_close()

    def test_redirect_is_an_error_for_the_reporter(self):
        self.status = 302
        self.assertEqual(self.make().tick([S]), "error")


    def test_post_json_logs_each_network_failure_reason_once(self):
        h._unreachable_reasons.clear()
        self.addCleanup(h._unreachable_reasons.clear)
        lines = []
        err = h.urllib.error.URLError("[SSL: CERTIFICATE_VERIFY_FAILED] certificate verify failed")
        with mock.patch.object(h._opener, "open", side_effect=err), \
                mock.patch.object(h, "print", create=True, side_effect=lambda *a, **k: lines.append(a[0])):
            self.assertEqual(h.post_json("https://hub/api/v1/report", "secret-token", {"sessions": []}), 0)
            self.assertEqual(h.post_json("https://hub/api/v1/report", "secret-token", {"sessions": []}), 0)
        self.assertEqual(lines, ["rivo-helper: can't reach the hub: [SSL: CERTIFICATE_VERIFY_FAILED] certificate verify failed"])
        self.assertNotIn("secret-token", "".join(lines))

    def test_on_sent_called_only_on_2xx(self):
        sent = []
        u = {"tokensToday": None, "plan": None, "history": [{"date": "2026-11-17", "input": 1}]}
        for st, called in ((204, True), (202, True), (500, False), (401, False)):
            sent.clear()
            self.status, self.t = st, 0.0
            r = h.Reporter("https://hub/", "t", post=self.fake_post, now=lambda: self.t,
                           notify=lambda title, msg: None, on_sent=sent.append)
            r.tick([S], u)
            self.assertEqual(sent, [u] if called else [], st)

    def test_notifications_are_silent(self):
        with mock.patch.object(h.subprocess, "run") as run:
            h.macos_notify("T", "M")
        script = run.call_args[0][0][2]
        self.assertIn('display notification "M" with title "T"', script)
        self.assertNotIn("sound", script)


if __name__ == "__main__":
    unittest.main()
