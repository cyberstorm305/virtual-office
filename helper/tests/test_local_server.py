import os
import sys
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
import http.client
import json
import shutil
import subprocess
import tempfile
import threading
import unittest
from unittest import mock

import rivo_local as L

REAL_SESSION_ACTION = L.session_action

SID = "11111111-2222-3333-4444-555555555555"
HUB = "http://localhost:8080"
LOCAL = "http://localhost:7777"
PAYLOAD = 'x" & do shell script "rm'
RAW = {"sessionId": SID, "id": "a1", "name": "Bob", "kind": "background", "state": "busy",
       "cwd": "/Users/x/Sites/proj", "pid": 42}


class Base(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.state = L.LocalState(os.path.join(self.tmp.name, "parked.json"))
        self.state.update([dict(RAW)], subagent_count=lambda sid: 0)
        self.acts = []
        p = mock.patch.object(L, "session_action",
                              side_effect=lambda action, s, app="terminal": self.acts.append((action, s["sessionId"], app)) or (True, "done"))
        p.start()
        self.addCleanup(p.stop)
        self.addCleanup(self.tmp.cleanup)

    def act(self, action, origin, confirm, sid=SID, app="terminal"):
        return L.handle_action(action, sid, app, origin, confirm=confirm, state=self.state)


class HandleActionTest(Base):
    def never(self, name, action, project=""):
        self.fail("confirm must not be called")

    def test_unknown_origin_refused(self):
        self.assertEqual(self.act("open", "https://evil.test", self.never)[0], 403)
        self.assertEqual(self.act("close", "https://evil.test", self.never)[0], 403)
        self.assertEqual(self.act("close", None, self.never)[0], 403)
        self.assertEqual(self.acts, [])

    def test_open_from_hub_runs_without_confirm(self):
        code, body = self.act("open", HUB, self.never)
        self.assertEqual((code, body), (200, {"ok": True, "message": "Opened on the Mac."}))
        self.assertEqual(self.acts, [("open", SID, "terminal")])

    def test_termius_from_hub_refused(self):
        code, body = self.act("open", HUB, self.never, app="termius")
        self.assertEqual((code, body["message"]), (403, "Open Termius from the local office."))
        self.assertEqual(self.acts, [])
        self.assertEqual(self.act("open", LOCAL, self.never, app="termius")[0], 200)
        self.assertEqual(self.acts, [("open", SID, "termius")])

    def test_hub_messages_never_carry_cwd_or_output(self):
        leak = "cd /Users/x/Sites/proj && claude attach a1\nsecret stderr"
        with mock.patch.object(L, "session_action", return_value=(True, leak)):
            for action, confirm in (("open", self.never), ("close", lambda n, a, p="": True)):
                code, body = self.act(action, HUB, confirm)
                self.assertEqual(code, 200)
                self.assertNotIn("/Users/x", json.dumps(body))
                self.assertNotIn("secret", json.dumps(body))
            self.assertEqual(self.act("close", HUB, lambda n, a, p="": True)[1]["message"], "Stopped.")
        with mock.patch.object(L, "session_action", return_value=(False, leak)):
            self.assertEqual(self.act("open", HUB, self.never)[1]["message"], "Couldn't do that on the Mac.")
            self.assertEqual(self.act("open", LOCAL, self.never)[1]["message"], leak)  # local page: today's text

    def test_action_exception_is_500(self):
        for exc in (OSError("x"), subprocess.TimeoutExpired("claude", 60), ValueError("pid")):
            with mock.patch.object(L, "session_action", side_effect=exc):
                self.assertEqual(self.act("open", LOCAL, self.never),
                                 (500, {"ok": False, "message": "Couldn't do that on the Mac."}))

    def test_run_claude_missing_binary(self):
        with mock.patch.object(L.subprocess, "run", side_effect=FileNotFoundError()):
            self.assertEqual(L.run_claude("stop", "a1"), (False, "Couldn't run claude"))

    def test_session_changed_during_dialog(self):
        def finish_then_change(new):
            def confirm(n, a, p=""):
                self.state.update(new, subagent_count=lambda sid: 0)
                return True
            return confirm
        for new in ([], [dict(RAW, state="done")], [dict(RAW, kind="interactive")], [dict(RAW, pid=43)]):
            code, body = self.act("close", HUB, finish_then_change(new))
            self.assertEqual((code, body["message"]),
                             (409, "That agent changed while you were deciding. Try again."), new)
            self.state.update([dict(RAW)], subagent_count=lambda sid: 0)
        self.assertEqual(self.acts, [])
        self.assertEqual(self.act("close", HUB, finish_then_change([dict(RAW, state="waiting")]))[0], 200)

    def test_any_action_exception_is_500(self):
        with mock.patch.object(L, "session_action", REAL_SESSION_ACTION):
            self.state.update([{k: v for k, v in RAW.items() if k != "id"}], subagent_count=lambda sid: 0)
            for origin in (LOCAL, HUB):
                code, body = self.act("close", origin, lambda n, a, p="": True)
                self.assertEqual((code, body), (500, {"ok": False, "message": "Couldn't do that on the Mac."}))

    def test_one_dialog_at_a_time(self):
        self.assertTrue(L._confirm_lock.acquire(blocking=False))
        try:
            code, body = self.act("close", HUB, self.never)
        finally:
            L._confirm_lock.release()
        self.assertEqual((code, body["message"]), (409, "Another confirmation is already open on the Mac."))
        self.assertEqual(self.acts, [])

    def test_stop_from_hub_requires_native_confirm(self):
        asked = []
        code, body = self.act("close", HUB, lambda n, a, p="": asked.append((n, a, p)) or False)
        self.assertEqual((code, body["message"]), (409, "Cancelled on the Mac."))
        self.assertEqual(asked, [("Bob", "Stop", "proj")])
        self.assertEqual(self.acts, [])
        code, body = self.act("close", HUB, lambda n, a, p="": True)
        self.assertEqual(code, 200)
        self.assertEqual(self.acts, [("close", SID, "terminal")])

    def test_close_label_matches_what_close_does(self):
        self.assertEqual(L.close_label({"kind": "background", "state": "busy"}), "Stop")
        self.assertEqual(L.close_label({"kind": "background", "state": "done"}), "Remove")
        self.assertEqual(L.close_label({"kind": "background", "status": "stopped"}), "Remove")
        self.assertEqual(L.close_label({"kind": "interactive", "state": "idle"}), "Quit")

    def test_stop_from_local_page_skips_native_confirm(self):
        for origin in (LOCAL, "http://127.0.0.1:7777"):
            code, _ = self.act("close", origin, self.never)
            self.assertEqual(code, 200)
        self.assertEqual(len(self.acts), 2)

    def test_unknown_session_404(self):
        code, body = self.act("close", HUB, self.never, sid="nope")
        self.assertEqual(code, 404)
        self.assertEqual(self.act("open", LOCAL, self.never, sid=None)[0], 404)
        self.assertEqual(self.act("open", LOCAL, self.never, sid=["x"])[0], 404)
        self.assertEqual(self.acts, [])

    def test_park_from_hub_without_confirm_and_auto_wake(self):
        code, body = self.act("park", HUB, self.never)
        self.assertEqual((code, body["ok"]), (200, True))
        self.assertTrue(self.state.find(SID)["parked"])
        with open(self.state.parked_file) as f:
            self.assertEqual(json.load(f), {SID: "busy"})
        self.state.update([dict(RAW)], subagent_count=lambda sid: 0)
        self.assertTrue(self.state.find(SID)["parked"])
        self.state.update([dict(RAW, state="waiting")], subagent_count=lambda sid: 0)
        self.assertFalse(self.state.find(SID)["parked"])
        self.act("park", LOCAL, self.never)
        self.assertEqual(self.act("unpark", HUB, self.never)[0], 200)
        self.assertFalse(self.state.find(SID)["parked"])

    def test_unknown_action_404(self):
        self.assertEqual(self.act("rm -rf", LOCAL, self.never)[0], 404)


class ConfirmDialogTest(unittest.TestCase):
    def run_dialog(self, name, action, rc=0, out=""):
        calls = []

        def fake(args, **kw):
            calls.append((args, kw))
            return subprocess.CompletedProcess(args, rc, out, "")
        return L.confirm_dialog(name, action, PAYLOAD, run=fake), calls

    def test_dialog_text_is_escaped(self):
        ok, calls = self.run_dialog(PAYLOAD, "Stop", out="confirmed:Stop\n")
        self.assertTrue(ok)
        (args, kw), = calls
        # Name and action travel as argv; the script itself is constant and never contains them.
        self.assertEqual(args, ["osascript", "-", PAYLOAD, "Stop", PAYLOAD])
        self.assertEqual(kw["input"], L.CONFIRM_SCRIPT)
        self.assertNotIn(PAYLOAD, kw["input"])
        self.assertNotIn("shell script", kw["input"])
        self.assertNotIn("-e", args)

    def test_script_shape(self):
        s = L.CONFIRM_SCRIPT
        for part in ('on run argv', 'item 3 of argv', 'buttons {"Cancel", actionName}', 'default button "Cancel"',
                     'cancel button "Cancel"', "with icon", "giving up after 60"):
            self.assertIn(part, s)

    def test_only_the_action_button_confirms(self):
        self.assertFalse(self.run_dialog("Bob", "Stop", out="cancel\n")[0])
        self.assertFalse(self.run_dialog("Bob", "Stop", out="timeout\n")[0])
        self.assertFalse(self.run_dialog("Bob", "Stop", rc=1, out="confirmed:Stop")[0])
        self.assertFalse(self.run_dialog("Bob", "Quit", out="confirmed:Stop")[0])

        def boom(*a, **k):
            raise subprocess.TimeoutExpired("osascript", 75)
        self.assertFalse(L.confirm_dialog("Bob", "Stop", run=boom))

    @unittest.skipUnless(sys.platform == "darwin", "macOS only")
    def test_payload_survives_osascript_argv(self):
        # Real osascript, but a script with no dialog: proves argv is data, not code.
        script = 'on run argv\nreturn item 1 of argv\nend run\n'
        out = subprocess.run(["osascript", "-", PAYLOAD, "Stop"], input=script,
                             capture_output=True, text=True, timeout=10)
        self.assertEqual(out.stdout.strip(), PAYLOAD)


class NotifyChangesTest(unittest.TestCase):
    def test_notifies_new_needs_you_skipping_parked_and_first_snapshot(self):
        notes = []
        note = lambda t, m: notes.append((t, m))
        s = [dict(RAW, state="waiting", parked=False), dict(RAW, sessionId="p", state="idle", parked=True)]
        prev = L.notify_changes(None, s, notify=note)
        self.assertEqual(notes, [])
        prev = L.notify_changes(prev, s, notify=note)
        self.assertEqual(notes, [])
        prev = L.notify_changes(prev, [dict(RAW, state="busy", parked=False)], notify=note)
        bg = {k: v for k, v in RAW.items() if k != "state"}
        L.notify_changes(prev, [dict(bg, status="blocked", parked=False),
                                dict(RAW, sessionId="p", state="waiting", parked=True)], notify=note)
        self.assertEqual(len(notes), 1)
        self.assertEqual(notes[0][0], "Bob")
        self.assertIn("blocked", notes[0][1])


class BindTest(unittest.TestCase):
    def test_binds_loopback_only(self):
        self.assertEqual(L.BIND_HOST, "127.0.0.1")
        self.assertEqual(L.PORT, 7777)
        srv = L.make_server(port=0)
        try:
            self.assertEqual(srv.server_address[0], "127.0.0.1")
        finally:
            srv.server_close()

    def test_allowed_origins_exact(self):
        self.assertEqual(L.ALLOWED_ORIGINS, {HUB, "http://localhost:7777", "http://127.0.0.1:7777"})
        self.assertEqual(L.HUB_ORIGIN, HUB)


class ServerTest(Base):
    def setUp(self):
        super().setUp()
        self.srv = L.make_server(port=0, state=self.state)
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, kwargs={"poll_interval": 0.05}, daemon=True).start()
        self.addCleanup(self.srv.server_close)
        self.addCleanup(self.srv.shutdown)
        self.confirms = []
        p = mock.patch.object(L, "confirm_dialog", side_effect=lambda n, a, p="": self.confirms.append((n, a)) or False)
        p.start()
        self.addCleanup(p.stop)

    def req(self, method, path, origin=None, body=None, host=None, extra=None, token=True):
        c = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        headers = {"Host": host or f"127.0.0.1:{self.port}", **(extra or {})}
        if token and method == "POST" and origin in L.LOCAL_ORIGINS:
            headers.setdefault("X-Rivo-Action", self.srv.action_token)
        if origin:
            headers["Origin"] = origin
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        c.request(method, path, body=data, headers=headers)
        r = c.getresponse()
        raw = r.read()
        c.close()
        return r.status, {k.lower(): v for k, v in r.getheaders()}, raw

    def test_health_for_hub_has_cors_never_star(self):
        code, h, raw = self.req("GET", "/health", HUB)
        self.assertEqual((code, json.loads(raw)), (200, {"ok": True}))
        self.assertEqual(h["access-control-allow-origin"], HUB)
        self.assertEqual(h["vary"], "Origin")

    def test_options_from_hub_has_pna_and_no_star(self):
        code, h, _ = self.req("OPTIONS", "/api/session/open", HUB)
        self.assertEqual(code, 204)
        self.assertEqual(h["access-control-allow-origin"], HUB)
        self.assertEqual(h["access-control-allow-private-network"], "true")
        self.assertEqual(h["access-control-allow-headers"], "Content-Type")
        self.assertEqual(h["access-control-allow-methods"], "GET, POST, OPTIONS")
        self.assertEqual(h["vary"], "Origin")
        self.assertNotIn("*", "".join(h.values()))

    def test_disallowed_origin_gets_no_cors(self):
        code, h, _ = self.req("OPTIONS", "/api/session/open", "https://evil.test")
        self.assertEqual(code, 403)
        self.assertNotIn("access-control-allow-origin", h)
        code, h, _ = self.req("GET", "/health", "https://evil.test")
        self.assertEqual(code, 403)
        self.assertNotIn("access-control-allow-origin", h)

    def test_post_without_origin_403(self):
        code, _, _ = self.req("POST", "/api/session/close", None, {"sessionId": SID})
        self.assertEqual(code, 403)
        self.assertEqual(self.acts, [])

    def test_post_unknown_origin_403_before_anything_runs(self):
        code, h, _ = self.req("POST", "/api/session/open", "https://evil.test", {"sessionId": SID})
        self.assertEqual(code, 403)
        self.assertNotIn("access-control-allow-origin", h)
        self.assertEqual(self.acts, [])

    def test_hub_sessions_list_refused(self):
        code, h, _ = self.req("GET", "/api/sessions", HUB)
        self.assertEqual(code, 403)

    def test_local_sessions_list(self):
        self.state.park(SID, True)
        code, _, raw = self.req("GET", "/api/sessions")
        data = json.loads(raw)
        self.assertEqual(code, 200)
        self.assertTrue(data["canControl"])
        s, = data["sessions"]
        self.assertEqual((s["sessionId"], s["parked"], s["subagents"]), (SID, True, 0))

    def test_rebound_host_refused(self):
        code, _, _ = self.req("GET", "/api/sessions", host=f"evil.test:{self.port}")
        self.assertEqual(code, 403)

    def test_pages_served(self):
        for path, needle in (("/", b"<"), ("/2d", b"<")):
            code, _, raw = self.req("GET", path)
            self.assertEqual(code, 200, path)
            self.assertIn(needle, raw[:16])
        self.assertEqual(self.req("GET", "/nope")[0], 404)

    def test_close_from_hub_goes_through_dialog(self):
        code, h, raw = self.req("POST", "/api/session/close", HUB, {"sessionId": SID})
        self.assertEqual(code, 409)
        self.assertEqual(json.loads(raw)["message"], "Cancelled on the Mac.")
        self.assertEqual(h["access-control-allow-origin"], HUB)
        self.assertEqual(self.confirms, [("Bob", "Stop")])
        self.assertEqual(self.acts, [])

    def test_open_from_hub_runs(self):
        code, _, raw = self.req("POST", "/api/session/open", HUB, {"sessionId": SID})
        self.assertEqual((code, json.loads(raw)), (200, {"ok": True, "message": "Opened on the Mac."}))
        self.assertEqual(self.acts, [("open", SID, "terminal")])
        self.assertEqual(self.confirms, [])
        self.assertEqual(self.req("POST", "/api/session/open", HUB, {"sessionId": SID, "app": "termius"})[0], 403)
        self.assertEqual(len(self.acts), 1)

    def test_no_hub_response_contains_cwd(self):
        self.state.update([dict(RAW, state="waiting")], subagent_count=lambda sid: 0)
        bodies = []
        for method, path, body in (("GET", "/health", None), ("GET", "/api/sessions", None), ("GET", "/", None),
                                   ("POST", "/api/session/open", {"sessionId": SID}),
                                   ("POST", "/api/session/open", {"sessionId": SID, "app": "termius"}),
                                   ("POST", "/api/session/close", {"sessionId": SID}),
                                   ("POST", "/api/session/park", {"sessionId": SID}),
                                   ("POST", "/api/session/unpark", {"sessionId": SID})):
            bodies.append(self.req(method, path, HUB, body)[2])
        with mock.patch.object(L, "session_action", return_value=(False, "cd /Users/x/Sites/proj failed")):
            bodies.append(self.req("POST", "/api/session/open", HUB, {"sessionId": SID})[2])
        for raw in bodies:
            self.assertNotIn(b"/Users/x", raw)
            self.assertNotIn(b"Sites", raw)

    def test_frame_headers_on_every_response(self):
        cases = [("GET", "/", None, None), ("GET", "/2d", None, None),
                 ("HEAD", "/", None, None), ("GET", "/api/sessions", None, None), ("GET", "/health", HUB, None),
                 ("GET", "/nope", None, None), ("GET", "/api/sessions", "https://evil.test", None),
                 ("OPTIONS", "/api/session/open", HUB, None), ("OPTIONS", "/x", "https://evil.test", None),
                 ("POST", "/api/session/open", HUB, {"sessionId": SID}),
                 ("POST", "/api/session/open", None, {"sessionId": SID}),
                 ("POST", "/api/session/open", LOCAL, None)]
        for method, path, origin, body in cases:
            code, h, _ = self.req(method, path, origin, body)
            self.assertEqual(h.get("x-frame-options"), "DENY", (method, path, code))
            self.assertEqual(h.get("content-security-policy"), "frame-ancestors 'none'", (method, path, code))

    def test_head_mirrors_get(self):
        code, h, raw = self.req("HEAD", "/2d")
        self.assertEqual((code, raw), (200, b""))
        self.assertEqual(h["content-type"], "text/html; charset=utf-8")
        self.assertGreater(int(h["content-length"]), 1000)

    def test_framed_page_loads_refused(self):
        for path in ("/", "/2d", "/3d", "/index.html"):
            for dest in ("iframe", "frame", "embed", "object"):
                self.assertEqual(self.req("GET", path, extra={"Sec-Fetch-Dest": dest})[0], 403, (path, dest))
            self.assertEqual(self.req("GET", path, extra={"Sec-Fetch-Dest": "document"})[0], 200)

    def test_local_origin_post_must_be_same_origin(self):
        for site in ("cross-site", "same-site", "none"):
            code, _, _ = self.req("POST", "/api/session/close", LOCAL, {"sessionId": SID},
                                  extra={"Sec-Fetch-Site": site})
            self.assertEqual(code, 403, site)
        self.assertEqual(self.acts, [])
        code, _, _ = self.req("POST", "/api/session/close", LOCAL, {"sessionId": SID},
                              extra={"Sec-Fetch-Site": "same-origin"})
        self.assertEqual(code, 200)
        # The hub's own cross-site POSTs are still judged by the hub rules (dialog), not refused here.
        code, _, _ = self.req("POST", "/api/session/close", HUB, {"sessionId": SID},
                              extra={"Sec-Fetch-Site": "cross-site"})
        self.assertEqual(code, 409)

    def test_close_from_local_page_skips_dialog(self):
        code, _, _ = self.req("POST", "/api/session/close", LOCAL, {"sessionId": SID})
        self.assertEqual(code, 200)
        self.assertEqual(self.confirms, [])
        self.assertEqual(self.acts, [("close", SID, "terminal")])

    def test_park_from_hub_works(self):
        code, _, _ = self.req("POST", "/api/session/park", HUB, {"sessionId": SID})
        self.assertEqual(code, 200)
        self.assertTrue(self.state.find(SID)["parked"])
        self.assertEqual(self.confirms, [])

    def test_open_agent_view_from_hub_refused(self):
        with mock.patch.object(L, "open_in_terminal") as term:
            self.assertEqual(self.req("POST", "/api/open-agent-view", HUB)[0], 403)
            term.assert_not_called()
            self.assertEqual(self.req("POST", "/api/open-agent-view", LOCAL)[0], 200)
            term.assert_called_once()

    def test_bad_json_400(self):
        c = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        c.request("POST", "/api/session/open", body=b"{nope",
                  headers={"Origin": LOCAL, "Content-Type": "application/json",
                           "X-Rivo-Action": self.srv.action_token})
        self.assertEqual(c.getresponse().status, 400)
        c.close()


    # ---- action token
    def test_token_only_in_pages_the_person_opened(self):
        tok = self.srv.action_token
        self.assertGreaterEqual(len(tok), 40)
        for path in ("/", "/3d", "/2d", "/index.html"):
            for site in (None, "none"):
                extra = {"Sec-Fetch-Site": site} if site else None
                code, _, raw = self.req("GET", path, extra=extra)
                self.assertEqual(code, 200)
                self.assertIn(f"const serverToken = {json.dumps(tok)}, mayUseStored = false".encode(), raw, (path, site))
                self.assertLess(raw.index(tok.encode()), raw.lower().index(b"</head>"))
            code, _, raw = self.req("GET", path, extra={"Sec-Fetch-Site": "same-origin"})
            self.assertNotIn(tok.encode(), raw, path)
            self.assertIn(b"const serverToken = null, mayUseStored = true", raw)
            self.assertIn(b"sessionStorage", raw)
            for site in ("cross-site", "same-site"):
                code, _, raw = self.req("GET", path, extra={"Sec-Fetch-Site": site})
                self.assertEqual(code, 200)
                self.assertNotIn(tok.encode(), raw, (path, site))
                self.assertIn(b"const serverToken = null, mayUseStored = false", raw)
                self.assertIn(json.dumps(L.VIEW_ONLY_BANNER).encode(), raw)

    def test_fetch_wrapper_adds_header_only_same_origin_posts(self):
        js = L._ACTION_SCRIPT
        self.assertIn("new URL(req ? req.url : String(input), location.href)", js)
        self.assertIn('url.origin !== location.origin || method !== "POST") return realFetch(input, init)', js)
        self.assertEqual(js.count("headers.set("), 1)
        self.assertNotIn("innerHTML", js)

    def test_local_posts_need_the_token(self):
        routes = [("/api/session/open", {"sessionId": SID}), ("/api/session/close", {"sessionId": SID}),
                  ("/api/session/park", {"sessionId": SID}), ("/api/session/unpark", {"sessionId": SID}),
                  ("/api/open-agent-view", None), ("/api/test-notification", None)]
        with mock.patch.object(L, "open_in_terminal") as term, mock.patch.object(L, "macos_notify") as note:
            for path, body in routes:
                for bad in ({}, {"X-Rivo-Action": "wrong"}, {"X-Rivo-Action": ""}):
                    code, _, raw = self.req("POST", path, LOCAL, body, extra=bad, token=bool(bad))
                    self.assertEqual(code, 403, (path, bad))
                    self.assertEqual(json.loads(raw)["message"], L.NEED_TOKEN)
            self.assertEqual(self.acts, [])
            term.assert_not_called()
            note.assert_not_called()
            self.assertFalse(self.state.find(SID)["parked"])
            for path, body in routes:
                self.assertEqual(self.req("POST", path, LOCAL, body)[0], 200, path)
            self.assertEqual([a[0] for a in self.acts], ["open", "close"])
            term.assert_called_once()
            note.assert_called_once()

    def test_hub_posts_do_not_use_the_token(self):
        code, _, raw = self.req("POST", "/api/session/open", HUB, {"sessionId": SID})
        self.assertEqual((code, json.loads(raw)["ok"]), (200, True))
        self.assertEqual(self.req("POST", "/api/session/close", HUB, {"sessionId": SID})[0], 409)
        self.assertEqual(self.confirms, [("Bob", "Stop")])
        # A token doesn't turn a hub close into a local (no-dialog) close.
        self.assertEqual(self.req("POST", "/api/session/close", HUB, {"sessionId": SID},
                                  extra={"X-Rivo-Action": self.srv.action_token})[0], 409)

    def test_token_never_in_json_or_hub_responses(self):
        tok = self.srv.action_token.encode()
        for method, path, origin, body in (("GET", "/api/sessions", None, None), ("GET", "/health", None, None),
                                           ("GET", "/health", HUB, None), ("GET", "/api/share-info", None, None),
                                           ("GET", "/", HUB, None), ("OPTIONS", "/", HUB, None),
                                           ("POST", "/api/session/open", HUB, {"sessionId": SID}),
                                           ("POST", "/api/session/park", LOCAL, {"sessionId": SID})):
            code, h, raw = self.req(method, path, origin, body)
            self.assertNotIn(tok, raw, (method, path, origin))
            self.assertNotIn(tok.decode(), "".join(h.values()))

    def test_local_action_exception_is_500(self):
        with mock.patch.object(L, "open_in_terminal", side_effect=RuntimeError("boom")):
            code, _, raw = self.req("POST", "/api/open-agent-view", LOCAL)
        self.assertEqual((code, json.loads(raw)["message"]), (500, "Couldn't do that on the Mac."))

    # ---- vendored three.js
    def test_page_import_map_points_at_vendor(self):
        code, _, raw = self.req("GET", "/")
        self.assertEqual(code, 200)
        self.assertNotIn(b"cdn.jsdelivr.net", raw)
        self.assertIn(b'"three": "/vendor/three/three.module.js"', raw)
        self.assertIn(b'"three/addons/": "/vendor/three/addons/"', raw)
        with open(os.path.join(L.PAGES_DIR, "office3d.html"), "rb") as f:
            self.assertIn(b"cdn.jsdelivr.net/npm/three@0.160.0", f.read())  # file on disk untouched

    def test_no_page_loads_three_from_the_cdn(self):
        for path in L.PAGES:
            code, _, raw = self.req("GET", path)
            self.assertEqual(code, 200, path)
            self.assertNotIn(b"cdn.jsdelivr.net", raw, path)

    def test_every_three_specifier_resolves_to_a_vendored_file(self):
        import posixpath
        import re

        def resolve(spec):
            if spec == "three":
                return "/vendor/three/three.module.js"
            return "/vendor/three/addons/" + spec[len("three/addons/"):]

        specs = set()
        for path in L.PAGES:
            _, _, raw = self.req("GET", path)
            specs.update(m.group(1).decode() for m in re.finditer(rb"""['"](three(?:/addons/[^'"]*)?)['"]""", raw))
        self.assertIn("three", specs)
        for spec in specs - {"three/addons/"}:  # the import-map prefix key, not a file
            self.assertIn(resolve(spec), L.VENDOR_FILES, spec)
        for url, rel in L.VENDOR_FILES.items():  # imports inside the vendored files
            with open(os.path.join(L.VENDOR_DIR, rel), encoding="utf-8") as f:
                src = f.read()
            for m in re.finditer(r"""from\s+['"]([^'"]+)['"]""", src):
                spec = m.group(1)
                if spec == "three" or spec.startswith("three/addons/"):
                    target = resolve(spec)
                else:
                    target = posixpath.normpath(posixpath.join(posixpath.dirname(url), spec))
                self.assertIn(target, L.VENDOR_FILES, f"{url} imports {spec}")

    def test_vendor_files_served_as_js(self):
        for path in L.VENDOR_FILES:
            code, h, raw = self.req("GET", path, extra={"Origin": LOCAL})
            self.assertEqual(code, 200, path)
            self.assertEqual(h["content-type"], "text/javascript; charset=utf-8")
            self.assertEqual(h["x-frame-options"], "DENY")
            self.assertGreater(len(raw), 1000)

    def test_vendor_route_refuses_anything_else(self):
        for path in ("/vendor/three/../../rivo_local.py", "/vendor/three/..%2F..%2Frivo_local.py",
                     "/vendor/three/SOURCE.txt", "/vendor/three/addons/controls/../../three.module.js",
                     "/vendor/three/", "/vendor/three/addons/controls/DragControls.js", "/vendor/../index.html"):
            code, _, raw = self.req("GET", path)
            self.assertEqual(code, 404, path)
            self.assertNotIn(b"import", raw)

    def test_vendor_hashes_match_source_txt(self):
        import hashlib
        with open(os.path.join(L.VENDOR_DIR, "SOURCE.txt")) as f:
            source = f.read()
        for rel in L.VENDOR_FILES.values():
            with open(os.path.join(L.VENDOR_DIR, rel), "rb") as f:
                self.assertIn("sha256 " + hashlib.sha256(f.read()).hexdigest(), source, rel)

    # ---- avatar, done-today, page URLs
    def test_every_url_the_pages_fetch_is_served(self):
        import re
        urls = set()
        for name in ("office3d.html", "index.html"):
            with open(os.path.join(L.PAGES_DIR, name), encoding="utf-8") as f:
                urls.update(re.findall(r"""fetch\(\s*[`"'](/[^`"'$?]*)""", f.read()))
        self.assertTrue({"/api/done-today", "/api/me/avatar", "/api/sessions", "/api/open-agent-view"} <= urls, urls)
        for url in urls:
            if url == "/api/session/":  # `/api/session/${action}`
                for action in ("open", "close", "park", "unpark"):
                    self.assertNotEqual(self.req("POST", url + action, LOCAL, {"sessionId": SID})[0], 404, action)
            elif url in ("/api/open-agent-view", "/api/test-notification"):
                with mock.patch.object(L, "open_in_terminal"), mock.patch.object(L, "macos_notify"):
                    self.assertEqual(self.req("POST", url, LOCAL)[0], 200, url)
            elif url == "/api/me/avatar":
                self.assertEqual(self.req("GET", url)[0], 200)
                self.assertEqual(self.req("POST", url, LOCAL, {})[0], 200)
            else:
                self.assertEqual(self.req("GET", url)[0], 200, url)

    def avatar_file(self):
        return os.path.join(self.tmp.name, "avatar.json")

    def test_avatar_default_then_saved(self):
        code, _, raw = self.req("GET", "/api/me/avatar")
        self.assertEqual((code, json.loads(raw)), (200, L.AVATAR_DEFAULT))
        code, _, raw = self.req("POST", "/api/me/avatar", LOCAL,
                                {"skin": "#c98e64", "hairStyle": 3, "hat": True, "evil": "x"})
        want = dict(L.AVATAR_DEFAULT, skin="#c98e64", hairStyle=3, hat=True)
        self.assertEqual((code, json.loads(raw)), (200, {"ok": True, "avatar": want}))
        with open(self.avatar_file()) as f:
            self.assertEqual(json.load(f), want)
        self.assertFalse(os.path.exists(self.avatar_file() + ".tmp"))
        self.assertEqual(json.loads(self.req("GET", "/api/me/avatar")[2]), want)

    def test_avatar_validation(self):
        bad = [{"skin": "#000000"}, {"skin": 3}, {"hairStyle": 9}, {"hairStyle": True}, {"hairStyle": "1"},
               {"hairStyle": 1.0}, {"glasses": 1}, {"beard": "yes"}, {"top": None}, [], "x"]
        for body in bad:
            code, _, raw = self.req("POST", "/api/me/avatar", LOCAL, body)
            self.assertEqual(code, 400, body)
            self.assertFalse(json.loads(raw)["ok"])
        self.assertFalse(os.path.exists(self.avatar_file()))

    def test_avatar_body_cap_and_bad_json(self):
        big = {"skin": "#e8b48f", "pad": "x" * 3000}
        self.assertEqual(self.req("POST", "/api/me/avatar", LOCAL, big)[0], 400)
        c = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        c.request("POST", "/api/me/avatar", body=b"{nope", headers={
            "Origin": LOCAL, "X-Rivo-Action": self.srv.action_token, "Host": f"127.0.0.1:{self.port}"})
        self.assertEqual(c.getresponse().status, 400)
        c.close()
        self.assertFalse(os.path.exists(self.avatar_file()))

    def test_deeply_nested_json_is_a_400_not_a_dropped_connection(self):
        c = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        c.request("POST", "/api/session/open", body=b"[" * 60000, headers={
            "Origin": LOCAL, "X-Rivo-Action": self.srv.action_token, "Host": f"127.0.0.1:{self.port}"})
        self.assertEqual(c.getresponse().status, 400)
        c.close()

    def test_avatar_post_without_content_length_is_an_empty_object(self):
        # No Content-Length means no body is read: {} is valid, so the defaults are saved (200).
        import socket
        with socket.create_connection(("127.0.0.1", self.port), timeout=5) as sock:
            sock.sendall(("POST /api/me/avatar HTTP/1.1\r\nHost: 127.0.0.1:%d\r\nOrigin: %s\r\n"
                          "X-Rivo-Action: %s\r\nConnection: close\r\n\r\n"
                          % (self.port, LOCAL, self.srv.action_token)).encode())
            reply = sock.recv(65536)
        self.assertTrue(reply.startswith(b"HTTP/1.0 200") or reply.startswith(b"HTTP/1.1 200"), reply[:40])
        with open(self.avatar_file()) as f:
            self.assertEqual(json.load(f), L.AVATAR_DEFAULT)

    def test_avatar_post_needs_token_and_local_origin(self):
        body = {"hat": True}
        self.assertEqual(self.req("POST", "/api/me/avatar", LOCAL, body, token=False)[0], 403)
        self.assertEqual(self.req("POST", "/api/me/avatar", LOCAL, body, extra={"X-Rivo-Action": "wrong"})[0], 403)
        self.assertEqual(self.req("POST", "/api/me/avatar", None, body)[0], 403)
        self.assertEqual(self.req("POST", "/api/me/avatar", LOCAL, body, extra={"Sec-Fetch-Site": "cross-site"})[0], 403)
        # the hub is refused even with the token
        self.assertEqual(self.req("POST", "/api/me/avatar", HUB, body,
                                  extra={"X-Rivo-Action": self.srv.action_token})[0], 403)
        self.assertFalse(os.path.exists(self.avatar_file()))

    def test_avatar_and_done_today_gets_refuse_hub_and_rebinding(self):
        for path in ("/api/me/avatar", "/api/done-today"):
            self.assertEqual(self.req("GET", path, HUB)[0], 403, path)
            self.assertEqual(self.req("GET", path, "https://evil.test")[0], 403, path)
            self.assertEqual(self.req("GET", path, host="evil.test")[0], 403, path)
            code, h, _ = self.req("GET", path)
            self.assertEqual(h["x-frame-options"], "DENY")

    def test_done_today_served_and_holds_no_path(self):
        self.state.update([dict(RAW, startedAt=5)], subagent_count=lambda sid: 0)
        self.state.update([dict(RAW, state="done", startedAt=5)], subagent_count=lambda sid: 0)
        code, _, raw = self.req("GET", "/api/done-today")
        self.assertEqual(code, 200)
        items = json.loads(raw)["items"]
        self.assertEqual([(i["name"], i["project"], i["startedAt"]) for i in items], [("Bob", "proj", 5)])
        self.assertNotIn(b"/Users", raw)


