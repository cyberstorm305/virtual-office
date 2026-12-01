"""Virtual Office helper: snapshot + reporter (stdlib only, Python 3.9+)."""
from __future__ import annotations

import glob
import json
import os
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request

SUBAGENT_WINDOW = 90  # seconds
SUBAGENT_CAP = 50
HEARTBEAT_SECONDS = 30
USAGE_MIN_SECONDS = 60  # a change in usage alone is sent at most this often
BACKOFF_START = 3
BACKOFF_MAX = 60
KNOWN_STATES = {"busy", "working", "idle", "waiting", "blocked", "done", "stopped", "unknown"}
NEEDS_YOU = {
    "waiting": "is waiting on you (probably a permission prompt)",
    "blocked": "is blocked and waiting for you",
    "idle": "finished and is waiting for your reply",
}
REPAIR_MESSAGE = "Office helper needs re-pairing. Run the installer again."
POLL_SECONDS = 3
DEFAULT_INSTALL_ROOT = os.path.join("~", "Library", "Application Support", "RivoOffice")
DEFAULT_PROJECTS_ROOT = os.path.join("~", ".claude", "projects")


def count_subagents(session_id, projects_root=DEFAULT_PROJECTS_ROOT, now=time.time) -> int:
    """Count agent-*.jsonl files modified in the last 90 s. mtimes only, never contents."""
    if not session_id or not isinstance(session_id, str):
        return 0
    root = os.path.expanduser(projects_root)
    pattern = os.path.join(glob.escape(root), "*", glob.escape(session_id), "subagents", "agent-*.jsonl")
    cutoff = now() - SUBAGENT_WINDOW
    count = 0
    for path in glob.glob(pattern):
        try:
            if os.stat(path).st_mtime >= cutoff:
                count += 1
        except OSError:
            continue
    return min(count, SUBAGENT_CAP)


def _state(raw: dict) -> str | None:
    """Normalised state, or None when the entry's state is malformed (not a string)."""
    st = raw.get("state") or raw.get("status") or "unknown"
    if not isinstance(st, str):
        return None
    if st == "working":
        st = "busy"
    return st if st in KNOWN_STATES else "unknown"


def _clip(value, limit):
    """A string cut to the hub's column size; anything else becomes None."""
    return value[:limit] if isinstance(value, str) else None


def _started_at(value):
    """Epoch ms as an int, or None when missing or out of range (the hub would refuse it)."""
    if isinstance(value, (int, float)) and not isinstance(value, bool) and 0 < value < 4102444800000:
        return int(value)
    return None


def normalise(raw, subagent_count=count_subagents) -> list:
    """Hub snapshot. Malformed entries (non-dict, non-str sessionId or state) are skipped;
    odd optional fields are clamped so one bad session never makes the hub refuse the report."""
    out = []
    for s in raw:
        if not isinstance(s, dict):
            continue
        sid = s.get("sessionId")
        state = _state(s)
        if not sid or not isinstance(sid, str) or state is None:
            continue
        cwd = s.get("cwd")
        cwd = cwd if isinstance(cwd, str) else ""
        out.append({
            "sessionId": sid,
            "id": _clip(s.get("id"), 32),
            "name": _clip(s.get("name"), 200),
            "kind": "background" if s.get("kind") == "background" else "interactive",
            "state": state,
            "project": os.path.basename(cwd.rstrip("/"))[:120],
            "startedAt": _started_at(s.get("startedAt")),
            "subagents": subagent_count(sid),
        })
    return out


