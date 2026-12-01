"""Virtual Office helper: the local server on http://127.0.0.1:7777 (stdlib only).

Ported from agent-board's server.py, minus LAN sharing. It serves the local office pages
and runs actions on this Mac's own agents. Requests from the hosted office page
(the hub origin from config.json) may open agents freely, but closing one (stop, remove, quit) needs a human
to click a native macOS dialog that the page can't click.
"""
from __future__ import annotations

import hmac
import json
import os
import re
import secrets
import shlex
import signal
import subprocess
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse

from rivo_helper import NEEDS_YOU, count_subagents, macos_notify

PORT = 7777
BIND_HOST = "127.0.0.1"  # this Mac only: no LAN sharing in the helper
DEFAULT_HUB_ORIGIN = "http://localhost:8080"  # the real one comes from config.json
LOCAL_ORIGINS = {"http://localhost:7777", "http://127.0.0.1:7777"}
HUB_ORIGIN = DEFAULT_HUB_ORIGIN
ALLOWED_ORIGINS = {HUB_ORIGIN} | LOCAL_ORIGINS


def hub_origin_of(url):
    """Normalised origin (lowercase scheme://host[:port], no path) of the configured hub, or None
    if it isn't acceptable: https only, except http://localhost and http://127.0.0.1 for development."""
    url = str(url)
    if any(c.isspace() or ord(c) < 32 or ord(c) == 127 for c in url):
        return None
    try:
        u = urlparse(url)
        host, port = u.hostname, u.port
    except ValueError:
        return None
    if port == 0:
        return None
    if not host or host.endswith(".") or ":" in host or u.username or u.password or u.scheme not in ("http", "https"):
        return None
    if port == {"https": 443, "http": 80}[u.scheme]:
        port = None
    if u.scheme == "http" and host not in ("localhost", "127.0.0.1"):
        return None
    return f"{u.scheme}://{host}" + (f":{port}" if port else "")


def allowed_origins(hub_origin):
    return {hub_origin} | LOCAL_ORIGINS
HERE = os.path.dirname(os.path.abspath(__file__))
PAGES_DIR = os.path.join(HERE, "local")
INSTALL_DIR = os.path.expanduser(os.path.join("~", "Library", "Application Support", "RivoOffice"))
PARKED_FILE = os.path.join(INSTALL_DIR, "parked.json")
# Folder that terminal commands start in when a session has no folder of its own.
START_DIR = os.path.expanduser(os.environ.get("AGENT_BOARD_START_DIR", "~/Sites"))
MAX_BODY = 64 * 1024
MAX_AVATAR_BODY = 2000
DONE_CAP = 50

# Your avatar: every field comes from a small fixed palette or enum (kept in sync with office3d.html
# and agent-board's server.py).
AVATAR_ENUMS = {
    "skin": ["#f5d0b5", "#e8b48f", "#c98e64", "#a26a42", "#7a4b2a", "#f1c7a0"],
    "hairStyle": [0, 1, 2, 3, 4],   # short, long, bun, spiky, bald
    "hairColor": ["#2b2118", "#5a3a22", "#a0622d", "#d9a441", "#8c8c8c", "#b5462f", "#1f2a44", "#e7e1d4"],
    "top": ["#19a09b", "#14324a", "#7b1e3a", "#3d8bd9", "#e2604f", "#9a5bd1", "#3fa66b", "#e89b2f"],
}
AVATAR_BOOLS = ("glasses", "headphones", "beard", "hat")
AVATAR_DEFAULT = {"skin": "#e8b48f", "hairStyle": 0, "hairColor": "#2b2118", "top": "#7b1e3a",
                  "glasses": True, "headphones": False, "beard": False, "hat": False}