class AtomicWriteTest(unittest.TestCase):
    def test_planted_symlinks_are_never_followed(self):
        with tempfile.TemporaryDirectory() as d:
            victim = os.path.join(d, "victim")
            with open(victim, "w") as f:
                f.write("keep")
            target = os.path.join(d, "avatar.json")
            os.symlink(victim, target + ".tmp")                      # the old fixed temp name
            os.symlink(victim, os.path.join(d, ".avatar.json.abcd1234.tmp"))  # a random-looking name
            L.write_json_atomic(target, {"a": 1})
            with open(victim) as f:
                self.assertEqual(f.read(), "keep")
            self.assertTrue(os.path.isfile(target) and not os.path.islink(target))
            self.assertEqual(os.stat(target).st_mode & 0o777, 0o600)
            with open(target) as f:
                self.assertEqual(json.load(f), {"a": 1})
            # a symlink planted at the final name is replaced, not written through
            os.remove(target)
            os.symlink(victim, target)
            L.write_json_atomic(target, {"a": 2})
            self.assertFalse(os.path.islink(target))
            with open(victim) as f:
                self.assertEqual(f.read(), "keep")

    def test_failed_write_leaves_no_temp_file_and_keeps_the_old_one(self):
        with tempfile.TemporaryDirectory() as d:
            target = os.path.join(d, "x.json")
            L.write_json_atomic(target, {"ok": 1})
            with self.assertRaises(TypeError):
                L.write_json_atomic(target, {"bad": object()})
            self.assertEqual(sorted(os.listdir(d)), ["x.json"])
            with open(target) as f:
                self.assertEqual(json.load(f), {"ok": 1})

    def test_all_state_files_go_through_it(self):
        with tempfile.TemporaryDirectory() as d:
            state = L.LocalState(os.path.join(d, "parked.json"))
            state.update([{"sessionId": "a", "state": "busy"}], subagent_count=lambda s: 0)
            state.park("a", True)
            state.save_avatar(dict(L.AVATAR_DEFAULT))
            state.update([{"sessionId": "a", "state": "done"}], subagent_count=lambda s: 0)
            for name in ("parked.json", "avatar.json", "done-today.json"):
                st = os.stat(os.path.join(d, name))
                self.assertEqual(st.st_mode & 0o777, 0o600, name)
            self.assertEqual(sorted(os.listdir(d)), ["avatar.json", "done-today.json", "parked.json"])

    def test_done_write_failure_logs_once(self):
        import contextlib
        import io
        with tempfile.TemporaryDirectory() as d:
            state = L.LocalState(os.path.join(d, "parked.json"))
            out = io.StringIO()
            with mock.patch.object(L, "write_json_atomic", side_effect=OSError("/secret/path")), \
                 contextlib.redirect_stdout(out):
                for sid in ("a", "b"):
                    state.update([{"sessionId": sid, "state": "busy"}], subagent_count=lambda s: 0)
                    state.update([{"sessionId": sid, "state": "done"}], subagent_count=lambda s: 0)
            self.assertEqual(out.getvalue().count("done-today"), 1)
            self.assertNotIn("secret", out.getvalue())


class DoneTodayTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.state = L.LocalState(os.path.join(self.tmp.name, "parked.json"))
        self.t = 1_700_000_000.0
        self.clock = lambda: self.t

    def poll(self, *entries):
        raw = [dict({"sessionId": sid, "name": sid.upper(), "cwd": "/Users/x/Sites/" + sid, "state": st}) for sid, st in entries]
        self.state.update(raw, subagent_count=lambda sid: 0, now=self.clock)

    def names(self):
        return [i["name"] for i in self.state.done_today(self.clock)]

    def test_records_only_a_transition_into_done(self):
        self.poll(("a", "busy"), ("b", "done"))      # first snapshot: b was already done, so nothing
        self.assertEqual(self.names(), [])
        self.poll(("a", "waiting"), ("b", "done"))   # not done
        self.assertEqual(self.names(), [])
        self.poll(("a", "done"), ("b", "done"))      # a transitions; b stays done
        self.assertEqual(self.names(), ["A"])
        self.poll(("a", "done"), ("b", "done"))      # staying done adds nothing
        self.assertEqual(self.names(), ["A"])
        self.poll(("a", "done"))                     # b vanishing is not a transition
        self.assertEqual(self.names(), ["A"])
        self.poll(("c", "busy"))
        self.poll(("c", "stopped"))                  # stopped counts too, newest first
        self.assertEqual(self.names(), ["C", "A"])

    def test_a_session_that_first_appears_done_or_goes_done_again_is_handled(self):
        self.poll(("a", "busy"))
        self.poll(("a", "busy"), ("n", "done"))      # appeared already done: not an explicit transition
        self.assertEqual(self.names(), [])
        self.poll(("a", "done"))
        self.poll(("a", "busy"))
        self.poll(("a", "done"))                     # done twice: one entry, no duplicate
        self.assertEqual(self.names(), ["A"])

    def test_item_shape_keeps_only_the_project_folder_name(self):
        self.poll(("a", "busy"))
        self.poll(("a", "done"))
        (item,) = self.state.done_today(self.clock)
        self.assertEqual(item, {"id": "a", "name": "A", "project": "a", "startedAt": None,
                                "doneAt": int(self.t * 1000)})
        with open(os.path.join(self.tmp.name, "done-today.json")) as f:
            self.assertNotIn("/Users", f.read())

    def test_capped_at_50(self):
        for i in range(60):
            self.poll((f"s{i}", "busy"))
            self.poll((f"s{i}", "done"))
        items = self.state.done_today(self.clock)
        self.assertEqual(len(items), L.DONE_CAP)
        self.assertEqual(items[0]["id"], "s59")

    def test_cleared_at_local_midnight(self):
        import time
        self.poll(("a", "busy"))
        self.poll(("a", "done"))
        self.assertEqual(self.names(), ["A"])
        lt = time.localtime(self.t)
        next_midnight = time.mktime((lt.tm_year, lt.tm_mon, lt.tm_mday + 1, 0, 0, 0, 0, 0, -1))
        self.t = next_midnight - 1
        self.assertEqual(self.names(), ["A"])  # one second before midnight
        self.t = next_midnight + 1
        self.assertEqual(self.names(), [])
        self.poll(("b", "busy"))
        self.poll(("b", "done"))
        self.assertEqual(self.names(), ["B"])

    def test_corrupt_file_is_ignored(self):
        with open(os.path.join(self.tmp.name, "done-today.json"), "w") as f:
            f.write("{nope")
        self.assertEqual(self.names(), [])
        self.poll(("a", "busy"))
        self.poll(("a", "done"))
        self.assertEqual(self.names(), ["A"])


