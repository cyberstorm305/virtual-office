"""Claude usage for the board: tokens used today (from the local transcripts) and plan usage %
(from plan-usage.json, written by the status-line hook). Stdlib only, Python 3.9+.

Also the past 35 days' daily totals (history, a one-off backfill at start-up and a rescan of
yesterday after local midnight) and a salted hash of this Mac's hardware UUID (machine key), so the
hub can keep one row per Mac per day. The key is saved to <install root>/machine-key once known.

Privacy (binding): each transcript line is parsed as JSON and ONLY `type`, `timestamp`,
`message.id`, `requestId` and `message.usage.*` are read. Nothing else is kept, logged or sent.
This holds for today's count and for the history scan alike: both use the same parser (_parse_usage).
"""
from __future__ import annotations

import calendar
import datetime as dt
import glob
import hashlib
import json
import os
import re
import subprocess
import time

MAX_BYTES_PER_TICK = 20 * 1024 * 1024
MAX_LINE = 1024 * 1024  # longer transcript lines (pasted images, huge tool output) are skipped unparsed
REFRESH_SECONDS = 60
PLAN_MAX_AGE = 12 * 3600
MAX_TOKENS = 10 ** 12
FIELDS = (("input", "input_tokens"), ("output", "output_tokens"),
          ("cacheRead", "cache_read_input_tokens"), ("cacheCreation", "cache_creation_input_tokens"))
HISTORY_DAYS = 35
KEY_RETRY_SECONDS = 300
KEY_FAILURES_BEFORE_NAME = 3   # failed lookups before history may go without a machine key
_HEX64 = re.compile(r"[0-9a-f]{64}")
MACHINE_SALT = "rivo-virtual-office/machine/v1"
PLAN_KEYS = ("fiveHourPct", "fiveHourResetsAt", "sevenDayPct", "sevenDayResetsAt", "observedAt")
_ISO = re.compile(r"(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)(?:\.\d+)?(Z|[+-]\d\d:?\d\d)?$")


def _epoch(ts):
    """ISO-8601 timestamp (as Claude Code writes them, e.g. 2026-11-18T10:00:00.123Z) -> epoch s, or None."""
    if not isinstance(ts, str):
        return None
    m = _ISO.match(ts)
    if not m:
        return None
    try:
        secs = calendar.timegm(tuple(int(m.group(i)) for i in range(1, 7)) + (0, 0, 0))
    except (ValueError, OverflowError):
        return None
    tz = m.group(7)
    if tz and tz != "Z":
        sign = 1 if tz[0] == "+" else -1
        digits = tz[1:].replace(":", "")
        secs -= sign * (int(digits[:2]) * 3600 + int(digits[2:]) * 60)
    return secs


def _count(v):
    return min(v, MAX_TOKENS) if isinstance(v, int) and not isinstance(v, bool) and v >= 0 else None


def _parse_usage(line: bytes):
    """(local date, dedupe key, (input, output, cacheRead, cacheCreation)) for an assistant entry with
    usage, else None. Reads only the whitelisted fields; the parsed object is dropped straight away."""
    if b'"usage"' not in line:  # cheap pre-filter: most lines are not assistant messages with usage
        return None
    try:
        obj = json.loads(line)
    except (ValueError, RecursionError):  # RecursionError: a deeply nested line (json on Python 3.9)
        return None
    if not isinstance(obj, dict) or obj.get("type") != "assistant":
        return None
    when = _epoch(obj.get("timestamp"))
    msg = obj.get("message")
    if when is None or not isinstance(msg, dict):
        return None
    usage = msg.get("usage")
    if not isinstance(usage, dict):
        return None
    counts = tuple(_count(usage.get(src)) for _, src in FIELDS)
    if any(c is None for c in counts):
        return None
    mid, rid = msg.get("id"), obj.get("requestId")
    key = (mid if isinstance(mid, str) else None, rid if isinstance(rid, str) else None)
    try:
        day = dt.date.fromtimestamp(when)
    except (ValueError, OverflowError, OSError):
        return None
    return day, (key if key != (None, None) else None), counts


def _usage_of(line: bytes, day: dt.date):
    """(dedupe key, counts) for one of `day`'s assistant entries, else None."""
    hit = _parse_usage(line)
    if hit is None or hit[0] != day:
        return None
    return hit[1], hit[2]


def _transcripts(root):
    """Every transcript under projects_root (subagents included), sorted."""
    root = glob.escape(root)
    return sorted(glob.glob(os.path.join(root, "*", "*.jsonl")) +
                  glob.glob(os.path.join(root, "*", "*", "subagents", "*.jsonl")))