def validate_avatar(data):
    """Returns (clean, error). Unknown keys are dropped, missing ones take the default, bad values are an error."""
    if not isinstance(data, dict):
        return None, "Expected an object"
    clean = dict(AVATAR_DEFAULT)
    for name, allowed in AVATAR_ENUMS.items():
        if name in data:
            v = data[name]
            if isinstance(v, bool) or v not in allowed or type(v) is not type(allowed[0]):
                return None, f"Bad value for {name}"
            clean[name] = v
    for name in AVATAR_BOOLS:
        if name in data:
            if not isinstance(data[name], bool):
                return None, f"Bad value for {name}"
            clean[name] = data[name]
    return clean, None


def write_json_atomic(path, obj):
    """Write through a private, uniquely named temp file (mkstemp: O_EXCL, mode 0600, so a planted
    symlink or a concurrent writer can't interfere), fsync, then replace."""
    directory = os.path.dirname(path)
    os.makedirs(directory, exist_ok=True)
    fd, tmp = tempfile.mkstemp(dir=directory, prefix="." + os.path.basename(path) + ".", suffix=".tmp")
    try:
        with os.fdopen(fd, "w") as f:
            json.dump(obj, f)
            f.flush()
            os.fsync(f.fileno())
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise


def load_avatar(path):
    try:
        with open(path) as f:
            clean, err = validate_avatar(json.load(f))
        return clean if not err else dict(AVATAR_DEFAULT)
    except (OSError, ValueError):
        return dict(AVATAR_DEFAULT)
CANCELLED = "Cancelled on the Mac."
GONE = "That session isn't in the list any more"
APP_NAME = "Virtual Office"


def state_of(s):
    st = s.get("state") or s.get("status") or "unknown"
    return "busy" if st == "working" else st  # background sessions say "working"


# ---------------------------------------------------------------- local session list + parking
class LocalState:
    """The latest `claude agents` list as the local pages see it (full entries, with
    `parked` and `subagents`), plus parking. Thread-safe."""

    def __init__(self, parked_file=PARKED_FILE):
        self.parked_file = parked_file
        root = os.path.dirname(parked_file)  # the install root: avatar.json and done-today.json live beside parked.json
        self.avatar_file = os.path.join(root, "avatar.json")
        self.done_file = os.path.join(root, "done-today.json")
        self._done_failed = False
        self._prev_states = None  # sessionId -> state at the previous poll; None before the first
        self.lock = threading.Lock()
        self.sessions = []
        self.error = None
        self.last_poll = 0.0
        self.parked = self._load_parked()  # sessionId -> state it was in when parked

    def _load_parked(self):
        try:
            with open(self.parked_file) as f:
                data = json.load(f)
            return {str(k): str(v) for k, v in data.items()} if isinstance(data, dict) else {}
        except (OSError, ValueError):
            return {}

    def _save_parked(self):
        """Atomic write (temp file + replace). Call with the lock held."""
        try:
            write_json_atomic(self.parked_file, self.parked)
        except OSError:
            pass

    def update(self, raw, subagent_count=count_subagents, now=time.time):
        """Store a fresh `claude agents` list. Parked sessions whose state changed (or that
        are gone) wake up on their own. Returns the stored list."""
        sessions = [dict(s) for s in raw
                    if isinstance(s, dict) and isinstance(s.get("sessionId"), str) and s.get("sessionId")]
        for s in sessions:
            s["subagents"] = subagent_count(s["sessionId"])
        current = {s["sessionId"]: state_of(s) for s in sessions}
        with self.lock:
            if self._prev_states is not None:  # only an explicit transition into done/stopped counts
                for s in sessions:
                    if current[s["sessionId"]] in ("done", "stopped") \
                            and self._prev_states.get(s["sessionId"]) not in (None, "done", "stopped"):
                        self._record_done(s, now)
            self._prev_states = current
            gone = [sid for sid, st in self.parked.items() if current.get(sid) != st]
            for sid in gone:
                del self.parked[sid]
            if gone:
                self._save_parked()
            for s in sessions:
                s["parked"] = s["sessionId"] in self.parked
            self.sessions, self.error, self.last_poll = sessions, None, now()
        return sessions

    @staticmethod
    def _today(now):
        return time.strftime("%Y-%m-%d", time.localtime(now()))

    def _load_done(self, now):
        """Today's finished sessions; anything from an earlier local day is gone. Lock held."""
        try:
            with open(self.done_file) as f:
                data = json.load(f)
            if data.get("date") == self._today(now) and isinstance(data.get("items"), list):
                return [i for i in data["items"] if isinstance(i, dict)][:DONE_CAP]
        except (OSError, ValueError, AttributeError):
            pass
        return []

    def _record_done(self, s, now):
        """Newest first, capped, no duplicates. Only the project's folder name is kept, never the path."""
        items = [i for i in self._load_done(now) if i.get("id") != s.get("sessionId")]
        items.insert(0, {"id": s.get("sessionId"), "name": str(s.get("name") or s.get("id") or "")[:80],
                         "project": project_of(s)[:80], "startedAt": s.get("startedAt"),
                         "doneAt": int(now() * 1000)})
        try:
            write_json_atomic(self.done_file, {"date": self._today(now), "items": items[:DONE_CAP]})
        except OSError:
            if not self._done_failed:  # log once, never the path
                self._done_failed = True
                print("rivo-helper: couldn't save done-today.json", flush=True)

    def save_avatar(self, clean):
        with self.lock:  # one avatar write at a time
            write_json_atomic(self.avatar_file, clean)

    def done_today(self, now=time.time):
        with self.lock:
            return self._load_done(now)

    def fail(self, message, now=time.time):
        with self.lock:
            self.error, self.last_poll = message, now()

    def find(self, session_id):
        """Actions only ever run on sessions Claude Code itself reported, never on raw ids."""
        if not isinstance(session_id, str) or not session_id:
            return None
        with self.lock:
            for s in self.sessions:
                if s.get("sessionId") == session_id:
                    return s
        return None

    def park(self, session_id, park):
        with self.lock:
            s = next((x for x in self.sessions if x.get("sessionId") == session_id), None)
            if s is None:
                return False
            if park:
                self.parked[session_id] = state_of(s)
            else:
                self.parked.pop(session_id, None)
            s["parked"] = park
            self._save_parked()
        return True

    def payload(self):
        with self.lock:
            return {"sessions": self.sessions, "error": self.error, "lastPoll": self.last_poll,
                    "canControl": True}


