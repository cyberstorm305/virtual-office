#!/bin/bash
# Tests install.sh against stubs in a temp dir. Never touches the real home folder or launchctl.
set -u
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
FAILS=0
ok()   { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; FAILS=$((FAILS + 1)); }
check() { if eval "$2"; then ok "$1"; else fail "$1"; fi; }

# the unzipped package, with the hub's generated config.json
PKG="$TMP/pkg"; mkdir -p "$PKG"
cp "$SRC/install.sh" "$SRC/rivo_helper.py" "$SRC/rivo_local.py" "$SRC/rivo_usage.py" "$SRC/rivo_statusline.py" "$PKG/"
cp -R "$SRC/local" "$PKG/local"
echo '{"hub": "https://hub.example.test"}' > "$PKG/config.json"

# stubs
BIN="$TMP/bin"; mkdir -p "$BIN" "$TMP/home"
cat > "$BIN/curl" <<'STUB'
#!/bin/bash
if [ "$1" = "--help" ]; then
  [ "${STUB_OLD_CURL:-}" = "1" ] || echo "     --fail-with-body  Fail but still output the body"
  exit 0
fi
echo pair >> "$STUB_DIR/curl_calls"
cat > "$STUB_DIR/curl_body"
echo "$@" > "$STUB_DIR/curl_args"
if [ "${STUB_MODE:-}" = "422" ]; then
  echo '{"message":"That code has expired. Ask for a new one."}'
  echo "curl: (22) The requested URL returned error: 422" >&2
  exit 22
