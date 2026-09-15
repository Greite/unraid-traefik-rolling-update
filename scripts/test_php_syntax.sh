#!/usr/bin/env bash
# php -l on every PHP file, and on the PHP part of every .page file (header lines, a --- separator, then PHP/HTML).
# Unraid evaluates pages with short open tags enabled; CI's php may not, so `<?` / `<?if` become `<?php` first.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$ROOT/source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update"

php -l "$SRC/include/rolling.php" >/dev/null
php -l "$SRC/scripts/rolling_update" >/dev/null

for f in "$SRC"/*.page; do
  tmp="$(mktemp)"
  awk 'found{print} /^---$/{found=1}' "$f" | sed -E 's/^<\?(if|endif|else|foreach|end)/<?php \1/; s/^<\?$/<?php/' > "$tmp"
  php -l "$tmp" >/dev/null || { echo "PHP syntax error in $f" >&2; rm -f "$tmp"; exit 1; }
  rm -f "$tmp"
done
echo "PHP syntax OK"
