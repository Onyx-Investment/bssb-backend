#!/bin/bash
# Removes the BSGUSS fingerprint matcher (LaunchAgent and ~/.bsguss-matcher). Homebrew packages are left in place.
#   ./uninstall-mac.sh            keeps the saved fingerprint data (~/.bsguss-matcher/data)
#   ./uninstall-mac.sh --purge    removes it too (it can be rebuilt with php artisan bsguss:sync-fingerprints)
LABEL="ng.bsguss.matcher"
launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null || true
rm -f "$HOME/Library/LaunchAgents/$LABEL.plist"
if [[ "${1:-}" == "--purge" ]]; then
  rm -rf "$HOME/.bsguss-matcher"
  echo "Fingerprint matcher and its data removed."
else
  find "$HOME/.bsguss-matcher" -mindepth 1 -maxdepth 1 ! -name data -exec rm -rf {} + 2>/dev/null
  echo "Fingerprint matcher removed. Its data is kept in ~/.bsguss-matcher/data (use --purge to remove it)."
fi
echo "Set FINGERPRINT_DRIVER=null in the backend's .env to stop using it."