STATE = LocalState()


def find_session(session_id, state=None):
    return (state or STATE).find(session_id)


def notify_changes(prev, sessions, notify=macos_notify):
    """macOS notification for each own, unparked agent that newly entered waiting/blocked/idle.
    `prev` is the previous return value (None before the first poll: nothing is shown)."""
    current = {s.get("sessionId"): state_of(s) for s in sessions}
    if prev is not None:
        for s in sessions:
            st = state_of(s)
            if s.get("parked") or st not in NEEDS_YOU or prev.get(s.get("sessionId")) == st:
                continue
            name = s.get("name") or s.get("id") or "A session"
            notify(f"{name}", f"{NEEDS_YOU[st].capitalize()}\n{s.get('cwd') or ''}")
    return current


# ---------------------------------------------------------------- actions (ported from server.py)
def applescript_str(text):
    return '"' + text.replace("\\", "\\\\").replace('"', '\\"') + '"'


def open_in_terminal(command):
    subprocess.run(["osascript", "-e", f'tell application "Terminal" to do script {applescript_str(command)}',
                    "-e", 'tell application "Terminal" to activate'], capture_output=True)


def focus_terminal_tab(pid):
    tty = subprocess.run(["ps", "-o", "tty=", "-p", str(int(pid))], capture_output=True, text=True).stdout.strip()
    if not tty or tty == "??":
        return False
    script = f'''
    tell application "Terminal"
      repeat with w in windows
        repeat with t in tabs of w
          if tty of t is {applescript_str("/dev/" + tty)} then
            set selected of t to true
            set index of w to 1
            activate
            return "ok"
          end if
        end repeat
      end repeat
    end tell
    return "missing"'''
    out = subprocess.run(["osascript", "-e", script], capture_output=True, text=True)
    return out.stdout.strip() == "ok"


