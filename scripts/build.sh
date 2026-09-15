#!/usr/bin/env bash
# Builds dist/traefik.rolling.update-<version>.txz (Slackware package: tar.xz, root-owned, ./-prefixed entries)
# from source/traefik.rolling.update/, plus its .md5 next to it. Works with GNU and BSD tar.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
NAME="traefik.rolling.update"
VERSION="${1:-$(date -u +%Y.%m.%d)}"
PKG="$NAME-$VERSION"
DIST="$ROOT/dist"

mkdir -p "$DIST"
cd "$ROOT/source/$NAME"
if tar --version 2>/dev/null | grep -q GNU; then
  tar --owner=0 --group=0 -cJf "$DIST/$PKG.txz" .
else
  tar --format ustar --uid 0 --gid 0 -cJf "$DIST/$PKG.txz" .
fi

cd "$DIST"
if command -v md5sum >/dev/null; then
  md5sum "$PKG.txz" > "$PKG.md5"
else
  echo "$(md5 -q "$PKG.txz")  $PKG.txz" > "$PKG.md5"
fi
echo "Built: dist/$PKG.txz md5=$(awk '{print $1}' "$PKG.md5")"
