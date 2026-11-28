#!/usr/bin/env bash
#
# deploy.sh — publish the catalogue to https://hps-courses.vjbe.net
# (Caddy serves /var/www/vjbe.net/html/hps-courses; see hps-courses.caddy).
# deploy itself skips *.sh and dotfiles, so this script stays local.

set -euo pipefail
cd "$(dirname "$0")"

if [[ ! -f data/catalogue.php ]]; then
  echo "Error: data/catalogue.php is missing — run \`php build.php\` first." >&2
  exit 1
fi

# Smoke-test: lint, then render a few views and refuse to ship on any PHP notice.
for f in index.php build.php lib/catalogue.php data/catalogue.php; do
  php -l "$f" >/dev/null
done
for qs in '' 'p=P3&q=history' 'prog=HPHS-2024'; do
  out=$(php -d error_reporting=E_ALL -d display_errors=1 -r "parse_str('$qs', \$_GET); include 'index.php';")
  if grep -qE '(Warning|Notice|Deprecated|Fatal error):' <<<"$out"; then
    grep -E '(Warning|Notice|Deprecated|Fatal error):' <<<"$out" >&2
    echo "Error: index.php?$qs renders with errors — not deploying." >&2
    exit 1
  fi
done

"$HOME/bin/deploy" . hps-courses