class ConfiguredHubTest(Base):
    def test_origin_from_config_is_allowed_and_old_hosts_are_refused(self):
        other = "https://hub.example.test"
        srv = L.make_server(port=0, state=self.state, hub_origin=other)
        self.assertEqual(srv.allowed_origins, {other, "http://localhost:7777", "http://127.0.0.1:7777"})
        threading.Thread(target=srv.serve_forever, kwargs={"poll_interval": 0.05}, daemon=True).start()
        self.addCleanup(srv.server_close)
        self.addCleanup(srv.shutdown)
        port = srv.server_address[1]

        def health(origin):
            c = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
            c.request("GET", "/health", headers={"Host": f"127.0.0.1:{port}", "Origin": origin})
            r = c.getresponse()
            r.read()
            c.close()
            return r.status, r.getheader("Access-Control-Allow-Origin")
        self.assertEqual(health(other), (200, other))
        self.assertEqual(health(HUB)[0], 403)  # the default hub is no longer allowed
        self.assertEqual(health("https://office.staging.rivoagency.com")[0], 403)
        self.assertEqual(L.handle_action("open", SID, "terminal", HUB, state=self.state, hub_origin=other)[0], 403)


class InjectTest(unittest.TestCase):
    def test_inject_positions(self):
        snip = "<script>X</script>"
        self.assertEqual(L.inject(b"<!doctype html><html><head><title>t</title></HEAD><body>", snip),
                         b"<!doctype html><html><head><title>t</title><script>X</script></HEAD><body>")
        self.assertEqual(L.inject(b"<!DOCTYPE html><head lang=en><header>h</header>", snip),
                         b"<!DOCTYPE html><head lang=en><script>X</script><header>h</header>")
        self.assertEqual(L.inject(b"<!doctype html><header>h</header><p>", snip),
                         b"<!doctype html><script>X</script><header>h</header><p>")
        self.assertEqual(L.inject(b"<p>bare</p>", snip), b"<script>X</script><p>bare</p>")