def open_in_termius(command):
    """Termius can't be told to run a local command, so copy it and bring Termius forward."""
    subprocess.run(["pbcopy"], input=command, text=True)
    subprocess.run(["open", "-a", "Termius"], capture_output=True)


def ancestor_app(pid):
    """Return 'Termius' or 'Terminal' if that app is an ancestor of pid."""
    pid = int(pid)
    for _ in range(15):
        out = subprocess.run(["ps", "-o", "ppid=,comm=", "-p", str(pid)], capture_output=True, text=True).stdout.strip()
        if not out:
            return None
        ppid, comm = out.split(None, 1)
        if "Termius" in comm:
            return "Termius"
        if comm.endswith("/Terminal") or comm == "Terminal":
            return "Terminal"
        pid = int(ppid)
        if pid <= 1:
            return None
    return None


def run_claude(*args):
    try:
        out = subprocess.run(["claude", *args], capture_output=True, text=True, timeout=60)
    except (OSError, subprocess.SubprocessError):
        return False, "Couldn't run claude"
    msg = (out.stdout + out.stderr).strip()
    return out.returncode == 0, msg


def close_label(s):
    """What `close` does to this session, as the confirm button says it."""
    if s.get("kind") == "background":
        return "Remove" if state_of(s) in ("done", "stopped") else "Stop"
    return "Quit"


def session_action(action, s, app="terminal"):
    """Returns (ok, message)."""
    st = state_of(s)
    if s.get("kind") == "background":
        sid = s["id"]
        if action == "open":
            command = f"cd {shlex.quote(s.get('cwd') or START_DIR)} && claude attach {shlex.quote(sid)}"
            if app == "termius":
                open_in_termius(command)
                return True, f"Command copied. In Termius, open a local terminal and press ⌘V, then Return:\n{command}"
            open_in_terminal(command)
            return True, "Opened in Terminal"
        if action == "close":
            if st in ("done", "stopped"):
                ok, msg = run_claude("rm", sid)
                return ok, msg or ("Removed from the list" if ok else "Couldn't remove it")
            ok, msg = run_claude("stop", sid)
            return ok, msg or ("Stopped" if ok else "Couldn't stop it")
    else:  # interactive: already open in some terminal
        pid = s.get("pid")
        if not pid:
            return False, "No process id for this session"
        if action == "open":
            where = ancestor_app(pid)
            if where == "Terminal" and focus_terminal_tab(pid):
                return True, "Brought its Terminal window to the front"
            if where == "Termius":
                subprocess.run(["open", "-a", "Termius"], capture_output=True)
                return True, "It's running in Termius. Brought Termius to the front"
            return False, "It's running somewhere other than Terminal or Termius (e.g. an IDE terminal), so it can't be brought forward from here"
        if action == "close":
            try:
                os.kill(int(pid), signal.SIGTERM)
                return True, "Asked it to quit. Its conversation is saved and can be resumed with claude --resume"
            except ProcessLookupError:
                return True, "It had already quit"
    return False, "Unknown action"


# ---------------------------------------------------------------- native confirm
# The agent name, action and project arrive as argv (`osascript - <name> <action> <project>`),
# so they are data and never part of the script text: nothing can break out.
CONFIRM_SCRIPT = '''on run argv
  set agentName to item 1 of argv
  set actionName to item 2 of argv
  set projectName to item 3 of argv
  set whereText to ""
  if projectName is not "" then set whereText to " (" & projectName & ")"
  set msg to actionName & " " & quote & agentName & quote & whereText & " on this Mac?" & return & return & "The Virtual Office page asked for this. Only click " & actionName & " if you did."
  activate
  try
    set r to display dialog msg with title "Virtual Office" buttons {"Cancel", actionName} default button "Cancel" cancel button "Cancel" with icon caution giving up after 60
  on error number -128
    return "cancel"
  end try
  if gave up of r then return "timeout"
  return "confirmed:" & (button returned of r)
end run
'''


