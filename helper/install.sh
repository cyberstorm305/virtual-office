#!/bin/bash
# Virtual Office helper installer. Run it from the unzipped virtual-office-helper folder.
# Test hooks: RVO_INSTALL_ROOT, RVO_LAUNCH_DIR, RVO_SKIP_LAUNCHCTL=1, RVO_SKIP_NETCHECK=1,
# RVO_CLAUDE_SETTINGS (Claude Code settings.json path), RVO_SKIP_STATUSLINE=1.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INSTALL_ROOT="${RVO_INSTALL_ROOT:-$HOME/Library/Application Support/RivoOffice}"
LAUNCH_DIR="${RVO_LAUNCH_DIR:-$HOME/Library/LaunchAgents}"
LABEL="com.rivoagency.office-helper"
OLD_LABEL="local.agent-board"
PLIST="$LAUNCH_DIR/$LABEL.plist"
LOG="$HOME/Library/Logs/rivo-office-helper.log"
UID_N="$(id -u)"

die() { echo "$*" >&2; exit 1; }
launchctl_do() { if [ "${RVO_SKIP_LAUNCHCTL:-}" = "1" ]; then return 0; fi; launchctl "$@"; }

# 1. Requirements
PYTHON3="$(command -v python3 || true)"
[ -n "$PYTHON3" ] && "$PYTHON3" -c 1 >/dev/null 2>&1 \
  || die "python3 is missing or doesn't work. Install the Xcode command line tools (run: xcode-select --install), then run this installer again."
curl --help all 2>/dev/null | grep -q fail-with-body \
  || die "Your curl is too old (it lacks --fail-with-body). Update it (for example: brew install curl) and run this installer again."
CLAUDE_BIN="$(command -v claude || true)"
[ -n "$CLAUDE_BIN" ] || die "The claude command was not found on your PATH. Install Claude Code first, check that 'claude' runs in this terminal, then run this installer again."
CLAUDE_DIR="$(dirname "$CLAUDE_BIN")"

[ -f "$HERE/config.json" ] || die "config.json is missing next to install.sh. Download the helper again from the office."
HUB="$("$PYTHON3" -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["hub"].rstrip("/"))' "$HERE/config.json")" \
  || die "config.json is not valid. Download the helper again from the office."

# The helper only works with an https:// office (http:// only for localhost while developing). Check that
# here, before the connect code goes out and the Mac's new key comes back unencrypted over the network.
HUB_ORIGIN="$("$PYTHON3" -I -B -c 'import sys; sys.path.insert(0, sys.argv[1]); import rivo_local; print(rivo_local.hub_origin_of(sys.argv[2]) or "")' "$HERE" "$HUB")" \
  || die "Could not check the office address in config.json. Download the helper again from the office."
if [ -z "$HUB_ORIGIN" ]; then
  die "This office's address is $HUB, which is not encrypted (plain http:// on the network). Connecting would
send your connect code and this Mac's new key in the clear, and the helper only works with an https://
office anyway. Ask whoever runs the office to put it on HTTPS (see \"HTTPS\" in the README) and set
APP_URL to the https:// address, then download the helper again."
fi
case "$HUB_ORIGIN" in https://*) CURL_PROTO="=https" ;; *) CURL_PROTO="=http" ;; esac

# The helper reports with this same Python: check it can reach the office over HTTPS (python.org
# builds ship without CA certificates until "Install Certificates.command" has been run).
if [ "${RVO_SKIP_NETCHECK:-}" != "1" ]; then
  if ! NET_ERR="$("$PYTHON3" -I -c 'import json,sys,urllib.request; urllib.request.urlopen(sys.argv[1]+"/up", timeout=10)' "$HUB" 2>&1 >/dev/null)"; then
    echo "Python couldn't reach $HUB: $(printf '%s\n' "$NET_ERR" | tail -1)" >&2
    case "$NET_ERR" in
      *CERTIFICATE_VERIFY_FAILED*)
        die "This Mac's Python can't check HTTPS certificates. Run: open \"/Applications/Python 3.*/Install Certificates.command\" (or install Python from Homebrew), then run this installer again." ;;
    esac
    echo "Carrying on; the helper will keep retrying once your connection is back." >&2
  fi
fi