def _read_lines(path, offset, budget, max_line, on_line):
    """Read complete lines from offset, calling on_line(line) for each. Returns (new offset, bytes
    scanned, reached the end). A line longer than max_line bytes (its newline included) is skipped
    without being parsed; a line still being written (no newline yet) is left for the next call."""
    pos, scanned = offset, 0
    try:
        with open(path, "rb") as f:
            f.seek(offset)
            while scanned < budget:
                line = f.readline(max_line + 1)
                scanned += len(line)
                if len(line) > max_line:  # oversize (newline included): skip it unparsed
                    while not line.endswith(b"\n"):  # to its newline, in max_line chunks
                        line = f.readline(max_line)
                        scanned += len(line)
                        if not line:  # no newline yet: try again from this line's start next time
                            return pos, scanned, True
                    pos = f.tell()
                    continue
                if not line.endswith(b"\n"):  # end of file, or a line still being written
                    return pos, scanned, True
                pos += len(line)
                on_line(line)
    except OSError:
        return pos, scanned, True
    return pos, scanned, False


def machine_key(run=subprocess.run):
    """sha256 of the salted IOPlatformUUID (macOS), or None on any failure. Never sent unhashed."""
    try:
        res = run(["ioreg", "-rd1", "-c", "IOPlatformExpertDevice"], capture_output=True, text=True, timeout=5)
        if res.returncode != 0:
            return None
        m = re.search(r'"IOPlatformUUID"\s*=\s*"([^"\r\n]+)"', res.stdout or "")
    except (OSError, subprocess.SubprocessError, ValueError, TypeError, AttributeError):
        return None
    if not m:
        return None
    return hashlib.sha256((MACHINE_SALT + ":" + m.group(1)).encode()).hexdigest()


class TokenCounter:
    """Tokens used today across every transcript under projects_root (subagents included).

    Only files modified today are read; each file is read from where the last tick stopped
    (per file: inode and byte offset), at most max_bytes per tick. Streamed messages that are
    written on several lines are counted once per (message.id, requestId), keeping the largest
    value seen for each field. Everything resets at local midnight."""

    def __init__(self, projects_root, max_bytes=MAX_BYTES_PER_TICK, max_line=MAX_LINE):
        self.root = os.path.expanduser(projects_root)
        self.max_bytes = max_bytes
        self.max_line = max_line
        self.bytes_read = 0
        self._reset(None)

    def _reset(self, day):
        self.day = day
        self._files = {}   # path -> (inode, offset)
        self._seen = {}    # (message id, request id) -> counts
        self._totals = [0, 0, 0, 0]

    def _paths(self):
        return _transcripts(self.root)

    def _add(self, key, counts):
        old = self._seen.get(key) if key is not None else None
        new = counts if old is None else tuple(max(a, b) for a, b in zip(old, counts))
        if key is not None:
            self._seen[key] = new
        for i in range(4):
            self._totals[i] = min(self._totals[i] + new[i] - (old[i] if old else 0), MAX_TOKENS)

    def tick(self, now=None) -> dict:
        now = time.time() if now is None else now
        day = dt.date.fromtimestamp(now)
        if day != self.day:
            self._reset(day)
        midnight = time.mktime(day.timetuple())
        budget = self.max_bytes
        live = set()
        for path in self._paths():
            try:
                st = os.stat(path)
            except OSError:
                continue
            if st.st_mtime < midnight:
                continue
            live.add(path)
            inode, offset = self._files.get(path, (st.st_ino, 0))
            if inode != st.st_ino or st.st_size < offset:  # replaced or truncated: read it again
                inode, offset = st.st_ino, 0
            if budget > 0 and st.st_size > offset:
                start = offset
                offset, scanned = self._read(path, offset, budget, day)
                budget -= scanned
                self.bytes_read += offset - start
            self._files[path] = (inode, offset)
        for path in [p for p in self._files if p not in live]:
            del self._files[path]
        return self.totals()

    def _read(self, path, offset, budget, day):
        """Read complete lines from offset (see _read_lines). Returns (new offset, bytes scanned)."""
        def on_line(line):
            hit = _usage_of(line, day)
            if hit is not None:
                self._add(*hit)
        pos, scanned, _ = _read_lines(path, offset, budget, self.max_line, on_line)
        return pos, scanned

    def totals(self) -> dict:
        out = {name: self._totals[i] for i, (name, _) in enumerate(FIELDS)}
        out["date"] = (self.day or dt.date.today()).isoformat()
        return out