def confirm_dialog(agent_name: str, action: str, project: str = "", run=subprocess.run) -> bool:
    """Ask the person at this Mac. True only if they clicked the action button."""
    try:
        out = run(["osascript", "-", str(agent_name), str(action), str(project or "")], input=CONFIRM_SCRIPT,
                  capture_output=True, text=True, timeout=75)
    except (OSError, subprocess.SubprocessError):
        return False
    return out.returncode == 0 and (out.stdout or "").strip() == f"confirmed:{action}"


_confirm_lock = threading.Lock()  # one native dialog at a time
FAILED = "Couldn't do that on the Mac."
# The hub only ever gets these fixed texts: never a command, cwd or subprocess output.
HUB_DONE = {"open": "Opened on the Mac.", "Stop": "Stopped.", "Remove": "Removed.", "Quit": "Asked it to quit."}


def project_of(s):
    cwd = s.get("cwd")
    return os.path.basename(cwd.rstrip("/")) if isinstance(cwd, str) else ""


def handle_action(action, session_id, app, origin, confirm=None, state=None, hub_origin=DEFAULT_HUB_ORIGIN):
    """Run open/close/park/unpark on one of this Mac's sessions. Returns (status, body)."""
    if origin not in allowed_origins(hub_origin):
        return 403, {"ok": False, "message": "Forbidden"}
    if action not in ("open", "close", "park", "unpark"):
        return 404, {"ok": False, "message": "Unknown action"}
    state = state or STATE
    s = state.find(session_id)
    if not s:
        return 404, {"ok": False, "message": GONE}
    if action in ("park", "unpark"):
        park = action == "park"
        if not state.park(session_id, park):
            return 404, {"ok": False, "message": GONE}
        return 200, {"ok": True, "message": "Sent to the break room" if park else "Woken up"}
    hub = origin == hub_origin
    app = "termius" if app == "termius" else "terminal"
    if hub and app == "termius":  # it would overwrite the clipboard with a command holding the path
        return 403, {"ok": False, "message": "Open Termius from the local office."}
    label = close_label(s)
    if action == "close" and hub:
        confirm = confirm or confirm_dialog
        if not _confirm_lock.acquire(blocking=False):
            return 409, {"ok": False, "message": "Another confirmation is already open on the Mac."}
        try:
            confirmed = confirm(s.get("name") or s.get("id") or "this agent", label, project_of(s))
        finally:
            _confirm_lock.release()
        if not confirmed:
            return 409, {"ok": False, "message": CANCELLED}
        now = state.find(session_id)  # the list may have moved on while the dialog was open
        if not now or now.get("pid") != s.get("pid") or close_label(now) != label:
            return 409, {"ok": False, "message": "That agent changed while you were deciding. Try again."}
        s = now
    try:
        ok, message = session_action(action, s, app)
    except Exception:  # never drop the connection; never echo the error
        return 500, {"ok": False, "message": FAILED}
    if hub:
        message = HUB_DONE["open" if action == "open" else label] if ok else FAILED
    return 200, {"ok": ok, "message": message}


# ---------------------------------------------------------------- HTTP
PAGES = {"/": "office3d.html", "/3d": "office3d.html", "/2d": "index.html", "/index.html": "index.html"}

# three.js is vendored (helper/local/vendor/three, see SOURCE.txt) so the local office works
# offline. The page files stay byte-identical to agent-board's; the import map is rewritten
# when served. Only these exact files are served: no path is ever built from the request.
VENDOR_DIR = os.path.join(PAGES_DIR, "vendor", "three")
VENDOR_FILES = {
    "/vendor/three/three.module.js": "three.module.js",
    "/vendor/three/addons/controls/OrbitControls.js": os.path.join("addons", "controls", "OrbitControls.js"),
    "/vendor/three/addons/renderers/CSS2DRenderer.js": os.path.join("addons", "renderers", "CSS2DRenderer.js"),
}
VENDOR_REWRITES = (
    (b"https://cdn.jsdelivr.net/npm/three@0.160.0/build/three.module.js", b"/vendor/three/three.module.js"),
    (b"https://cdn.jsdelivr.net/npm/three@0.160.0/examples/jsm/", b"/vendor/three/addons/"),
)