# Already connected to this same hub? Then this is an upgrade: keep the token, skip pairing.
# Not when the helper flagged the token as bad (needs-repair), the token is blank, or RVO_REPAIR=1.
KEEP=0
if [ "${RVO_REPAIR:-}" != "1" ] && [ ! -e "$INSTALL_ROOT/needs-repair" ] && [ -f "$INSTALL_ROOT/token" ] \
   && [ -n "$(tr -d '[:space:]' < "$INSTALL_ROOT/token")" ] && [ -f "$INSTALL_ROOT/config.json" ]; then
  OLD_HUB="$("$PYTHON3" -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["hub"].rstrip("/"))' "$INSTALL_ROOT/config.json" 2>/dev/null || true)"
  if [ "$OLD_HUB" = "$HUB" ]; then KEEP=1; fi
fi

# 2. Copy the files (never touches an existing token or parked.json)
mkdir -p "$INSTALL_ROOT" "$LAUNCH_DIR" "$(dirname "$LOG")"
chmod 700 "$INSTALL_ROOT"
if [ "$HERE" != "$INSTALL_ROOT" ]; then
  cp "$HERE/rivo_helper.py" "$HERE/rivo_local.py" "$HERE/rivo_usage.py" "$HERE/rivo_statusline.py" "$INSTALL_ROOT/"
  rm -rf "$INSTALL_ROOT/local"
  cp -R "$HERE/local" "$INSTALL_ROOT/local"
fi

# 3. Connect code
if [ "$KEEP" = "1" ]; then
  echo "Keeping your existing connection (set RVO_REPAIR=1 to connect again)."
else
printf 'Paste your connect code: '
read -r CODE || true
[ -n "$CODE" ] || die "No connect code entered."

# 4. Pair this Mac (the body is built by python, never by string interpolation)
RAW_NAME="$(scutil --get ComputerName 2>/dev/null || hostname)"
# Drop control characters only (keeps a curly apostrophe, "José"); the cleaned name is what we show and send
DEVICE_NAME="$(RAW_NAME="$RAW_NAME" "$PYTHON3" -I -c '
import os, sys
name = os.fsdecode(os.environb.get(b"RAW_NAME", b""))
sys.stdout.buffer.write("".join(c for c in name if c.isprintable() or c == " ").strip().encode("utf-8", "replace"))')"
printf "This Mac connects as '%s'\n" "$DEVICE_NAME"
RC=0
RESPONSE="$(CODE="$CODE" DEVICE_NAME="$DEVICE_NAME" "$PYTHON3" -I -c \
  'import json,os; print(json.dumps({"code": os.environ["CODE"], "device_name": os.environ["DEVICE_NAME"]}))' \
  | curl -sS --proto "$CURL_PROTO" --fail-with-body -X POST -H 'Content-Type: application/json' -H 'Accept: application/json' \
      --data-binary @- "$HUB/api/v1/pair" 2>/dev/null)" || RC=$?

# 5. A refusal (422 and friends) shows the hub's own message
if [ "$RC" -ne 0 ]; then
  MSG="$(printf '%s' "$RESPONSE" | "$PYTHON3" -I -c 'import json,sys; print(json.load(sys.stdin)["message"])' 2>/dev/null || true)"
  if [ -n "$MSG" ]; then die "$MSG"; fi
  die "Could not reach the office to connect this Mac (curl exit $RC). Check your internet connection and try again."
fi
TOKEN="$(printf '%s' "$RESPONSE" | "$PYTHON3" -I -c 'import json,sys; print(json.load(sys.stdin)["token"])' 2>/dev/null || true)"
[ -n "$TOKEN" ] || die "The office sent an unexpected reply. Ask for a new connect code and try again."

# 6. Save the token (mode 600, never printed)
( umask 077; printf '%s' "$TOKEN" > "$INSTALL_ROOT/token" )
chmod 600 "$INSTALL_ROOT/token"
rm -f "$INSTALL_ROOT/needs-repair"
unset TOKEN RESPONSE
fi

# The hub address is saved only once we are connected to it (or already were)
[ "$HERE" = "$INSTALL_ROOT" ] || cp "$HERE/config.json" "$INSTALL_ROOT/config.json"