fi
echo '{"token":"TOKEN-SECRET-xyz","device_id":1}'
STUB
printf '#!/bin/bash\necho "${STUB_NAME:-Test Mac}"\n' > "$BIN/scutil"
printf '#!/bin/bash\nexit 0\n' > "$BIN/claude"
printf '#!/bin/bash\necho "launchctl was called: $*" >> "$STUB_DIR/launchctl_calls"\n' > "$BIN/launchctl"
chmod +x "$BIN"/*

run() { # name code [env...]  -> sets OUT, RC
  local d="$TMP/$1"; mkdir -p "$d/l"; shift
  local code="$1"; shift
  OUT="$(echo "$code" | env HOME="$TMP/home" PATH="$BIN:$PATH" STUB_DIR="$d" RVO_INSTALL_ROOT="$d/i" RVO_LAUNCH_DIR="$d/l" \
        RVO_CLAUDE_SETTINGS="$d/claude/settings.json" RVO_SKIP_LAUNCHCTL=1 RVO_SKIP_NETCHECK=1 "$@" bash "$PKG/install.sh" 2>&1)"
  RC=$?
}

# --- happy path, with an old agent-board plist present
D="$TMP/happy"; mkdir -p "$D/l"
echo '<plist/>' > "$D/l/local.agent-board.plist"
MARK="$TMP/pwned-marker"
NASTY='RVO-AAAA-BBBB"; $(touch '"$MARK"') \'
run happy "$NASTY"
check "install exits 0" '[ "$RC" -eq 0 ]'
check "token file contents" '[ "$(cat "$D/i/token")" = "TOKEN-SECRET-xyz" ]'
check "token mode 600" '[ "$(stat -f %Lp "$D/i/token" 2>/dev/null || stat -c %a "$D/i/token")" = "600" ]'
check "token never printed" '! echo "$OUT" | grep -q "TOKEN-SECRET"'
PL="$D/l/com.rivoagency.office-helper.plist"
check "plist passes plutil -lint" 'plutil -lint "$PL" >/dev/null'
check "plist label, keepalive, log, throttle" 'grep -q "com.rivoagency.office-helper" "$PL" && grep -q "<key>KeepAlive</key>" "$PL" && grep -q "ThrottleInterval" "$PL" && grep -q "rivo-office-helper.log" "$PL"'
check "plist PATH has claude's folder and homebrew" 'grep -q "$BIN:/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin" "$PL"'
check "plist uses absolute python3 and the install dir" 'grep -q "<string>/.*python3</string>" "$PL" && grep -q "$D/i/rivo_helper.py" "$PL"'
check "helper files copied" '[ -f "$D/i/rivo_helper.py" ] && [ -f "$D/i/rivo_local.py" ] && [ -f "$D/i/local/office3d.html" ] && [ -f "$D/i/config.json" ]'
check "pair body is valid JSON carrying code and device name" \
  'EXPECT="$NASTY" python3 -I -c "import json,os,sys; b=json.load(open(sys.argv[1])); assert b == {\"code\": os.environ[\"EXPECT\"], \"device_name\": \"Test Mac\"}, b" "$D/curl_body"'
check "pair URL comes from config.json" 'grep -q "https://hub.example.test/api/v1/pair" "$D/curl_args"'
check "pair request may only use https" 'grep -q -- "--proto =https" "$D/curl_args"'
check "code never in curl args" '! grep -q "RVO-AAAA" "$D/curl_args"'
check "old agent-board renamed, not deleted" '[ ! -e "$D/l/local.agent-board.plist" ] && [ -f "$D/l/local.agent-board.plist.disabled" ]'
check "restore instructions printed" 'echo "$OUT" | grep -q "local.agent-board.plist.disabled"'
check "launchctl skipped" '[ ! -e "$D/launchctl_calls" ]'
check "code was never executed" '[ ! -e "$MARK" ]'
check "stub home holds only the expected (empty) folders" '[ -z "$(find "$TMP/home" -type f)" ] && [ "$(cd "$TMP/home" && find . -type d | sort | tr "\n" " ")" = ". ./Library ./Library/Logs " ]'

check "usage and status-line files copied" '[ -f "$D/i/rivo_usage.py" ] && [ -f "$D/i/rivo_statusline.py" ]'
check "status line: settings.json created with our hook" 'python3 -I -c "import json,sys; s=json.load(open(sys.argv[1]))[\"statusLine\"]; assert s[\"type\"]==\"command\" and s[\"command\"].endswith(\"-I \" + sys.argv[2]), s" "$D/claude/settings.json" "$D/i/rivo_statusline.py"'
check "status line: no previous status line saved as null" '[ "$(cat "$D/i/previous-statusline.json")" = "null" ]'
check "status line: the hook prints a default line" '[ "$(echo "{\"model\":{\"display_name\":\"Opus\"}}" | sh -c "$(python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[\"statusLine\"][\"command\"])" "$D/claude/settings.json")")" = "Opus · office ✓" ]'

# --- status line: an existing settings.json keeps everything and its own status line
SL="$TMP/statusline"; mkdir -p "$SL/claude"
cat > "$SL/claude/settings.json" <<'JSON'
{"model": "opus", "permissions": {"allow": ["Bash(ls:*)"]}, "env": {"X": "é"},
 "statusLine": {"type": "command", "command": "printf 'my own line'", "padding": 2, "refreshInterval": 5}}
JSON
ORIG="$(cat "$SL/claude/settings.json")"
run statusline 'RVO-AAAA-BBBB'
SETTINGS="$SL/claude/settings.json"
check "status line: other keys preserved" 'python3 -I -c "import json,sys; d=json.load(open(sys.argv[1])); assert d[\"model\"]==\"opus\" and d[\"permissions\"]=={\"allow\":[\"Bash(ls:*)\"]} and d[\"env\"]=={\"X\":\"é\"}, d" "$SETTINGS"'
check "status line: padding and refreshInterval kept" 'python3 -I -c "import json,sys; s=json.load(open(sys.argv[1]))[\"statusLine\"]; assert s[\"padding\"]==2 and s[\"refreshInterval\"]==5 and \"rivo_statusline.py\" in s[\"command\"], s" "$SETTINGS"'
check "status line: backup is the original file" '[ "$(cat "$SL"/claude/settings.json.rivo-backup-*)" = "$ORIG" ]'
check "status line: previous status line saved" 'python3 -I -c "import json,sys; assert json.load(open(sys.argv[1]))[\"command\"]==\"printf '"'"'my own line'"'"'\"" "$SL/i/previous-statusline.json"'
check "status line: says what it did and where the undo command is" 'echo "$OUT" | grep -q "added the office status-line hook" && echo "$OUT" | grep -q "To undo, run the command in $SL/i/UNDO-statusline.txt"'
check "status line: UNDO file names the backup too" 'grep -q "^cp .*settings.json.rivo-backup-" "$SL/i/UNDO-statusline.txt"'
check "status line: the user's own line still shows through the hook" '[ "$(echo "{}" | sh -c "$(python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[\"statusLine\"][\"command\"])" "$SETTINGS")")" = "my own line" ]'
AFTER="$(cat "$SETTINGS")"
run statusline 'ignored'
check "status line: re-install leaves it alone (never wraps itself)" '[ "$(cat "$SETTINGS")" = "$AFTER" ] && echo "$OUT" | grep -q "already in place" && grep -q "my own line" "$SL/i/previous-statusline.json" && [ "$(ls "$SL"/claude/settings.json.rivo-backup-* | wc -l)" -eq 1 ]'

rm "$SL/i/UNDO-statusline.txt"
run statusline 'ignored'
check "already in place: a missing UNDO file is written, settings untouched" '[ -f "$SL/i/UNDO-statusline.txt" ] && [ "$(cat "$SETTINGS")" = "$AFTER" ] && echo "$OUT" | grep -q "To undo, run the command in $SL/i/UNDO-statusline.txt"'

# --- status line: moved install folder repoints the hook and carries the saved status line across
run statusline 'ignored' RVO_INSTALL_ROOT="$SL/moved"
check "moved hook: settings now point at the new folder" 'python3 -I -c "import json,sys; c=json.load(open(sys.argv[1]))[\"statusLine\"][\"command\"]; assert sys.argv[2] in c and c.count(\"rivo_statusline.py\")==1, c" "$SETTINGS" "$SL/moved/rivo_statusline.py"'
check "moved hook: previous status line carried to the new folder" 'grep -q "my own line" "$SL/moved/previous-statusline.json"'
check "moved hook: the user's own line still shows" '[ "$(echo "{}" | sh -c "$(python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[\"statusLine\"][\"command\"])" "$SETTINGS")")" = "my own line" ]'
check "moved hook: padding kept" 'python3 -I -c "import json,sys; assert json.load(open(sys.argv[1]))[\"statusLine\"][\"padding\"]==2" "$SETTINGS"'

# --- status line: the UNDO command puts the user's own status line back and keeps everything else
sh -c "$(sed -n 2p "$SL/moved/UNDO-statusline.txt")"
check "undo: status line restored, other keys kept" 'python3 -I -c "import json,sys; d=json.load(open(sys.argv[1])); assert d[\"statusLine\"]=={\"type\":\"command\",\"command\":\"printf '"'"'my own line'"'"'\",\"padding\":2,\"refreshInterval\":5} and d[\"model\"]==\"opus\" and d[\"env\"]=={\"X\":\"é\"}, d" "$SETTINGS"'
run slnew 'RVO-AAAA-BBBB'
sh -c "$(sed -n 2p "$TMP/slnew/i/UNDO-statusline.txt")"
check "undo with no earlier status line drops ours" 'python3 -I -c "import json,sys; assert \"statusLine\" not in json.load(open(sys.argv[1]))" "$TMP/slnew/claude/settings.json"'

# --- status line: a dotfiles symlink stays a symlink; its target gets the hook
DOT="$TMP/sllink"; mkdir -p "$DOT/claude" "$DOT/dotfiles"
echo '{"model": "opus"}' > "$DOT/dotfiles/settings.json"
ln -s "$DOT/dotfiles/settings.json" "$DOT/claude/settings.json"
run sllink 'RVO-AAAA-BBBB'
check "symlink: settings.json is still a symlink to the dotfiles copy" '[ -L "$DOT/claude/settings.json" ] && [ "$(readlink "$DOT/claude/settings.json")" = "$DOT/dotfiles/settings.json" ]'
check "symlink: the target got the hook and kept its keys" 'python3 -I -c "import json,sys; d=json.load(open(sys.argv[1])); assert d[\"model\"]==\"opus\" and \"rivo_statusline.py\" in d[\"statusLine\"][\"command\"]" "$DOT/dotfiles/settings.json"'
check "symlink: the backup sits next to the target" '[ -f "$(ls "$DOT"/dotfiles/settings.json.rivo-backup-* 2>/dev/null | head -1)" ] && [ -z "$(ls "$DOT/claude" | grep backup)" ]'

# --- status line: skipped, or a broken settings.json left untouched
run slskip 'RVO-AAAA-BBBB' RVO_SKIP_STATUSLINE=1
check "RVO_SKIP_STATUSLINE=1 leaves settings alone" '[ "$RC" -eq 0 ] && [ ! -e "$TMP/slskip/claude/settings.json" ] && [ ! -e "$TMP/slskip/i/previous-statusline.json" ]'
mkdir -p "$TMP/slbad/claude"; echo '{"model": "opus",' > "$TMP/slbad/claude/settings.json"
run slbad 'RVO-AAAA-BBBB'
check "invalid settings.json is left untouched and the install carries on" '[ "$RC" -eq 0 ] && [ "$(cat "$TMP/slbad/claude/settings.json")" = "{\"model\": \"opus\"," ] && echo "$OUT" | grep -q "not valid JSON" && [ -z "$(ls "$TMP/slbad/claude" | grep backup)" ]'

# --- 422
run refused 'RVO-XXXX-YYYY' STUB_MODE=422
check "422 exits 1" '[ "$RC" -eq 1 ]'
check "422 prints the hub message" 'echo "$OUT" | grep -q "That code has expired. Ask for a new one."'
check "422 shows only the hub message (no curl error line)" '! echo "$OUT" | grep -q "curl:"'
check "422 writes no token and no plist" '[ ! -e "$TMP/refused/i/token" ] && [ ! -e "$TMP/refused/l/com.rivoagency.office-helper.plist" ]'

# --- no claude on PATH
mkdir -p "$TMP/noclaude/l"
OUT="$(echo x | env -i HOME="$TMP/home" PATH="/usr/bin:/bin" RVO_INSTALL_ROOT="$TMP/noclaude/i" RVO_LAUNCH_DIR="$TMP/noclaude/l" RVO_SKIP_LAUNCHCTL=1 bash "$PKG/install.sh" 2>&1)"; RC=$?
check "missing claude exits 1 with an explanation" '[ "$RC" -eq 1 ] && echo "$OUT" | grep -qi "claude"'

# --- old curl without --fail-with-body
run oldcurl 'RVO-AAAA-BBBB' STUB_OLD_CURL=1
check "old curl exits 1 with a clear message" '[ "$RC" -eq 1 ] && echo "$OUT" | grep -q "too old"'

# --- re-install keeps the connection
R="$TMP/reinstall"; mkdir -p "$R/l" "$R/i"
echo '<plist/>' > "$R/l/local.agent-board.plist.disabled"
echo "keep me" > "$R/l/local.agent-board.plist.disabled"
run reinstall 'RVO-AAAA-BBBB'
check "first install pairs once" '[ "$RC" -eq 0 ] && [ "$(wc -l < "$R/curl_calls")" -eq 1 ]'
echo '{"s1":"busy"}' > "$R/i/parked.json"
echo stale > "$R/l/com.rivoagency.office-helper.plist"
run reinstall 'ignored-code'
check "re-install exits 0 and says it keeps the connection" '[ "$RC" -eq 0 ] && echo "$OUT" | grep -q "Keeping your existing connection (set RVO_REPAIR=1 to connect again)."'
check "re-install does not pair again" '[ "$(wc -l < "$R/curl_calls")" -eq 1 ]'
check "re-install keeps token and parked.json" '[ "$(cat "$R/i/token")" = "TOKEN-SECRET-xyz" ] && [ "$(cat "$R/i/parked.json")" = "{\"s1\":\"busy\"}" ]'
check "re-install refreshes the plist" 'plutil -lint "$R/l/com.rivoagency.office-helper.plist" >/dev/null && grep -q "rivo_helper.py" "$R/l/com.rivoagency.office-helper.plist"'
check "already-renamed .disabled file untouched" '[ "$(cat "$R/l/local.agent-board.plist.disabled")" = "keep me" ]'
run reinstall 'RVO-NEWW-CODE' RVO_REPAIR=1
check "RVO_REPAIR=1 pairs again" '[ "$RC" -eq 0 ] && [ "$(wc -l < "$R/curl_calls")" -eq 2 ]'
echo "needs-repair" > "$R/i/needs-repair"
run reinstall 'RVO-NEWW-CODE'
check "needs-repair marker forces a re-pair and is removed" '[ "$RC" -eq 0 ] && [ "$(wc -l < "$R/curl_calls")" -eq 3 ] && [ ! -e "$R/i/needs-repair" ]'
printf '  \n' > "$R/i/token"
run reinstall 'RVO-NEWW-CODE'
check "a whitespace-only token forces a re-pair" '[ "$RC" -eq 0 ] && [ "$(wc -l < "$R/curl_calls")" -eq 4 ] && [ "$(cat "$R/i/token")" = "TOKEN-SECRET-xyz" ]'
check "installer says which name this Mac connects as" 'echo "$OUT" | grep -q "This Mac connects as '"'"'Test Mac'"'"'"'
echo '{"hub": "https://other.example.test"}' > "$PKG/config.json"
run reinstall 'RVO-NEWW-CODE'
check "a different hub pairs again" '[ "$RC" -eq 0 ] && [ "$(wc -l < "$R/curl_calls")" -eq 5 ] && grep -q other.example.test "$R/i/config.json"'

# --- a hostile computer name: control characters never reach the terminal or the hub
run hostile 'RVO-AAAA-BBBB' STUB_NAME="$(printf 'Evil\033]0;pwned\007 Mac\r')"
check "hostile name: install still works" '[ "$RC" -eq 0 ]'
check "hostile name: no control characters echoed" '! printf "%s" "$OUT" | LC_ALL=C grep -q "[^[:print:][:space:]]" && ! printf "%s" "$OUT" | LC_ALL=C grep -q "$(printf "\033")"'
check "hostile name: cleaned name sent to the hub" 'python3 -I -c "import json,sys; assert json.load(open(sys.argv[1]))[\"device_name\"] == \"Evil]0;pwned Mac\"" "$TMP/hostile/curl_body"'

# --- Unicode names survive; hostile shell syntax stays data
run unicode 'RVO-AAAA-BBBB' STUB_NAME="Matt’s MacBook Pro José"
check "unicode name: sent intact" 'python3 -I -c "import json,sys; assert json.load(open(sys.argv[1]))[\"device_name\"] == \"Matt’s MacBook Pro José\"" "$TMP/unicode/curl_body"'
check "unicode name: echoed intact" 'echo "$OUT" | grep -q "This Mac connects as '"'"'Matt’s MacBook Pro José'"'"'"'
MARK2="$TMP/pwned2"
NASTY2='x'"'"'" $(touch '"$MARK2"') `touch '"$MARK2"'` $HOME'
run shellname 'RVO-AAAA-BBBB' STUB_NAME="$NASTY2"
check "shell-syntax name: not executed, sent verbatim" '[ ! -e "$MARK2" ] && python3 -I -c "import json,sys; assert json.load(open(sys.argv[1]))[\"device_name\"].endswith(\"\$HOME\")" "$TMP/shellname/curl_body"'

# --- Re-install while the old helper is still shutting down: macOS refuses the first bootstrap
BUSY="$TMP/busybin"; mkdir -p "$BUSY"
cat > "$BUSY/launchctl" <<'STUB'
#!/bin/bash
echo "$*" >> "$STUB_DIR/launchctl_calls"
n() { local f="$STUB_DIR/n_$1"; local v=$(( $(cat "$f" 2>/dev/null || echo 0) + 1 )); echo "$v" > "$f"; echo "$v"; }
case "$1" in
  print)     [ "$(n print)" -le 2 ] && exit 0 || exit 113 ;;   # still registered for two checks, then gone
  bootstrap) [ "$(n bootstrap)" -le 1 ] && { echo "Bootstrap failed: 37: Operation already in progress" >&2; exit 37; } || exit 0 ;;
  *)         exit 0 ;;
esac
STUB
chmod +x "$BUSY/launchctl"
run busy 'RVO-AAAA-BBBB' RVO_SKIP_LAUNCHCTL= PATH="$BUSY:$BIN:$PATH"
check "busy relaunch: install succeeds after a refused bootstrap" '[ "$RC" -eq 0 ]'
check "busy relaunch: waited for the old helper, then bootstrapped again" '[ "$(grep -c "^print " "$TMP/busy/launchctl_calls")" -ge 3 ] && [ "$(grep -c "^bootstrap " "$TMP/busy/launchctl_calls")" -ge 2 ] || grep -q "^kickstart " "$TMP/busy/launchctl_calls"'

# --- Python HTTPS check (stub python3: the urlopen probe is faked, everything else runs for real)
NET="$TMP/netbin"; mkdir -p "$NET"
REAL_PY="$(command -v python3)"
cat > "$NET/python3" <<STUB
#!/bin/bash
case "\$3" in
  *urlopen*)
    echo "\$4" >> "\$STUB_DIR/netcheck_calls"
    case "\$STUB_NET" in
      cert) echo "urllib.error.URLError: <urlopen error [SSL: CERTIFICATE_VERIFY_FAILED] certificate verify failed: unable to get local issuer certificate (_ssl.c:1000)>" >&2; exit 1 ;;
      down) echo "urllib.error.URLError: <urlopen error [Errno 8] nodename nor servname provided, or not known>" >&2; exit 1 ;;
      *)    exit 0 ;;
    esac ;;
esac
exec "$REAL_PY" "\$@"
STUB
chmod +x "$NET/python3"
run netok 'RVO-AAAA-BBBB' RVO_SKIP_NETCHECK= STUB_NET=ok PATH="$NET:$BIN:$PATH"
check "netcheck: probes the hub's /up with the installer's python, then installs" '[ "$RC" -eq 0 ] && [ "$(cat "$TMP/netok/netcheck_calls")" = "https://other.example.test" ]'
run netcert 'RVO-AAAA-BBBB' RVO_SKIP_NETCHECK= STUB_NET=cert PATH="$NET:$BIN:$PATH"
check "netcheck: missing CA certificates exit 1 before pairing" '[ "$RC" -eq 1 ] && [ ! -e "$TMP/netcert/curl_calls" ] && [ ! -e "$TMP/netcert/i/token" ]'
check "netcheck: prints the reason and the Install Certificates fix" 'echo "$OUT" | grep -q "CERTIFICATE_VERIFY_FAILED" && echo "$OUT" | grep -qF "Run: open \"/Applications/Python 3.*/Install Certificates.command\" (or install Python from Homebrew)"'
run netdown 'RVO-AAAA-BBBB' RVO_SKIP_NETCHECK= STUB_NET=down PATH="$NET:$BIN:$PATH"
check "netcheck: other failures print the reason and carry on" '[ "$RC" -eq 0 ] && echo "$OUT" | grep -q "nodename nor servname" && [ -f "$TMP/netdown/i/token" ]'