NODE_HARNESS = r"""
const S = JSON.parse(require("fs").readFileSync(0, "utf8"));
function tab() { const m = new Map(); return { getItem: k => m.has(k) ? m.get(k) : null,
  setItem: (k, v) => m.set(k, String(v)), removeItem: k => m.delete(k) }; }
function doc() { const els = []; return { els, body: { prepend: e => els.unshift(e) },
  createElement: () => ({ style: {}, setAttribute() {}, textContent: "", id: "" }),
  getElementById: id => els.find(e => e.id === id) || null, addEventListener: (ev, f) => f() }; }
function load(src, storage, status, message) {
  const sent = [], d = doc();
  const win = { sessionStorage: storage, fetch: (input, init) => {
    sent.push([String(input), new Headers((init || {}).headers).get("X-Rivo-Action")]);
    return Promise.resolve(new Response(JSON.stringify({ ok: false, message }), { status })); } };
  new Function("window", "document", "location", src)(win, d, new URL("http://localhost:7777/2d"));
  return { win, sent, banner: () => (d.els[0] || {}).textContent || null };
}
(async () => {
  const out = {};
  const t = tab();
  let p = load(S.none, t, 200, "");                       // (1) typed URL: stores and uses the token
  await p.win.fetch("/api/session/open", { method: "POST" });
  await p.win.fetch("/api/sessions");
  await p.win.fetch("https://evil.test/x", { method: "POST" });
  out.one = { sent: p.sent, stored: t.getItem("rivo-action"), banner: p.banner() };
  p = load(S.same, t, 200, "");                           // (2) same tab, /2d -> /: stored token
  await p.win.fetch("/api/session/close", { method: "POST" });
  out.two = { sent: p.sent, banner: p.banner() };
  const fresh = tab();
  p = load(S.same, fresh, 200, "");                       // (3) hub-opened window: nothing stored
  await p.win.fetch("/api/session/close", { method: "POST" });
  out.three = { sent: p.sent, banner: p.banner(), stored: fresh.getItem("rivo-action") };
  const stale = tab(); stale.setItem("rivo-action", "TOK");
  p = load(S.same, stale, 403, S.need);                   // (4) stale token after a restart
  await p.win.fetch("/api/session/close", { method: "POST" });
  await p.win.fetch("/api/session/close", { method: "POST" });
  out.four = { sent: p.sent, stored: stale.getItem("rivo-action"), banner: p.banner() };
  p = load(S.cross, t, 200, "");                          // armed tab, hub-started navigation
  await p.win.fetch("/api/session/close", { method: "POST" });
  out.cross = { sent: p.sent, banner: p.banner(), stored: t.getItem("rivo-action") };
  p = load(S.same, t, 200, "");                           // ...then the page's own link: still off
  await p.win.fetch("/api/session/close", { method: "POST" });
  out.crossThenSame = { sent: p.sent, banner: p.banner() };
  const cloned = tab(); cloned.setItem("rivo-action", "TOK");  // popup with cloned storage
  p = load(S.cross, cloned, 200, "");
  out.clonedCross = { stored: cloned.getItem("rivo-action"), banner: p.banner() };
  p = load(S.same, cloned, 200, "");
  await p.win.fetch("/api/session/close", { method: "POST" });
  out.clonedThenSame = { sent: p.sent, banner: p.banner() };
  process.stdout.write(JSON.stringify(out));
})();
"""