def tokens_today(projects_root, now=None) -> dict:
    """One-shot count (no per-tick cap) of today's tokens under projects_root."""
    return TokenCounter(projects_root, max_bytes=float("inf")).tick(now)


class HistoryScanner:
    """Daily token totals for past local days, read in budgeted steps (at most max_bytes per tick).

    start(today) scans the `days` days before today; start_yesterday(today) scans only today - 1.
    Only files modified on or after the first scanned day's midnight are read. Streamed messages are
    counted once per (day, message.id, requestId), keeping the largest value seen for each field."""

    def __init__(self, projects_root, days=HISTORY_DAYS, max_bytes=MAX_BYTES_PER_TICK, max_line=MAX_LINE):
        self.root = os.path.expanduser(projects_root)
        self.days = days
        self.max_bytes = max_bytes
        self.max_line = max_line
        self.bytes_read = 0
        self._queue = None   # files still to read, or None when no scan is running

    @property
    def busy(self):
        return self._queue is not None

    def start(self, today: dt.date):
        self._begin(today - dt.timedelta(days=self.days), today)

    def start_yesterday(self, today: dt.date):
        self._begin(today - dt.timedelta(days=1), today)

    def start_since(self, first: dt.date, today: dt.date):
        """Scan first .. today - 1 (at least yesterday, at most the last `days` days)."""
        first = max(min(first, today - dt.timedelta(days=1)), today - dt.timedelta(days=self.days))
        self._begin(first, today)

    def stop(self):
        self._queue, self._seen, self._totals = None, {}, {}

    def _begin(self, first, end):
        self._first, self._end = first, end
        self._seen = {}     # (day, (message id, request id)) -> counts
        self._totals = {}   # day -> [input, output, cacheRead, cacheCreation]
        self._offset = 0
        midnight = time.mktime(first.timetuple())
        queue = []
        for path in _transcripts(self.root):
            try:
                if os.stat(path).st_mtime >= midnight:
                    queue.append(path)
            except OSError:
                continue
        self._queue = queue

    def _line(self, line):
        hit = _parse_usage(line)
        if hit is None:
            return
        day, key, counts = hit
        if not self._first <= day < self._end:
            return
        old = self._seen.get((day, key)) if key is not None else None
        new = counts if old is None else tuple(max(a, b) for a, b in zip(old, counts))
        if key is not None:
            self._seen[(day, key)] = new
        totals = self._totals.setdefault(day, [0, 0, 0, 0])
        for i in range(4):
            totals[i] = min(totals[i] + new[i] - (old[i] if old else 0), MAX_TOKENS)

    def tick(self):
        """The finished list [{date, input, output, cacheRead, cacheCreation}] (days with tokens, oldest
        first) on the tick the scan completes, else None."""
        if self._queue is None:
            return None
        budget = self.max_bytes
        while self._queue and budget > 0:
            pos, scanned, at_end = _read_lines(self._queue[0], self._offset, budget, self.max_line, self._line)
            budget -= scanned
            self.bytes_read += scanned
            if at_end:
                self._queue.pop(0)
                self._offset = 0
            else:
                self._offset = pos
        if self._queue:
            return None
        out = [dict({"date": day.isoformat()}, **{name: t[i] for i, (name, _) in enumerate(FIELDS)})
               for day, t in sorted(self._totals.items()) if any(t)]
        self._queue, self._seen, self._totals = None, {}, {}
        return out


def _pct(v):
    if v is None:
        return None
    if isinstance(v, bool) or not isinstance(v, (int, float)) or v != v:
        raise ValueError
    return float(min(max(v, 0), 100))


def _epoch_s(v):
    if v is None:
        return None
    if isinstance(v, bool) or not isinstance(v, (int, float)) or not 0 < v < 4102444800:
        raise ValueError
    return int(v)


def clean_plan(raw):
    """The five plan numbers, validated; None when malformed or when neither window is present."""
    if not isinstance(raw, dict):
        return None
    try:
        plan = {
            "fiveHourPct": _pct(raw.get("fiveHourPct")),
            "fiveHourResetsAt": _epoch_s(raw.get("fiveHourResetsAt")),
            "sevenDayPct": _pct(raw.get("sevenDayPct")),
            "sevenDayResetsAt": _epoch_s(raw.get("sevenDayResetsAt")),
            "observedAt": _epoch_s(raw.get("observedAt")),
        }
    except ValueError:
        return None
    if plan["observedAt"] is None or (plan["fiveHourPct"] is None and plan["sevenDayPct"] is None):
        return None
    return plan


