#!/bin/bash
# BSGUSS fingerprint matcher for macOS: builds the SourceAFIS matcher service and runs it in the background
# on http://127.0.0.1:8200, then points the backend at it and loads the fingerprints already saved.
#
#   ./install-mac.sh                 build, install, start, update ../../.env and load saved fingerprints
#   ./install-mac.sh --port 8200
#   ./install-mac.sh --no-env        do not touch the backend's .env (print the settings instead)
#   ./install-mac.sh --no-sync       do not load the saved fingerprints now (run php artisan bsguss:sync-fingerprints later)
#
# Installs into ~/.bsguss-matcher and a LaunchAgent (ng.bsguss.matcher) that starts it at login.
# Needs Homebrew; installs Java (openjdk) and Maven with it only if they are missing. Remove with ./uninstall-mac.sh.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
BACKEND="$(cd "$HERE/../.." && pwd)"
PREFIX="$HOME/.bsguss-matcher"
LABEL="ng.bsguss.matcher"
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
PORT=8200
TOUCH_ENV=1
SYNC=1

while [[ $# -gt 0 ]]; do
  case "$1" in
    --port) PORT="$2"; shift 2 ;;
    --no-env) TOUCH_ENV=0; shift ;;
    --no-sync) SYNC=0; shift ;;
    *) echo "Unknown option $1"; exit 1 ;;
  esac
done

step() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
die() { printf '\n\033[1;31mError: %s\033[0m\n' "$*" >&2; exit 1; }

[[ "$(uname)" == "Darwin" ]] || die "This installer is for macOS. On a Linux or Windows server, see README.md (java -jar)."
[[ $EUID -ne 0 ]] || die "Run this as yourself, not with sudo: the matcher runs in your login session. If you already ran it with sudo, just run it again without sudo; it fixes the files sudo left behind (it may ask for your password once)."

# A previous run with sudo may have left root-owned files behind; take them back.
ROOTOWNED=()
for p in "$PREFIX" "$HERE/target" "$PLIST"; do
  [[ -e "$p" ]] && [[ -n "$(find "$p" -user 0 -print -quit 2>/dev/null)" ]] && ROOTOWNED+=("$p")
