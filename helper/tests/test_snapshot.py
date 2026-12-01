import os
import sys
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
import os
import subprocess
import tempfile
import unittest

import rivo_helper as h


class SnapshotTest(unittest.TestCase):
    def test_normalise_drops_private_fields(self):
        out = h.normalise([{"sessionId": "u", "id": "a", "name": "N", "kind": "interactive", "status": "idle",
                            "cwd": "/Users/x/Sites/letterpress-bedrock/", "pid": 9, "startedAt": 1}],
                          subagent_count=lambda sid: 0)
        self.assertEqual(out, [{"sessionId": "u", "id": "a", "name": "N", "kind": "interactive", "state": "idle",
                                "project": "letterpress-bedrock", "startedAt": 1, "subagents": 0}])

    def test_working_is_busy_and_odd_state_unknown(self):
        out = h.normalise([{"sessionId": "u", "state": "working"}, {"sessionId": "v", "state": "zzz"}],
                          subagent_count=lambda sid: 0)
        self.assertEqual([s["state"] for s in out], ["busy", "unknown"])

    def test_count_subagents_recent_only(self):
        with tempfile.TemporaryDirectory() as root:
            d = os.path.join(root, "proj", "sess1", "subagents")
            os.makedirs(d)
            for n, age in (("agent-a.jsonl", 0), ("agent-b.jsonl", 10), ("agent-c.jsonl", 120)):
                p = os.path.join(d, n)
                open(p, "w").close()
                os.utime(p, (os.path.getmtime(p) - age,) * 2)
            self.assertEqual(h.count_subagents("sess1", root), 2)
            self.assertEqual(h.count_subagents("missing", root), 0)
            self.assertEqual(h.count_subagents("*", root), 0)

    def test_count_subagents_capped(self):
        with tempfile.TemporaryDirectory() as root:
            d = os.path.join(root, "p", "s", "subagents")
            os.makedirs(d)
            for i in range(55):
                open(os.path.join(d, f"agent-{i}.jsonl"), "w").close()
            self.assertEqual(h.count_subagents("s", root), 50)

    def test_read_sessions_failure_returns_none(self):
        def res(code, out):
            return lambda *a, **k: subprocess.CompletedProcess(a, code, out, "")
        def boom(exc):
            def f(*a, **k):
                raise exc
            return f
        self.assertIsNone(h.read_sessions(res(1, "[]")))
        self.assertIsNone(h.read_sessions(res(0, "nope")))
        self.assertIsNone(h.read_sessions(res(0, "{}")))
        self.assertIsNone(h.read_sessions(boom(FileNotFoundError())))
        self.assertIsNone(h.read_sessions(boom(subprocess.TimeoutExpired("claude", 10))))
        self.assertEqual(h.read_sessions(res(0, '[{"a":1}]')), [{"a": 1}])


    def test_normalise_skips_malformed_entries(self):
        good = {"sessionId": "ok", "state": "busy", "cwd": "/a/b"}
        raw = [None, "x", 3, [1], {"sessionId": 5}, {"sessionId": ["u"]}, {"sessionId": {"a": 1}},
               {"sessionId": "s1", "state": ["busy"]}, {"sessionId": "s2", "state": {"a": 1}},
               {"sessionId": "s3", "status": 7}, {"sessionId": "s4", "cwd": ["/x"]}, good]
        out = h.normalise(raw, subagent_count=lambda sid: 0)
        self.assertEqual([(s["sessionId"], s["project"]) for s in out], [("s4", ""), ("ok", "b")])
        self.assertEqual(h.normalise([{"sessionId": "u"}], subagent_count=lambda sid: 0)[0]["state"], "unknown")


    def test_normalise_clamps_odd_fields(self):
        def one(**over):
            return h.normalise([{"sessionId": "u", "state": "busy", **over}], subagent_count=lambda sid: 0)[0]
        self.assertEqual(one(kind="cloud")["kind"], "interactive")
        self.assertEqual(one()["kind"], "interactive")
        self.assertEqual(one(kind="background")["kind"], "background")
        self.assertEqual(one(name="x" * 300)["name"], "x" * 200)
        self.assertEqual(one(id="y" * 40)["id"], "y" * 32)
        self.assertIsNone(one(name=7)["name"])
        self.assertEqual(one(cwd="/a/" + "p" * 150)["project"], "p" * 120)
        self.assertEqual(one(startedAt=1763460000123.7)["startedAt"], 1763460000123)
        self.assertIsInstance(one(startedAt=1763460000123.7)["startedAt"], int)
        self.assertIsNone(one(startedAt=0)["startedAt"])
        self.assertIsNone(one(startedAt=32503680000000)["startedAt"])  # year 3000
        self.assertIsNone(one(startedAt=True)["startedAt"])
        self.assertIsNone(one(startedAt="yesterday")["startedAt"])
        self.assertIsNone(one()["startedAt"])


if __name__ == "__main__":
    unittest.main()