# 6b. Claude plan usage: put our status-line hook in front of the user's own status line (which it
# still runs and shows). Claude Code only tells a status line the plan usage %. Skip: RVO_SKIP_STATUSLINE=1.
if [ "${RVO_SKIP_STATUSLINE:-}" != "1" ]; then
  CLAUDE_SETTINGS="${RVO_CLAUDE_SETTINGS:-$HOME/.claude/settings.json}"
  "$PYTHON3" -I -c '
import json, os, shlex, shutil, sys, tempfile, time
settings, root, py = sys.argv[1], sys.argv[2], sys.argv[3]
# A dotfiles symlink stays a symlink: read, back up and write the file it points to.
settings = os.path.realpath(settings)
hook = os.path.join(root, "rivo_statusline.py")
command = shlex.quote(py) + " -I " + shlex.quote(hook)
previous = os.path.join(root, "previous-statusline.json")

def write_json(path, obj, mode=0o600):
    fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path), prefix="." + os.path.basename(path) + ".", suffix=".tmp")
    try:
        with os.fdopen(fd, "w") as f:
            json.dump(obj, f, indent=2, ensure_ascii=False)
            f.write("\n")
        os.chmod(tmp, mode)
        os.replace(tmp, path)
    except BaseException:
        os.unlink(tmp)
        raise

undo_file = os.path.join(root, "UNDO-statusline.txt")

def write_undo(backup):
    """UNDO-statusline.txt: line 2 is the exact command that puts the saved status line back (or
    drops ours if there was none) and leaves every other setting alone."""
    undo_py = ("import json,sys; s,p=sys.argv[1:3]; d=json.load(open(s)); o=json.load(open(p)); "
               "d.pop(\"statusLine\",None) if o is None else d.__setitem__(\"statusLine\",o); "
               "f=open(s,\"w\"); json.dump(d,f,indent=2,ensure_ascii=False); f.write(chr(10))")
    undo = " ".join([shlex.quote(py), "-I", "-c", shlex.quote(undo_py), shlex.quote(settings), shlex.quote(previous)])
    lines = ["# To remove the Virtual Office Claude usage hook, run this command in Terminal:", undo]
    if backup:
        lines += ["# Or restore the whole settings file as it was before the install:", "cp " + shlex.quote(backup) + " " + shlex.quote(settings)]
    fd, tmp = tempfile.mkstemp(dir=root, prefix=".UNDO-statusline.", suffix=".tmp")
    with os.fdopen(fd, "w") as f:
        f.write("\n".join(lines) + "\n")
    os.replace(tmp, undo_file)

exists = os.path.exists(settings)
if exists:
    try:
        with open(settings, encoding="utf-8") as f:
            data = json.load(f)
    except (OSError, ValueError) as e:
        print("Claude plan usage: left " + settings + " alone (it is not valid JSON: " + type(e).__name__ + "). Fix it and run the installer again to show plan usage %.")
        sys.exit(0)
    if not isinstance(data, dict):
        print("Claude plan usage: left " + settings + " alone (it is not a JSON object).")
        sys.exit(0)
else:
    data = {}
old = data.get("statusLine")
if isinstance(old, dict) and "rivo_statusline.py" in str(old.get("command", "")):
    if old.get("command") == command:
        if not os.path.exists(undo_file):   # installed before the undo file existed
            write_undo(None)
        print("Claude plan usage: the status-line hook is already in place. To undo, run the command in " + undo_file)
        sys.exit(0)
    data["statusLine"] = dict(old, command=command)   # moved Python or install folder: just repoint it
    note = None
    # Moved install folder: bring the saved status line along so it still shows (and can be restored).
    try:
        old_hook = [t for t in shlex.split(old["command"]) if t.endswith("rivo_statusline.py")][0]
        old_previous = os.path.join(os.path.dirname(old_hook), "previous-statusline.json")
    except (ValueError, IndexError):
        old_previous = None
    if old_previous and old_previous != previous and os.path.isfile(old_previous) and not os.path.exists(previous):
        with open(old_previous, encoding="utf-8") as f:
            write_json(previous, json.load(f))
else:
    write_json(previous, old if isinstance(old, dict) else None)
    new = {"type": "command", "command": command}
    for k in ("padding", "refreshInterval"):
        if isinstance(old, dict) and k in old:
            new[k] = old[k]
    data["statusLine"] = new
    note = "your own status line still shows" if isinstance(old, dict) else "it shows a short status line"