def use_vendored(page: bytes) -> bytes:
    for cdn, local in VENDOR_REWRITES:
        page = page.replace(cdn, local)
    return page

# Local-origin POSTs must carry this per-process secret. The server hands it out only to a
# page load the person started themselves (Sec-Fetch-Site `none` or absent: a typed URL,
# bookmark or Dock link). The page keeps it in sessionStorage, which is per tab and per
# origin and never copied from a cross-origin opener, so /  <->  /2d switching inside that
# tab stays armed, while a window the hub opened (even after clicking the page's own links)
# never gets it. Any other cross-site/same-site load clears the stored token first.
# Never sent in JSON, in headers, or to the hub.
ACTION_TOKEN = secrets.token_urlsafe(32)
ACTION_HEADER = "X-Rivo-Action"
TOKEN_STORAGE_KEY = "rivo-action"
NEED_TOKEN = "Open the local office yourself (type localhost:7777) to use its controls."
VIEW_ONLY_BANNER = ("View-only: this window was opened from another site. Type localhost:7777 in the "
                    "address bar (or use a bookmark) to use the controls.")
CONTROLS_OFF_BANNER = "Controls are off. Type localhost:7777 in the address bar to switch them back on."
TOKEN_FETCH_SITES = (None, "none")      # the server's token: only for loads the person started
STORED_TOKEN_FETCH_SITES = ("same-origin",)  # may reuse this tab's stored token

# Uses only window.*, document and location, so it can be run under node in the tests.
# The header goes only on same-origin POSTs (relative URLs resolve to location.origin).
_ACTION_SCRIPT = """<script>(() => {
  const KEY = __KEY__, HEADER = __HEADER__, NEED_TOKEN = __NEED__;
  const serverToken = __TOKEN__, mayUseStored = __STORED__;
  const store = (() => { try { return window.sessionStorage; } catch (e) { return null; } })();
  const read = () => { try { return store ? store.getItem(KEY) : null; } catch (e) { return null; } };
  const write = (v) => { try { if (store) store.setItem(KEY, v); } catch (e) {} };
  const forget = () => { try { if (store) store.removeItem(KEY); } catch (e) {} };
  // A load started by another site disarms this tab first: a hub-started navigation, or a
  // hub popup whose sessionStorage the browser cloned, never keeps (or later reuses) a token.
  if (!serverToken && !mayUseStored) forget();
  const banner = (text) => {
    const show = () => {
      let b = document.getElementById("rivo-banner");
      if (!b) {
        b = document.createElement("div");
        b.id = "rivo-banner";
        b.setAttribute("role", "alert");
        b.style.cssText = "position:fixed;top:0;left:0;right:0;z-index:2147483647;padding:10px 16px;background:#0a1c26;color:#fff;font:600 14px/1.4 system-ui,sans-serif;text-align:center";
        document.body.prepend(b);
      }
      b.textContent = text;
    };
    if (document.body) show(); else document.addEventListener("DOMContentLoaded", show);
  };
  let token = serverToken || (mayUseStored ? read() : null);
  if (serverToken) write(serverToken);
  window.RIVO_ACTION_TOKEN = token || null;
  if (!token) banner(__VIEW_ONLY__);
  const realFetch = window.fetch.bind(window);
  window.fetch = async (input, init) => {
    init = init || {};
    const req = input instanceof Request ? input : null;
    const url = new URL(req ? req.url : String(input), location.href);
    const method = String(init.method || (req && req.method) || "GET").toUpperCase();
    if (url.origin !== location.origin || method !== "POST") return realFetch(input, init);
    if (token) {
      const headers = new Headers(init.headers || (req ? req.headers : undefined));
      headers.set(HEADER, token);
      init = Object.assign({}, init, { headers });
    }
    const res = await realFetch(input, init);
    if (res && res.status === 403) {
      try {
        const body = await res.clone().json();
        if (body && body.message === NEED_TOKEN) {   // stale token, e.g. the helper restarted
          token = null;
          window.RIVO_ACTION_TOKEN = null;
          forget();
          banner(__CONTROLS_OFF__);
        }
      } catch (e) {}
    }
    return res;
  };
})();</script>"""


