#!/usr/bin/env bash
# Builds the package with a fixed test version and asserts its contents.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
NAME="traefik.rolling.update"
PLGVER="0000.00.00"
PKG="$NAME-$PLGVER"

fail() { echo "FAIL: $1" >&2; exit 1; }

bash "$ROOT/scripts/build.sh" "$PLGVER"
TXZ="$ROOT/dist/$PKG.txz"
[ -f "$TXZ" ] || fail "missing $TXZ"
[ -f "$ROOT/dist/$PKG.md5" ] || fail "missing $PKG.md5"

LIST="$(tar -tf "$TXZ")"
# Every file of the source tree must be in the package, ./-prefixed (Slackware layout)
for f in $(cd "$ROOT/source/$NAME" && find usr -type f); do
  echo "$LIST" | grep -q "^\./$f\$" || fail "source file missing from package: $f"
done
echo "$LIST" | grep -q "^\./usr/local/emhttp/plugins/$NAME/scripts/rolling_update\$" || fail "script missing"

cd "$ROOT/dist"
if command -v md5sum >/dev/null; then
  md5sum -c "$PKG.md5" >/dev/null || fail "md5 mismatch"
else
  [ "$(awk '{print $1}' "$PKG.md5")" = "$(md5 -q "$PKG.txz")" ] || fail "md5 mismatch"
fi
echo "OK: package contents verified"
