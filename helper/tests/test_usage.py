import os
import sys
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
import contextlib
import datetime as dt
import io
import json
import tempfile
import time
import unittest
import unittest.mock

import rivo_usage as U

SECRET = "TOP-SECRET-PROMPT-TEXT"


def local_ts(y, mo, d, h=12, mi=0):
    """Epoch seconds for a local wall-clock time."""
    return time.mktime((y, mo, d, h, mi, 0, 0, 0, -1))


def iso_utc(epoch):
    return dt.datetime.fromtimestamp(epoch, dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%S.%f")[:-3] + "Z"


def entry(epoch, mid="m1", rid="r1", inp=10, out=20, cr=30, cc=40, typ="assistant", **extra):
    e = {"type": typ, "timestamp": iso_utc(epoch), "requestId": rid, "sessionId": "s", "cwd": "/Users/x/secret-project",
         "message": {"id": mid, "role": "assistant", "content": [{"type": "text", "text": SECRET}],
                     "usage": {"input_tokens": inp, "output_tokens": out, "cache_read_input_tokens": cr,
                               "cache_creation_input_tokens": cc, "service_tier": SECRET}}}
    e.update(extra)
    return e


NOON = local_ts(2026, 11, 18, 12)


class TokensTodayTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = self.tmp.name
        os.makedirs(os.path.join(self.root, "-Users-x-proj", "sess", "subagents"))

    def path(self, name="a.jsonl"):
        return os.path.join(self.root, "-Users-x-proj", name)

    def write(self, lines, name="a.jsonl", mode="a", mtime=NOON):
        p = self.path(name)
        with open(p, mode) as f:
            for line in lines:
                f.write((line if isinstance(line, str) else json.dumps(line)) + "\n")
        os.utime(p, (mtime, mtime))
        return p

    def test_sums_the_four_fields_for_todays_assistant_entries(self):
        self.write([entry(NOON - 60), entry(NOON - 30, mid="m2", rid="r2", inp=1, out=2, cr=3, cc=4)])
        self.assertEqual(U.tokens_today(self.root, NOON),
                         {"input": 11, "output": 22, "cacheRead": 33, "cacheCreation": 44, "date": "2026-11-18"})

    def test_dedupes_streamed_lines_by_message_and_request_id(self):
        self.write([entry(NOON - 60, out=5), entry(NOON - 59, out=20), entry(NOON - 58, out=20)])
        self.assertEqual(U.tokens_today(self.root, NOON)["output"], 20)

    def test_includes_subagent_transcripts(self):
        self.write([entry(NOON - 60)])
        self.write([entry(NOON - 60, mid="sub", rid="sub")], name=os.path.join("sess", "subagents", "agent-1.jsonl"))
        self.assertEqual(U.tokens_today(self.root, NOON)["input"], 20)

    def test_midnight_boundary_uses_the_local_date(self):
        midnight = local_ts(2026, 11, 18, 0, 0)
        self.write([entry(midnight - 1, mid="y"), entry(midnight + 1, mid="t", inp=7)])
        got = U.tokens_today(self.root, NOON)
        self.assertEqual(got["input"], 7)
        self.assertEqual(got["date"], "2026-11-18")

    def test_skips_files_not_modified_today(self):
        self.write([entry(NOON - 60)], mtime=NOON - 2 * 86400)
        self.assertEqual(U.tokens_today(self.root, NOON)["input"], 0)

    def test_malformed_and_non_assistant_lines_are_skipped(self):
        self.write(["{not json", "[]", json.dumps({"type": "assistant"}), json.dumps(entry(NOON, typ="user", mid="u")),
                    json.dumps(entry(NOON, mid="bad", inp="9", out=-5, cr=True, cc=None)),
                    json.dumps(dict(entry(NOON, mid="ts"), timestamp="yesterday")),
                    json.dumps(entry(NOON - 5, mid="ok", inp=3))])
        got = U.tokens_today(self.root, NOON)
        self.assertEqual((got["input"], got["output"], got["cacheRead"], got["cacheCreation"]), (3, 20, 30, 40))

    def test_secret_text_never_appears_in_output_or_counter_state(self):
        self.write([entry(NOON - 60)])
        c = U.TokenCounter(self.root)
        got = c.tick(NOON)
        self.assertNotIn(SECRET, json.dumps(got))
        self.assertNotIn("secret-project", json.dumps(got))
        self.assertNotIn(SECRET, repr(vars(c)))
        self.assertNotIn("secret-project", repr(vars(c)))

    def test_incremental_reads_only_appended_bytes(self):
        p = self.write([entry(NOON - 60)])
        c = U.TokenCounter(self.root)
        self.assertEqual(c.tick(NOON)["input"], 10)
        first = c.bytes_read
        self.write([entry(NOON - 10, mid="m2", rid="r2", inp=5)])
        self.assertEqual(c.tick(NOON + 1)["input"], 15)
        self.assertEqual(c.bytes_read - first, os.path.getsize(p) - first)

    def test_a_half_written_line_waits_for_its_newline(self):
        p = self.write([entry(NOON - 60)])
        line = json.dumps(entry(NOON - 10, mid="m2", rid="r2", inp=5))
        with open(p, "a") as f:
            f.write(line[:30])
        c = U.TokenCounter(self.root)
        self.assertEqual(c.tick(NOON)["input"], 10)
        with open(p, "a") as f:
            f.write(line[30:] + "\n")
        self.assertEqual(c.tick(NOON + 1)["input"], 15)

    def test_a_replaced_file_is_reread_without_double_counting(self):
        p = self.write([entry(NOON - 60)])
        c = U.TokenCounter(self.root)
        c.tick(NOON)
        os.unlink(p)
        self.write([entry(NOON - 60), entry(NOON - 5, mid="m3", rid="r3", inp=1)])
        self.assertEqual(c.tick(NOON + 1)["input"], 11)

    def test_resets_at_local_midnight(self):
        self.write([entry(NOON - 60)])
        c = U.TokenCounter(self.root)
        self.assertEqual(c.tick(NOON)["input"], 10)
        tomorrow = NOON + 86400
        self.write([entry(tomorrow - 60, mid="n", rid="n", inp=2)], mtime=tomorrow)
        got = c.tick(tomorrow)
        self.assertEqual((got["input"], got["date"]), (2, "2026-11-19"))

    def test_oversize_lines_are_skipped_unparsed(self):
        big = entry(NOON - 60, mid="big", rid="big", inp=1000)
        big["message"]["content"][0]["text"] = "x" * 5000
        self.write([big, entry(NOON - 30, mid="ok", rid="ok", inp=7)])
        c = U.TokenCounter(self.root, max_line=1000)
        calls = []
        real = U.json.loads
        with unittest.mock.patch.object(U.json, "loads", side_effect=lambda b: calls.append(len(b)) or real(b)):
            got = c.tick(NOON)
        self.assertEqual(got["input"], 7)
        self.assertTrue(all(n <= 1000 for n in calls))
        self.assertEqual(c.bytes_read, os.path.getsize(self.path()))

    def test_line_length_limit_is_exact(self):
        def line_of(n, mid, inp):   # a valid entry padded to exactly n bytes, newline included
            e = entry(NOON - 30, mid=mid, rid=mid, inp=inp)
            base = len(json.dumps(e)) + 1
            e["message"]["content"][0]["text"] += "x" * (n - base)
            text = json.dumps(e)
            self.assertEqual(len(text) + 1, n)
            return text
        self.write([line_of(1000, "fits", 1), line_of(1001, "over", 100), line_of(1000, "fits2", 10)])
        c = U.TokenCounter(self.root, max_line=1000)
        self.assertEqual(c.tick(NOON)["input"], 11)
        self.assertEqual(c.bytes_read, 3001)

    def test_an_oversize_line_still_being_written_waits(self):
        p = self.write([entry(NOON - 60, inp=3)])
        with open(p, "a") as f:
            f.write("{" + "x" * 3000)
        c = U.TokenCounter(self.root, max_line=1000)
        self.assertEqual(c.tick(NOON)["input"], 3)
        with open(p, "a") as f:
            f.write("}\n" + json.dumps(entry(NOON - 5, mid="n", rid="n", inp=4)) + "\n")
        self.assertEqual(c.tick(NOON + 1)["input"], 7)

    def test_work_per_tick_is_capped(self):
        lines = [entry(NOON - 60, mid=f"m{i}", rid=f"r{i}", inp=1) for i in range(50)]
        self.write(lines)
        c = U.TokenCounter(self.root, max_bytes=2000)
        got = c.tick(NOON)
        self.assertLess(got["input"], 50)
        for i in range(100):
            got = c.tick(NOON + i)
        self.assertEqual(got["input"], 50)


class PlanTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = self.tmp.name

    def put(self, obj):
        with open(os.path.join(self.root, "plan-usage.json"), "w") as f:
            json.dump(obj, f)

    def test_fresh_plan_is_returned_with_only_known_keys(self):
        self.put({"fiveHourPct": 34.5, "fiveHourResetsAt": 1800000000, "sevenDayPct": 61, "sevenDayResetsAt": 1800500000,
                  "observedAt": 1799990000, "extra": SECRET})
        self.assertEqual(U.read_plan(self.root, 1799990000 + 3600),
                         {"fiveHourPct": 34.5, "fiveHourResetsAt": 1800000000, "sevenDayPct": 61.0,
                          "sevenDayResetsAt": 1800500000, "observedAt": 1799990000})

    def test_stale_missing_or_bad_plan_is_none(self):
        self.assertIsNone(U.read_plan(self.root, 1800000000))
        self.put({"fiveHourPct": 34, "observedAt": 1800000000 - 13 * 3600})
        self.assertIsNone(U.read_plan(self.root, 1800000000))
        self.put({"fiveHourPct": None, "sevenDayPct": None, "observedAt": 1800000000})
        self.assertIsNone(U.read_plan(self.root, 1800000000))
        self.put({"fiveHourPct": "34", "observedAt": 1800000000})
        self.assertIsNone(U.read_plan(self.root, 1800000000))
        self.put(["nope"])
        self.assertIsNone(U.read_plan(self.root, 1800000000))

    def test_one_window_is_enough(self):
        self.put({"sevenDayPct": 12, "observedAt": 1800000000})
        self.assertEqual(U.read_plan(self.root, 1800000000)["sevenDayPct"], 12.0)


class UsageWatcherTest(unittest.TestCase):
    def test_refreshes_at_most_every_60s(self):
        calls = []

        class FakeCounter:
            def tick(self, now):
                calls.append(now)
                return {"input": len(calls), "output": 0, "cacheRead": 0, "cacheCreation": 0, "date": "2026-11-18"}

        with tempfile.TemporaryDirectory() as root:
            w = U.UsageWatcher(root, projects_root=root, counter=FakeCounter(), key=lambda: None)
            self.assertEqual(w.current(1000.0)["tokensToday"]["input"], 1)
            self.assertEqual(w.current(1059.0)["tokensToday"]["input"], 1)
            self.assertEqual(w.current(1060.0)["tokensToday"]["input"], 2)
            self.assertIsNone(w.current(1061.0)["plan"])
        self.assertEqual(len(calls), 2)


class MachineKeyTest(unittest.TestCase):
    def test_machine_key_hashes_platform_uuid(self):
        out = '+-o J316sAP  <class IOPlatformExpertDevice>\n    {\n      "IOPlatformUUID" = "ABC"\n    }\n'
        seen = []

        def run(cmd, **kw):
            seen.append((cmd, kw))
            return unittest.mock.Mock(returncode=0, stdout=out)

        import hashlib
        self.assertEqual(U.machine_key(run), hashlib.sha256(b"rivo-virtual-office/machine/v1:ABC").hexdigest())
        self.assertEqual(seen[0][0], ["ioreg", "-rd1", "-c", "IOPlatformExpertDevice"])
        self.assertLessEqual(seen[0][1]["timeout"], 5)

        def boom(cmd, **kw):
            raise FileNotFoundError("ioreg")
        self.assertIsNone(U.machine_key(boom))
        self.assertIsNone(U.machine_key(lambda cmd, **kw: unittest.mock.Mock(returncode=1, stdout="")))
        self.assertIsNone(U.machine_key(lambda cmd, **kw: unittest.mock.Mock(returncode=0, stdout="nothing")))


class HistoryTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = self.tmp.name
        os.makedirs(os.path.join(self.root, "-Users-x-proj", "sess", "subagents"))

    def write(self, lines, name="a.jsonl", mtime=NOON):
        p = os.path.join(self.root, "-Users-x-proj", name)
        with open(p, "a") as f:
            for line in lines:
                f.write(json.dumps(line) + "\n")
        os.utime(p, (mtime, mtime))
        return p

    def run_scan(self, scanner, limit=10000):
        for _ in range(limit):
            got = scanner.tick()
            if got is not None:
                return got
        self.fail("scan never finished")

    def test_history_buckets_by_local_day_and_dedupes(self):
        self.write([entry(NOON - 2 * 86400, mid="a", rid="a", inp=1),
                    entry(NOON - 86400, mid="b", rid="b", inp=2, out=5),
                    entry(NOON - 86400 + 1, mid="b", rid="b", inp=2, out=50),   # streamed duplicate
                    entry(NOON - 60, mid="c", rid="c", inp=100)])               # today: left out
        self.write([entry(NOON - 86400, mid="s", rid="s", inp=3)], name=os.path.join("sess", "subagents", "agent-1.jsonl"))
        s = U.HistoryScanner(self.root)
        s.start(dt.date(2026, 11, 18))
        self.assertEqual(self.run_scan(s), [
            {"date": "2026-11-16", "input": 1, "output": 20, "cacheRead": 30, "cacheCreation": 40},
            {"date": "2026-11-17", "input": 5, "output": 70, "cacheRead": 60, "cacheCreation": 80},
        ])
        self.assertIsNone(s.tick())   # nothing more until the next start

    def test_history_only_covers_the_window_and_recent_files(self):
        self.write([entry(NOON - 36 * 86400, mid="old", rid="old"), entry(NOON - 35 * 86400, mid="in", rid="in", inp=4)])
        self.write([entry(NOON - 3 * 86400, mid="stale", rid="stale")], name="b.jsonl", mtime=NOON - 40 * 86400)
        s = U.HistoryScanner(self.root)
        s.start(dt.date(2026, 11, 18))
        self.assertEqual([(e["date"], e["input"]) for e in self.run_scan(s)], [("2026-10-14", 4)])

    def test_history_scan_respects_budget(self):
        for f in range(5):
            self.write([entry(NOON - (1 + i % 3) * 86400, mid=f"m{f}-{i}", rid=f"r{f}-{i}", inp=1)
                        for i in range(30)], name=f"f{f}.jsonl")
        total = sum(os.path.getsize(os.path.join(self.root, "-Users-x-proj", f"f{f}.jsonl")) for f in range(5))
        self.assertGreater(total, 50 * 1024)
        line = max(len(json.dumps(entry(NOON, mid="m0-00", rid="r0-00"))) + 1, 1)
        full = U.HistoryScanner(self.root, max_bytes=float("inf"))
        full.start(dt.date(2026, 11, 18))
        want = full.tick()
        s = U.HistoryScanner(self.root, max_bytes=1000)
        s.start(dt.date(2026, 11, 18))
        ticks, got = 0, None
        while got is None:
            before = s.bytes_read
            got = s.tick()
            self.assertLessEqual(s.bytes_read - before, 1000 + line)
            ticks += 1
            self.assertLess(ticks, 1000)
        self.assertGreater(ticks, 10)
        self.assertEqual(got, want)
        self.assertEqual(sum(e["input"] for e in got), 150)

    def test_history_privacy_whitelist(self):
        self.write([entry(NOON - 86400)])
        s = U.HistoryScanner(self.root)
        s.start(dt.date(2026, 11, 18))
        got = self.run_scan(s)
        self.assertEqual(len(got), 1)
        self.assertNotIn(SECRET, json.dumps(got))
        self.assertNotIn("secret-project", json.dumps(got))
        self.assertNotIn(SECRET, repr(vars(s)))

    def watcher(self, key="ab" * 32):
        plan_root = os.path.join(self.root, "install")
        os.makedirs(plan_root, exist_ok=True)
        return U.UsageWatcher(plan_root, projects_root=self.root, key=lambda: key)

    def test_watcher_sends_history_until_acknowledged(self):
        self.write([entry(NOON - 86400, inp=6)])
        w = self.watcher()
        u = w.current(NOON)
        self.assertEqual(u["machineKey"], "ab" * 32)
        self.assertEqual(u["history"], [{"date": "2026-11-17", "input": 6, "output": 20, "cacheRead": 30, "cacheCreation": 40}])
        again = w.current(NOON + 3)   # the send failed: no acknowledge, so it is still there
        self.assertEqual(again["history"], u["history"])
        w.acknowledge({"tokensToday": None, "history": [{"date": "2026-11-17", "input": 1}]})   # not the same list
        self.assertIn("history", w.current(NOON + 6))
        w.acknowledge(again)
        self.assertNotIn("history", w.current(NOON + 9))
        self.assertNotIn("history", w.current(NOON + 120))
        w.acknowledge(None)

    def test_watcher_omits_a_missing_machine_key(self):
        self.assertNotIn("machineKey", self.watcher(key=None).current(NOON))

    def test_watcher_rescans_yesterday_after_midnight(self):
        self.write([entry(NOON - 86400, mid="old", rid="old", inp=6), entry(NOON - 60, mid="t", rid="t", inp=7)])
        w = self.watcher()
        w.acknowledge(w.current(NOON))
        tomorrow = NOON + 86400
        self.write([entry(tomorrow - 60, mid="n", rid="n", inp=2)], mtime=tomorrow)
        u = w.current(tomorrow)
        self.assertEqual(u["history"], [{"date": "2026-11-18", "input": 7, "output": 20, "cacheRead": 30, "cacheCreation": 40}])
        self.assertEqual(u["tokensToday"]["input"], 2)

    def test_a_deeply_nested_line_never_blanks_usage(self):
        deep = '{"usage": ' + "[" * 5000 + "]" * 5000 + "}"
        p = os.path.join(self.root, "-Users-x-proj", "a.jsonl")
        with open(p, "w") as f:
            f.write(json.dumps(entry(NOON - 86400, inp=6)) + "\n" + deep + "\n" + json.dumps(entry(NOON - 60, mid="t", rid="t", inp=7)) + "\n")
        os.utime(p, (NOON, NOON))
        self.assertIsNone(U._parse_usage(deep.encode() + b"\n"))
        w = self.watcher()
        u = w.current(NOON)
        self.assertEqual(u["tokensToday"]["input"], 7)
        self.assertIn("plan", u)
        self.assertEqual(u["history"], [{"date": "2026-11-17", "input": 6, "output": 20, "cacheRead": 30, "cacheCreation": 40}])

    def test_a_failing_history_scan_keeps_tokens_today_and_plan(self):
        self.write([entry(NOON - 60, mid="t", rid="t", inp=7)])
        w = self.watcher()

        def boom():
            raise RuntimeError("scan broke")
        w.history.tick = boom
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            first = w.current(NOON)
            second = w.current(NOON + 3)
        self.assertEqual(first["tokensToday"]["input"], 7)
        self.assertIn("plan", first)
        self.assertNotIn("history", first)
        self.assertEqual(second["tokensToday"]["input"], 7)
        self.assertEqual(out.getvalue().count("history"), 1)   # logged once

    def test_watcher_rescans_every_missed_day_after_a_long_sleep(self):
        self.write([entry(NOON - 60, mid="d0", rid="d0", inp=1)])
        w = self.watcher()
        w.acknowledge(w.current(NOON))
        later = NOON + 3 * 86400
        self.write([entry(NOON + 86400, mid="d1", rid="d1", inp=2), entry(NOON + 2 * 86400, mid="d2", rid="d2", inp=3),
                    entry(later - 60, mid="d3", rid="d3", inp=4)], mtime=later)
        u = w.current(later)
        self.assertEqual([(e["date"], e["input"]) for e in u["history"]],
                         [("2026-11-18", 1), ("2026-11-19", 2), ("2026-11-20", 3)])
        self.assertEqual(u["tokensToday"]["input"], 4)


class MachineKeyPersistTest(unittest.TestCase):
    KEY = "cd" * 32

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = os.path.join(self.tmp.name, "install")
        self.projects = os.path.join(self.tmp.name, "projects")
        os.makedirs(self.root)
        os.makedirs(os.path.join(self.projects, "-Users-x-proj"))
        p = os.path.join(self.projects, "-Users-x-proj", "a.jsonl")
        with open(p, "w") as f:
            f.write(json.dumps(entry(NOON - 86400, inp=6)) + "\n")
        os.utime(p, (NOON, NOON))
        self.calls = 0
        self.answers = []

    def key_fn(self):
        self.calls += 1
        return self.answers.pop(0) if self.answers else None

    def watcher(self):
        return U.UsageWatcher(self.root, projects_root=self.projects, key=self.key_fn)

    def key_file(self):
        return os.path.join(self.root, "machine-key")

    def test_a_found_key_is_saved_0600_and_read_back_first(self):
        self.answers = [self.KEY]
        self.assertEqual(self.watcher().current(NOON)["machineKey"], self.KEY)
        with open(self.key_file()) as f:
            self.assertEqual(f.read().strip(), self.KEY)
        self.assertEqual(os.stat(self.key_file()).st_mode & 0o777, 0o600)
        self.calls = 0
        self.assertEqual(self.watcher().current(NOON)["machineKey"], self.KEY)
        self.assertEqual(self.calls, 0)   # the saved key is used; ioreg is not asked again

    def test_a_bad_saved_key_is_ignored(self):
        for bad in ("nothex", "CD" * 32, "cd" * 31, "cd" * 33):
            with open(self.key_file(), "w") as f:
                f.write(bad)
            self.answers = [self.KEY]
            self.assertEqual(self.watcher().current(NOON)["machineKey"], self.KEY)
            os.remove(self.key_file())

    def test_the_key_is_not_written_through_a_symlink(self):
        target = os.path.join(self.tmp.name, "elsewhere")
        os.symlink(target, self.key_file())
        self.answers = [self.KEY]
        self.assertEqual(self.watcher().current(NOON)["machineKey"], self.KEY)
        self.assertFalse(os.path.exists(target))

    def test_a_failed_lookup_is_retried_every_5_minutes(self):
        self.answers = [None, self.KEY]
        w = self.watcher()
        self.assertNotIn("machineKey", w.current(NOON))
        self.assertNotIn("machineKey", w.current(NOON + 299))
        self.assertEqual(self.calls, 1)
        self.assertEqual(w.current(NOON + 300)["machineKey"], self.KEY)
        self.assertEqual(self.calls, 2)
        w.current(NOON + 900)
        self.assertEqual(self.calls, 2)   # only a successful key is cached

    def test_history_waits_for_a_key_or_three_failed_lookups(self):
        w = self.watcher()
        self.assertNotIn("history", w.current(NOON))
        self.assertNotIn("history", w.current(NOON + 300))
        u = w.current(NOON + 600)   # third failed lookup: send it name-keyed
        self.assertEqual(self.calls, 3)
        self.assertNotIn("machineKey", u)
        self.assertEqual([e["date"] for e in u["history"]], ["2026-11-17"])

    def test_history_goes_with_the_key_once_it_is_found(self):
        self.answers = [None, self.KEY]
        w = self.watcher()
        self.assertNotIn("history", w.current(NOON))
        u = w.current(NOON + 300)
        self.assertEqual(u["machineKey"], self.KEY)
        self.assertEqual([e["date"] for e in u["history"]], ["2026-11-17"])


if __name__ == "__main__":
    unittest.main()