def read_sessions(run=subprocess.run) -> list | None:
    try:
        res = run(["claude", "agents", "--json", "--all"],
                  capture_output=True, text=True, timeout=10)
        if res.returncode != 0:
            return None
        data = json.loads(res.stdout)
    except (OSError, subprocess.SubprocessError, ValueError):
        return None
    return data if isinstance(data, list) else None


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    """Never follow 3xx: the bearer token must only go to the configured hub URL."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


_opener = urllib.request.build_opener(_NoRedirect)


def post_json(url, token, payload, timeout=10) -> int:
    """POST JSON; returns the HTTP status (a 3xx is returned as-is, not followed), 0 on network error."""
    req = urllib.request.Request(
        url, data=json.dumps(payload).encode(), method="POST",
        headers={"Authorization": f"Bearer {token}", "Content-Type": "application/json",
                 "Accept": "application/json"})
    try:
        with _opener.open(req, timeout=timeout) as resp:
            return resp.status
    except urllib.error.HTTPError as e:
        e.close()
        return e.code
    except (urllib.error.URLError, OSError, ValueError) as e:
        _log_unreachable(getattr(e, "reason", e))
        return 0


_unreachable_reasons = set()


def _log_unreachable(reason):
    """Say why the hub can't be reached, once per distinct reason (never the token or payload)."""
    text = str(reason)
    if text in _unreachable_reasons or len(_unreachable_reasons) >= 50:
        return
    _unreachable_reasons.add(text)
    print(f"rivo-helper: can't reach the hub: {text}", flush=True)


def macos_notify(title, message):
    def esc(t):
        return str(t).replace("\\", "\\\\").replace('"', '\\"')
    script = f'display notification "{esc(message)}" with title "{esc(title)}"'
    try:
        subprocess.run(["osascript", "-e", script], capture_output=True, timeout=10)
    except (OSError, subprocess.SubprocessError):
        pass


def attention_changes(prev: dict, sessions: list) -> list:
    return [s for s in sessions
            if s.get("state") in NEEDS_YOU and prev.get(s.get("sessionId")) != s.get("state")]


def _key(snapshot: list) -> list:
    return sorted(snapshot, key=lambda s: s["sessionId"])


class Reporter:
    def __init__(self, hub_url, token, post=post_json, now=time.monotonic, notify=macos_notify, on_sent=None):
        self.url = hub_url.rstrip("/") + "/api/v1/report"
        self.token = token
        self._post = post
        self._now = now
        self._notify = notify
        self._on_sent = on_sent  # called with the posted usage after a 2xx (e.g. to drop sent history)
        self.paused = False
        self._last = None
        self._last_usage = None
        self._last_sent_at = None
        self._backoff = 0
        self._retry_at = 0.0
        self._logged_status = None

    def _fail(self, status) -> str:
        self._backoff = BACKOFF_START if not self._backoff else min(self._backoff * 2, BACKOFF_MAX)
        self._retry_at = self._now() + self._backoff
        if status and status != self._logged_status:
            print(f"rivo-helper: hub returned {status}", flush=True)
        self._logged_status = status
        return "error"

    def tick(self, sessions, usage=None) -> str:
        """Report when the sessions change, on the 30 s heartbeat, or when only `usage` changed and
        the last report is at least 60 s old. `usage` (tokens today, plan %) rides along when given."""
        if self.paused:
            return "unauthorised"
        if sessions is None:
            return "skipped"
        now = self._now()
        if self._backoff and now < self._retry_at:
            return "waiting"
        snapshot = _key(sessions)
        due = self._last_sent_at is None or now - self._last_sent_at >= HEARTBEAT_SECONDS
        usage_due = usage != self._last_usage and (
            self._last_sent_at is None or now - self._last_sent_at >= USAGE_MIN_SECONDS)
        if snapshot == self._last and not due and not usage_due:
            return "unchanged"
        payload = {"sessions": snapshot}
        if usage is not None:
            payload["usage"] = usage
        status = self._post(self.url, self.token, payload)
        if status == 401:
            self.paused = True
            print("rivo-helper: re-pair needed", flush=True)
            self._notify("Virtual Office", REPAIR_MESSAGE)
            return "unauthorised"
        if 200 <= status < 300:
            self._last, self._last_usage, self._last_sent_at = snapshot, usage, now
            self._backoff, self._logged_status = 0, None
            if self._on_sent is not None:
                self._on_sent(usage)
            return "sent"
        return self._fail(status)


def install_root() -> str:
    return os.path.expanduser(os.environ.get("RVO_INSTALL_ROOT") or DEFAULT_INSTALL_ROOT)


def mark_needs_repair(root):
    """Tell install.sh the saved token is no good (revoked, device removed, blank): it must re-pair."""
    try:
        fd = os.open(os.path.join(root, "needs-repair"), os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, "w") as f:
            f.write(time.strftime("%Y-%m-%dT%H:%M:%S%z"))
    except OSError:
        pass