backup = None
if exists:
    backup = settings + ".rivo-backup-" + time.strftime("%Y%m%d-%H%M%S")
    shutil.copy2(settings, backup)
    mode = os.stat(settings).st_mode & 0o777
else:
    os.makedirs(os.path.dirname(settings), mode=0o700, exist_ok=True)
    mode = 0o600
write_json(settings, data, mode)
write_undo(backup)
print("Claude plan usage: added the office status-line hook to " + settings + (" (" + note + ")." if note else "."))
print("  To undo, run the command in " + undo_file)
' "$CLAUDE_SETTINGS" "$INSTALL_ROOT" "$PYTHON3" \
    || echo "Claude plan usage: couldn't update $CLAUDE_SETTINGS; tokens today still show, plan usage % won't." >&2
fi

# 7. Free port 7777: switch off the old agent-board (renamed, never deleted)
OLD_PLIST="$LAUNCH_DIR/$OLD_LABEL.plist"
if [ -f "$OLD_PLIST" ]; then
  launchctl_do bootout "gui/$UID_N/$OLD_LABEL" 2>/dev/null || true
  mv "$OLD_PLIST" "$OLD_PLIST.disabled"
  echo "Switched off the old agent-board (it used the same port). To bring it back:"
  echo "  mv \"$OLD_PLIST.disabled\" \"$OLD_PLIST\" && launchctl bootstrap gui/$UID_N \"$OLD_PLIST\""
fi

# 8. LaunchAgent plist (built with plistlib so paths are escaped properly)
PY="$PYTHON3" SCRIPT="$INSTALL_ROOT/rivo_helper.py" ROOT="$INSTALL_ROOT" LOGFILE="$LOG" CLAUDE_DIR="$CLAUDE_DIR" LABEL="$LABEL" \
  "$PYTHON3" -I -c '
import os, plistlib, sys
e = os.environ
path = []
for p in [e["CLAUDE_DIR"], "/opt/homebrew/bin", "/usr/local/bin", "/usr/bin", "/bin"]:
    if p not in path:
        path.append(p)
plist = {
    "Label": e["LABEL"],
    "ProgramArguments": [e["PY"], e["SCRIPT"]],
    "WorkingDirectory": e["ROOT"],
    "EnvironmentVariables": {"PATH": ":".join(path), "RVO_INSTALL_ROOT": e["ROOT"]},
    "RunAtLoad": True,
    "KeepAlive": True,
    "ThrottleInterval": 10,
    "StandardOutPath": e["LOGFILE"],
    "StandardErrorPath": e["LOGFILE"],
}
with open(sys.argv[1], "wb") as f:
    plistlib.dump(plist, f)
' "$PLIST"

# 9. Start it (an earlier install is stopped first: running this again is an upgrade)
launchctl_do bootout "gui/$UID_N/$LABEL" 2>/dev/null || true
if [ "${RVO_SKIP_LAUNCHCTL:-}" != "1" ]; then
  # bootout returns before the old helper has fully stopped; bootstrapping too soon fails with
  # "already loaded / operation already in progress". Wait (up to ~15 s) until it is really gone.
  for _ in $(seq 1 30); do
    launchctl print "gui/$UID_N/$LABEL" >/dev/null 2>&1 || break
    sleep 0.5
  done
fi
started=0
for attempt in 1 2 3; do
  if launchctl_do bootstrap "gui/$UID_N" "$PLIST" 2>/dev/null; then started=1; break; fi
  # Still registered from a previous run? Restart it in place with the new files instead.
  if launchctl_do kickstart -k "gui/$UID_N/$LABEL" 2>/dev/null; then started=1; break; fi
  [ "${RVO_SKIP_LAUNCHCTL:-}" = "1" ] || sleep 2
done
if [ "$started" != 1 ]; then
  echo "Couldn't start the helper. Run this, then the installer again:"
  echo "  launchctl bootout gui/$UID_N/$LABEL; sleep 3"
  exit 1
fi

echo "Done. The Virtual Office helper is running and starts at login."
echo "Open http://localhost:7777 for your local office. Log: $LOG"