def action_script(token=None, use_stored=False) -> str:
    values = {"__KEY__": TOKEN_STORAGE_KEY, "__HEADER__": ACTION_HEADER, "__NEED__": NEED_TOKEN,
              "__TOKEN__": token or None, "__STORED__": bool(use_stored),
              "__VIEW_ONLY__": VIEW_ONLY_BANNER, "__CONTROLS_OFF__": CONTROLS_OFF_BANNER}
    out = _ACTION_SCRIPT
    for k, v in values.items():
        out = out.replace(k, json.dumps(v))
    return out


_HEAD_OPEN = re.compile(rb"<head(?:\s[^>]*)?>", re.I)
_DOCTYPE = re.compile(rb"<!doctype[^>]*>", re.I)


def inject(page: bytes, snippet: str) -> bytes:
    """Insert the snippet before </head>; else right after <head>; else after the doctype."""
    data = snippet.encode()
    i = page.lower().find(b"</head>")
    if i < 0:
        m = _HEAD_OPEN.search(page) or _DOCTYPE.search(page)
        i = m.end() if m else 0
    return page[:i] + data + page[i:]


def page_script(fetch_site, token) -> str:
    """The action script for one page load, by who started it (Sec-Fetch-Site)."""
    if fetch_site in TOKEN_FETCH_SITES:
        return action_script(token)
    return action_script(None, use_stored=fetch_site in STORED_TOKEN_FETCH_SITES)


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    @property
    def state(self):
        return getattr(self.server, "state", None) or STATE

    @property
    def allowed(self):
        return self.server.allowed_origins

    def _origin(self):
        return self.headers.get("Origin")

    def _cors(self):
        origin = self._origin()
        if origin in self.allowed:  # never "*"; disallowed origins get nothing
            self.send_header("Access-Control-Allow-Origin", origin)
            self.send_header("Access-Control-Allow-Private-Network", "true")
            self.send_header("Access-Control-Allow-Headers", "Content-Type")
            self.send_header("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
            self.send_header("Vary", "Origin")

    def _send(self, code, body, ctype):
        data = body.encode() if isinstance(body, str) else body
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Cache-Control", "no-store")
        self._cors()
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(data)

    def end_headers(self):
        # Never framable: a framed local page could be clickjacked into a local-origin Stop.
        self.send_header("X-Frame-Options", "DENY")
        self.send_header("Content-Security-Policy", "frame-ancestors 'none'")
        super().end_headers()

    def _json(self, code, obj):
        self._send(code, json.dumps(obj), "application/json")

    def _forbidden(self):
        self._json(403, {"ok": False, "message": "Forbidden"})

    def _loopback(self):
        return self.client_address[0] in ("127.0.0.1", "::1")

    def _host_ok(self):
        """Refuse DNS-rebinding: the Host must name this Mac's loopback port."""
        port = self.server.server_address[1]
        return self.headers.get("Host", "") in (f"localhost:{port}", f"127.0.0.1:{port}")

    def do_OPTIONS(self):
        if not self._loopback() or not self._host_ok() or self._origin() not in self.allowed:
            return self._send(403, "", "text/plain")
        self.send_response(204)
        self.send_header("Content-Length", "0")
        self._cors()
        self.end_headers()

    def do_GET(self):
        origin = self._origin()
        if not self._loopback() or not self._host_ok() or (origin is not None and origin not in self.allowed):
            return self._forbidden()
        path = urlparse(self.path).path
        if path == "/health":
            return self._json(200, {"ok": True})
        if origin is not None and origin not in LOCAL_ORIGINS:
            return self._forbidden()  # the hosted page only needs /health and the POSTs
        if path in PAGES:
            if self.headers.get("Sec-Fetch-Dest", "") in ("iframe", "frame", "embed", "object"):
                return self._forbidden()
            with open(os.path.join(PAGES_DIR, PAGES[path]), "rb") as f:
                page = f.read()
            script = page_script(self.headers.get("Sec-Fetch-Site"), self.server.action_token)
            return self._send(200, inject(use_vendored(page), script), "text/html; charset=utf-8")
        if path in VENDOR_FILES:
            with open(os.path.join(VENDOR_DIR, VENDOR_FILES[path]), "rb") as f:
                return self._send(200, f.read(), "text/javascript; charset=utf-8")
        if path == "/api/sessions":
            return self._json(200, self.state.payload())
        if path == "/api/done-today":
            return self._json(200, {"items": self.state.done_today()})
        if path == "/api/me/avatar":
            return self._json(200, load_avatar(self.state.avatar_file))
        if path == "/api/share-info":  # the pages' Share button: sharing is always off here
            return self._json(200, {"links": [], "listening": BIND_HOST})
        self._send(404, "not found", "text/plain")

    do_HEAD = do_GET

    def _body(self, limit=MAX_BODY):
        try:
            length = int(self.headers.get("Content-Length", "0"))
            if length < 0 or length > limit:
                return None
            body = json.loads(self.rfile.read(length) or b"{}")
        except (ValueError, RecursionError):
            return None
        return body if isinstance(body, dict) else None

    def do_POST(self):
        origin = self._origin()
        # Controlling agents: only from this Mac, and only from an allowed page. Checked first.
        if not self._loopback() or not self._host_ok() or origin not in self.allowed:
            return self._forbidden()
        site = self.headers.get("Sec-Fetch-Site")
        if origin in LOCAL_ORIGINS and site is not None and site != "same-origin":
            return self._forbidden()  # a local-origin POST must come from the local page itself
        if origin in LOCAL_ORIGINS and not hmac.compare_digest(
                self.headers.get(ACTION_HEADER, "").encode(), self.server.action_token.encode()):
            return self._json(403, {"ok": False, "message": NEED_TOKEN})
        path = urlparse(self.path).path
        if path.startswith("/api/session/"):
            body = self._body()
            if body is None:
                return self._json(400, {"ok": False, "message": "Bad request"})
            code, out = handle_action(path[len("/api/session/"):], body.get("sessionId"), body.get("app"),
                                      origin, state=self.state, hub_origin=self.server.hub_origin)
            return self._json(code, out)
        if origin not in LOCAL_ORIGINS:
            return self._forbidden()  # open-agent-view etc. are for the local pages only
        if path == "/api/me/avatar":
            body = self._body(MAX_AVATAR_BODY)
            clean, err = validate_avatar(body) if body is not None else (None, "Bad request")
            if err:
                return self._json(400, {"ok": False, "message": err})
            try:
                self.state.save_avatar(clean)
            except OSError:
                return self._json(500, {"ok": False, "message": FAILED})
            return self._json(200, {"ok": True, "avatar": clean})
        local_actions = {
            "/api/open-agent-view": lambda: open_in_terminal(f"cd {shlex.quote(START_DIR)} && claude agents"),
            "/api/test-notification": lambda: macos_notify(APP_NAME, "Notifications are working."),
        }
        if path in local_actions:
            try:
                local_actions[path]()
            except Exception:
                return self._json(500, {"ok": False, "message": FAILED})
            return self._json(200, {})
        self._send(404, "not found", "text/plain")


def make_server(port=PORT, state=None, hub_origin=DEFAULT_HUB_ORIGIN):
    """The local server, bound to 127.0.0.1 only. The caller runs serve_forever()."""
    server = ThreadingHTTPServer((BIND_HOST, port), Handler)
    server.daemon_threads = True
    server.state = state or STATE
    server.action_token = ACTION_TOKEN
    server.hub_origin = hub_origin
    server.allowed_origins = allowed_origins(hub_origin)
    return server