done
if [[ ${#ROOTOWNED[@]} -gt 0 ]]; then
  step "Taking back files left by an earlier run with sudo (your password may be asked)"
  sudo chown -R "$(id -un)" "${ROOTOWNED[@]}"
fi
command -v brew >/dev/null || die "Homebrew is needed. Install it from https://brew.sh, then run this again."

# Install only what is missing, and leave every other Homebrew package exactly as it is.
export HOMEBREW_NO_AUTO_UPDATE=1 HOMEBREW_NO_INSTALLED_DEPENDENTS_CHECK=1 HOMEBREW_NO_INSTALL_UPGRADE=1 HOMEBREW_NO_ENV_HINTS=1

java_major() { "$1" -version 2>&1 | awk -F\" '/version/ {split($2, v, "."); print (v[1] == "1" ? v[2] : v[1]); exit}'; }
JAVA=""
for c in "${JAVA_HOME:-/nonexistent}/bin/java" "$(brew --prefix openjdk 2>/dev/null)/bin/java" "$(/usr/libexec/java_home 2>/dev/null)/bin/java"; do
  if [[ -x "$c" ]] && [[ "$(java_major "$c" 2>/dev/null || echo 0)" -ge 17 ]]; then JAVA="$c"; break; fi
done
MISSING=()
[[ -n "$JAVA" ]] || MISSING+=(openjdk)
command -v mvn >/dev/null || MISSING+=(maven)
if [[ ${#MISSING[@]} -gt 0 ]]; then
  step "Installing ${MISSING[*]} with Homebrew"
  brew install "${MISSING[@]}"
else
  step "Java and Maven already installed"
fi
[[ -n "$JAVA" ]] || JAVA="$(brew --prefix openjdk)/bin/java"
[[ -x "$JAVA" ]] || die "Java 17 or newer was not found after installing openjdk."
export JAVA_HOME="$(cd "$(dirname "$JAVA")/.." && pwd)"
echo "Java: $JAVA ($(java_major "$JAVA"))"

step "Building the matcher (downloads SourceAFIS the first time)"
(cd "$HERE" && mvn -q -B package -DskipTests) || die "The build failed. Check your internet connection and run this again."
mkdir -p "$PREFIX/data"
cp "$HERE/target/fingerprint-matcher.jar" "$PREFIX/fingerprint-matcher.jar"

# A token so only the backend can use the matcher. Kept across reinstalls.
if [[ ! -s "$PREFIX/token" ]]; then
  LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c 40 > "$PREFIX/token"
  chmod 600 "$PREFIX/token"
fi
TOKEN="$(cat "$PREFIX/token")"

step "Starting the matcher on port $PORT"
mkdir -p "$(dirname "$PLIST")"
cat > "$PLIST" <<PL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>$LABEL</string>
  <key>ProgramArguments</key>
  <array><string>$JAVA</string><string>-Xmx1g</string><string>-jar</string><string>$PREFIX/fingerprint-matcher.jar</string></array>
  <key>EnvironmentVariables</key>
  <dict>
    <key>MATCHER_HOST</key><string>127.0.0.1</string>
    <key>MATCHER_PORT</key><string>$PORT</string>
    <key>MATCHER_DATA</key><string>$PREFIX/data</string>
    <key>MATCHER_TOKEN</key><string>$TOKEN</string>
    <key>MATCHER_DPI</key><string>500</string>
  </dict>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>StandardOutPath</key><string>$PREFIX/matcher.log</string>
  <key>StandardErrorPath</key><string>$PREFIX/matcher.log</string>
</dict>
</plist>
PL
chmod 600 "$PLIST"
DOMAIN="gui/$(id -u)"
# Stop the old copy and wait until macOS has really unloaded it: starting again too soon fails with
# "Bootstrap failed: 5: Input/output error".
launchctl bootout "$DOMAIN/$LABEL" 2>/dev/null || true
for _ in $(seq 1 20); do
  launchctl print "$DOMAIN/$LABEL" >/dev/null 2>&1 || break
  sleep 0.5
done
: > "$PREFIX/matcher.log"
launchctl enable "$DOMAIN/$LABEL" 2>/dev/null || true
STARTED=0
for attempt in 1 2 3 4 5; do
  if launchctl bootstrap "$DOMAIN" "$PLIST" 2>/dev/null; then STARTED=1; break; fi
  if launchctl print "$DOMAIN/$LABEL" >/dev/null 2>&1; then STARTED=1; launchctl kickstart -k "$DOMAIN/$LABEL" 2>/dev/null || true; break; fi
  sleep 2
done
if [[ $STARTED == 0 ]]; then
  # Last resort: the older launchctl commands.
  launchctl unload "$PLIST" 2>/dev/null || true
  launchctl load -w "$PLIST" || die "macOS would not start the matcher (launchctl). Try logging out and back in, then run this again."
fi
OK=0
for _ in $(seq 1 30); do
  if curl -fsS "http://127.0.0.1:$PORT/health" 2>/dev/null; then OK=1; break; fi
  sleep 1
done
echo
[[ $OK == 1 ]] || { tail -20 "$PREFIX/matcher.log"; die "The matcher did not start. The log is above (and in $PREFIX/matcher.log)."; }

SETTINGS="FINGERPRINT_DRIVER=http
FINGERPRINT_SERVICE_URL=http://127.0.0.1:$PORT
FINGERPRINT_SERVICE_TOKEN=$TOKEN"

if [[ $TOUCH_ENV == 1 && -f "$BACKEND/.env" ]]; then
  step "Pointing the backend at the matcher ($BACKEND/.env)"
  cp "$BACKEND/.env" "$BACKEND/.env.before-matcher"
  while IFS='=' read -r k v; do
    if grep -q "^$k=" "$BACKEND/.env"; then
      /usr/bin/sed -i '' "s|^$k=.*|$k=$v|" "$BACKEND/.env"
    else
      printf '%s=%s\n' "$k" "$v" >> "$BACKEND/.env"
    fi
  done <<< "$SETTINGS"
  echo "Updated FINGERPRINT_DRIVER, FINGERPRINT_SERVICE_URL and FINGERPRINT_SERVICE_TOKEN (previous file: .env.before-matcher)."
  (cd "$BACKEND" && php artisan config:clear >/dev/null 2>&1 || true)
else
  step "Add these to the backend's .env"
  echo "$SETTINGS"
  SYNC=0
fi

if [[ $SYNC == 1 ]]; then
  step "Loading the fingerprints already saved"
  (cd "$BACKEND" && php artisan bsguss:sync-fingerprints) || echo "Could not load them now (is the database running?). Run later:  php artisan bsguss:sync-fingerprints"
fi

step "Done"
echo "The matcher runs in the background and starts again at login. Log: $PREFIX/matcher.log"
echo "Restart the backend (php artisan serve / bsguss:serve) so it picks up the new settings."
