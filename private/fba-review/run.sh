#!/bin/bash
# FreeBoatAdverts daily listing check. Cron: 45 6 * * * /home/web/web/freeboatadverts.com/private/fba-review/run.sh
# 1. export listings needing a check  2. Claude checks them  3. apply (SEO + tidy live with Undo, issues queued)
# Copy of freegunads.co.uk/private/fga-review/run.sh without Search Console or the photo check (not wanted here).
set -u
DIR=/home/web/web/freeboatadverts.com/private/fba-review
STAMP=$(date +%Y%m%d-%H%M)
RUN=$DIR/runs/$STAMP
LOG=$DIR/logs/run.log
export HOME=/home/web PATH=/home/web/.local/bin:/usr/local/bin:/usr/bin:/bin
mkdir -p "$RUN"
exec >>"$LOG" 2>&1
echo "=== $STAMP"

cd /tmp || exit 1
php "$DIR/export.php" "$RUN/input.json" "${1:-40}" || { echo "export failed"; exit 1; }
if ! grep -q '"id"' <(php -r '$d=json_decode(file_get_contents($argv[1]),true); echo $d["listings"] ? "\"id\"" : "";' "$RUN/input.json"); then
  echo "nothing to check"; rm -rf "$RUN"; exit 0
fi

timeout 900 claude -p "Check these listings. Reply with the JSON array only." \
  --system-prompt "$(cat "$DIR/prompt.md")" \
  --model sonnet --tools "" --strict-mcp-config --no-session-persistence \
  --output-format text < "$RUN/input.json" > "$RUN/results.json" || { echo "claude failed (exit $?)"; exit 1; }

php "$DIR/apply.php" "$RUN/results.json"

# keep 30 days of runs
find "$DIR/runs" -mindepth 1 -maxdepth 1 -type d -mtime +30 -exec rm -rf {} +