def read_plan(root, now=None):
    """plan-usage.json from the install root if observed within 12 h, else None."""
    now = time.time() if now is None else now
    try:
        fd = os.open(os.path.join(root, "plan-usage.json"), os.O_RDONLY | os.O_NOFOLLOW)
        with os.fdopen(fd, "rb") as f:
            raw = json.loads(f.read(4096))
    except (OSError, ValueError):
        return None
    plan = clean_plan(raw)
    if plan is None or now - plan["observedAt"] > PLAN_MAX_AGE:
        return None
    return plan


class UsageWatcher:
    """The report's `usage` object. Today's tokens and the plan are refreshed at most every 60 s; the
    history scan advances a budgeted step on every call so the 35-day backfill finishes quickly."""

    def __init__(self, install_root, projects_root=os.path.join("~", ".claude", "projects"), counter=None,
                 history=None, key=None):
        self.root = install_root
        self.counter = counter or TokenCounter(projects_root)
        self.history = history or HistoryScanner(projects_root)
        self._key_fn = key  # None: machine_key() (looked up at call time)
        self._key = None
        self._key_read = False      # the saved <install root>/machine-key has been tried
        self._key_tried_at = None   # last failed lookup (epoch s)
        self._key_failures = 0
        self._history_failed = False
        self._scan_day = None
        self._pending = None
        self._at = None
        self._value = None

    def _key_path(self):
        return os.path.join(self.root, "machine-key")

    def _read_key(self):
        try:
            fd = os.open(self._key_path(), os.O_RDONLY | os.O_NOFOLLOW)
            with os.fdopen(fd, "rb") as f:
                raw = f.read(256).decode("ascii").strip()
        except (OSError, ValueError):
            return None
        return raw if _HEX64.fullmatch(raw) else None

    def _save_key(self, key):
        try:
            fd = os.open(self._key_path(), os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
            with os.fdopen(fd, "w") as f:
                f.write(key + "\n")
        except OSError:
            pass

    def _machine_key(self, now):
        """The saved key, else a lookup. Only a good key is kept; a failed lookup is retried at most
        every 5 minutes."""
        if self._key is not None:
            return self._key
        if not self._key_read:
            self._key_read = True
            self._key = self._read_key()
            if self._key is not None:
                return self._key
        last = self._key_tried_at
        if last is not None and 0 <= now - last < KEY_RETRY_SECONDS:
            return None
        try:
            key = (self._key_fn or machine_key)()
        except Exception:
            key = None
        if isinstance(key, str) and _HEX64.fullmatch(key):
            self._key = key
            self._save_key(key)
            return key
        self._key_tried_at = now
        self._key_failures += 1
        return None

    def _advance_history(self, now):
        today = dt.date.fromtimestamp(now)
        if self._scan_day is None or (today != self._scan_day and self.history.busy):
            self.history.start(today)   # first call, or the day changed before the full scan finished
        elif today > self._scan_day:
            self.history.start_since(self._scan_day, today)   # every day missed (asleep over midnights)
        elif today != self._scan_day:
            self.history.start_yesterday(today)   # the clock went back
        self._scan_day = today
        done = self.history.tick()
        if done:
            merged = {e["date"]: e for e in (self._pending or [])}
            merged.update((e["date"], e) for e in done)
            self._pending = [merged[d] for d in sorted(merged)][-HISTORY_DAYS:]

    def current(self, now=None):
        now = time.time() if now is None else now
        if self._at is None or now - self._at >= REFRESH_SECONDS or now < self._at:
            self._value = {"tokensToday": self.counter.tick(now), "plan": read_plan(self.root, now)}
            self._at = now
        try:
            self._advance_history(now)
        except Exception as e:   # history must never cost the report its tokensToday and plan
            if not self._history_failed:
                self._history_failed = True
                print(f"rivo-helper: history not counted: {type(e).__name__}", flush=True)
            self.history.stop()   # give up this scan rather than fail on the same spot every poll
        out = dict(self._value)
        key = self._machine_key(now)
        if key is not None:
            out["machineKey"] = key
        # A name-keyed backfill would double days already stored under the key: hold history back
        # until the key is known or the lookup has failed a few times (not just once, at login).
        if self._pending is not None and (key is not None or self._key_failures >= KEY_FAILURES_BEFORE_NAME):
            out["history"] = self._pending
        return out

    def acknowledge(self, sent_usage):
        """The hub took a report carrying `sent_usage`: drop the pending history if it went with it."""
        if self._pending is not None and isinstance(sent_usage, dict) and sent_usage.get("history") == self._pending:
            self._pending = None
