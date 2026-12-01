"""Virtual Office status-line hook for Claude Code (stdlib only, Python 3.9+).

Claude Code pipes its statusLine JSON to this script. When the JSON carries `rate_limits`
(claude.ai Pro/Max plans), only the plan-usage numbers are written to
<install root>/plan-usage.json for the helper to report. Then the status line the user had
before (saved by install.sh in previous-statusline.json) runs with the same input and its output
is printed unchanged; without one, a short default line is printed.

It must never break or slow Claude Code: everything is caught, it always exits 0, and the
previous command gets at most 2 seconds.
"""
import json
import os
import signal
import subprocess
import sys
import tempfile
import time

PREVIOUS_TIMEOUT = 2
MAX_INPUT = 1024 * 1024


def _root():
    return os.environ.get("RVO_INSTALL_ROOT") or os.path.dirname(os.path.abspath(__file__))


def _pct(v):
    if isinstance(v, bool) or not isinstance(v, (int, float)) or v != v:
        return None
    return float(min(max(v, 0), 100))


def _epoch(v):
    if isinstance(v, bool) or not isinstance(v, (int, float)) or not 0 < v < 4102444800:
        return None
    return int(v)


def plan_from(data):
    """The five plan numbers from the statusLine JSON, or None when it has no rate_limits."""
    limits = data.get("rate_limits") if isinstance(data, dict) else None
    if not isinstance(limits, dict):
        return None
    out = {}
    for key, name in (("five_hour", "fiveHour"), ("seven_day", "sevenDay")):
        win = limits.get(key)
        win = win if isinstance(win, dict) else {}
        out[name + "Pct"] = _pct(win.get("used_percentage"))
        out[name + "ResetsAt"] = _epoch(win.get("resets_at"))
    out["observedAt"] = int(time.time())
    return out


def write_atomic(path, obj):
    """mkstemp (O_EXCL, 0600) in the same folder, then replace: a planted symlink is replaced, never followed."""
    fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path), prefix=".plan-usage.", suffix=".tmp")
    try:
        with os.fdopen(fd, "w") as f:
            json.dump(obj, f)
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise


def previous_command(root):
    try:
        fd = os.open(os.path.join(root, "previous-statusline.json"), os.O_RDONLY | os.O_NOFOLLOW)
        with os.fdopen(fd) as f:
            prev = json.load(f)
    except (OSError, ValueError):
        return None
    cmd = prev.get("command") if isinstance(prev, dict) else None
    if not isinstance(cmd, str) or not cmd.strip() or "rivo_statusline.py" in cmd:
        return None
    return cmd


def run_previous(cmd, raw):
    """Run the user's own status line (through the shell, as Claude Code does) with the same input.
    Its own process group, so a timeout also kills anything it started that holds the pipes open."""
    proc = subprocess.Popen(cmd, shell=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                            stderr=subprocess.DEVNULL, start_new_session=True)
    try:
        out, _ = proc.communicate(raw, timeout=PREVIOUS_TIMEOUT)
        return out
    except subprocess.TimeoutExpired:
        try:
            os.killpg(proc.pid, signal.SIGKILL)
        except OSError:
            pass
        return None


def default_line(data):
    model = data.get("model") if isinstance(data, dict) else None
    name = model.get("display_name") if isinstance(model, dict) else None
    name = name if isinstance(name, str) and name else "Claude"
    return "".join(c for c in name[:40] if c.isprintable()) + " · office ✓\n"


def main():
    raw = b""
    data = None
    try:
        raw = sys.stdin.buffer.read(MAX_INPUT)
        data = json.loads(raw)
    except Exception:
        pass
    root = _root()
    try:
        plan = plan_from(data)
        if plan is not None:
            write_atomic(os.path.join(root, "plan-usage.json"), plan)
    except Exception:
        pass
    out = None
    try:
        cmd = previous_command(root)
        if cmd:
            out = run_previous(cmd, raw)
    except Exception:
        out = None
    try:
        if out is None:
            out = default_line(data).encode("utf-8")
        sys.stdout.buffer.write(out)
        sys.stdout.flush()
    except Exception:
        pass
    return 0


if __name__ == "__main__":
    try:
        main()
    except BaseException:
        pass
    os._exit(0)