def load_settings(root):
    """(hub_url, token) from <root>/config.json and <root>/token, or None if either is missing/bad."""
    try:
        with open(os.path.join(root, "token")) as f:
            token = f.read().strip()
        with open(os.path.join(root, "config.json")) as f:
            hub = json.load(f).get("hub")
    except (OSError, ValueError, AttributeError):
        return None
    if not token:
        mark_needs_repair(root)
        return None
    if not isinstance(hub, str) or not hub:
        return None
    return hub, token


def _usage_now(usage):
    """The report's usage object, or None if it can't be worked out (never stops a report)."""
    if usage is None:
        return None
    try:
        return usage()
    except Exception as e:
        print(f"rivo-helper: usage not counted: {type(e).__name__}", flush=True)
        return None


def poll_once(reporter, state, prev, notify_changes, read=None, usage=None):
    """One poll: refresh the local view, report to the hub, notify. Returns the new `prev`.
    usage: optional callable returning the report's `usage` object (throttled by its owner)."""
    raw = (read or read_sessions)()
    if raw is None:
        state.fail("Couldn't read this Mac's agents (is `claude` installed?)")
        reporter.tick(None)
        return prev
    state.update(raw)
    reporter.tick(normalise(raw), _usage_now(usage))
    sessions = state.payload()["sessions"]
    return notify_changes(prev, sessions)


SERVER_RETRY_TICKS = 10  # ~30 s at the 3 s poll
MISSING_CONFIG_PAUSE = 300  # seconds: keeps KeepAlive from spinning when there is nothing to do


class LocalServerKeeper:
    """Keeps trying to start the local server (e.g. port 7777 was busy) every 10th tick.
    Logs only on the first failure and on success."""

    def __init__(self, make_server, state, hub_origin=None):
        self._make, self._state, self._hub = make_server, state, hub_origin
        self.server = None
        self._ticks = 0
        self._failed = False

    def tick(self):
        if self.server is not None:
            return
        due = self._ticks % SERVER_RETRY_TICKS == 0
        self._ticks += 1
        if not due:
            return
        try:
            server = self._make(state=self._state, hub_origin=self._hub)
            threading.Thread(target=server.serve_forever, daemon=True).start()
        except OSError as e:
            if not self._failed:
                print(f"rivo-helper: local server not started ({e}); still reporting, will retry", flush=True)
            self._failed = True
            return
        self.server = server
        print("rivo-helper: local office is up on http://localhost:7777", flush=True)


def main(sleep=time.sleep, loops=None) -> int:
    # NOTE: run as a script this module is loaded twice (as __main__, and again as rivo_helper when
    # rivo_local imports it), so never keep state in module globals that the two copies must share.
    root = install_root()
    settings = load_settings(root)
    if settings is None:
        print(f"rivo-helper: no token or config.json in {root}. Run install.sh again.", flush=True)
        sleep(MISSING_CONFIG_PAUSE)
        return 1
    hub, token = settings
    import rivo_local  # imported here: rivo_local itself imports this module
    import rivo_usage

    state = rivo_local.LocalState(os.path.join(root, "parked.json"))
    hub_origin = rivo_local.hub_origin_of(hub)
    if hub_origin is None:
        print("rivo-helper: the hub address in config.json must be https:// (or http://localhost for "
              "development). Not starting the local server or reporting. Run install.sh again.", flush=True)
        sleep(MISSING_CONFIG_PAUSE)
        return 1
    keeper = LocalServerKeeper(rivo_local.make_server, state, hub_origin)
    usage = rivo_usage.UsageWatcher(root, DEFAULT_PROJECTS_ROOT)
    reporter = Reporter(hub, token, on_sent=usage.acknowledge)
    print(f"rivo-helper: reporting to {hub}", flush=True)
    prev = None
    n = 0
    marked = False
    while loops is None or n < loops:
        n += 1
        try:
            keeper.tick()
            prev = poll_once(reporter, state, prev, rivo_local.notify_changes, usage=usage.current)
            if reporter.paused and not marked:  # 401: the token was revoked or the device removed
                mark_needs_repair(root)
                marked = True
        except Exception as e:  # the loop must never die
            print(f"rivo-helper: poll failed: {type(e).__name__}", flush=True)
        sleep(POLL_SECONDS)
    return 0


if __name__ == "__main__":
    sys.exit(main())
