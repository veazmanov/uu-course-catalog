#!/usr/bin/env bash
#
# deploy.sh — publish the catalogue to https://hps-courses.vjbe.net
# (Caddy serves /var/www/vjbe.net/html/hps-courses; see hps-courses.caddy).
# deploy itself skips *.sh and dotfiles, so this script stays local.

set -euo pipefail
cd "$(dirname "$0")"

# Smoke-test: lint, then render the page and refuse to ship on any PHP notice.
for f in index.php lib/catalogue.php; do
  php -l "$f" >/dev/null
done
out=$(php -d error_reporting=E_ALL -d display_errors=1 index.php)
if grep -qE '(Warning|Notice|Deprecated|Fatal error):' <<<"$out"; then
  grep -E '(Warning|Notice|Deprecated|Fatal error):' <<<"$out" >&2
  echo "Error: index.php renders with errors — not deploying." >&2
  exit 1
fi

"$HOME/bin/deploy" . hps-courses