# --- a plain-http hub on the network: refused before the connect code or a token crosses it in clear
for HUB_URL in "http://192.168.1.20:8080" "http://office.example.test" "HTTP://Office.Example.Test/"; do
  echo "{\"hub\": \"$HUB_URL\"}" > "$PKG/config.json"
  run plainhttp 'RVO-AAAA-BBBB' RVO_SKIP_NETCHECK= STUB_NET=ok PATH="$NET:$BIN:$PATH"
  check "plain-http hub $HUB_URL: refused before pairing or the network check" '[ "$RC" -eq 1 ] && [ ! -e "$TMP/plainhttp/curl_calls" ] && [ ! -e "$TMP/plainhttp/netcheck_calls" ] && [ ! -e "$TMP/plainhttp/i/token" ]'
  check "plain-http hub $HUB_URL: says why and what to do" 'echo "$OUT" | grep -q "not encrypted" && echo "$OUT" | grep -q "https://"'
done
for HUB_URL in "http://localhost:8080" "http://127.0.0.1:8080"; do
  echo "{\"hub\": \"$HUB_URL\"}" > "$PKG/config.json"
  run "localhttp-${HUB_URL##*/}" 'RVO-AAAA-BBBB'
  check "local http hub $HUB_URL: installs over http" '[ "$RC" -eq 0 ] && grep -q -- "--proto =http " "$TMP/localhttp-${HUB_URL##*/}/curl_args"'
done

[ "$FAILS" -eq 0 ] && echo "all passed" || { echo "$FAILS failed"; exit 1; }