@unittest.skipUnless(shutil.which("node"), "node not installed")
class ActionScriptUnderNodeTest(unittest.TestCase):
    def test_per_tab_arming(self):
        strip = lambda js: js[len("<script>"):-len("</script>")]
        self.assertEqual(L.page_script("weird-value", "TOK"), L.page_script("cross-site", "TOK"))
        scripts = {"none": strip(L.page_script("none", "TOK")), "same": strip(L.page_script("same-origin", "TOK")),
                   "cross": strip(L.page_script("cross-site", "TOK")), "need": L.NEED_TOKEN}
        self.assertEqual(L.page_script(None, "TOK"), L.page_script("none", "TOK"))
        res = subprocess.run(["node", "-e", NODE_HARNESS], input=json.dumps(scripts),
                             capture_output=True, text=True, timeout=30)
        self.assertEqual(res.returncode, 0, res.stderr)
        out = json.loads(res.stdout)
        self.assertEqual(out["one"], {"sent": [["/api/session/open", "TOK"], ["/api/sessions", None],
                                               ["https://evil.test/x", None]], "stored": "TOK", "banner": None})
        self.assertEqual(out["two"], {"sent": [["/api/session/close", "TOK"]], "banner": None})
        self.assertEqual(out["three"], {"sent": [["/api/session/close", None]],
                                        "banner": L.VIEW_ONLY_BANNER, "stored": None})
        self.assertEqual(out["cross"], {"sent": [["/api/session/close", None]], "banner": L.VIEW_ONLY_BANNER,
                                        "stored": None})
        self.assertEqual(out["crossThenSame"], {"sent": [["/api/session/close", None]], "banner": L.VIEW_ONLY_BANNER})
        self.assertEqual(out["clonedCross"], {"stored": None, "banner": L.VIEW_ONLY_BANNER})
        self.assertEqual(out["clonedThenSame"], {"sent": [["/api/session/close", None]],
                                                 "banner": L.VIEW_ONLY_BANNER})
        self.assertEqual(out["four"], {"sent": [["/api/session/close", "TOK"], ["/api/session/close", None]],
                                       "stored": None, "banner": L.CONTROLS_OFF_BANNER})


if __name__ == "__main__":
    unittest.main()
