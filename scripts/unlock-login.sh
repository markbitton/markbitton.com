#!/usr/bin/env bash
# One-off, read-only: which sign-in has a recent lockout. Prints counts and ages only (public log).
set -euo pipefail
eval "$(sed '/^say "Finding the folder/,$d' scripts/diagnose.sh)"
D="$HOMEDIR/loan-center-data"
for f in throttle.json throttle-reset.json throttle-borrower.json throttle-borrower-mail.json kpi-throttle.json; do
  c=$(SOFT=1 uapi Fileman get_file_content -G --data-urlencode "dir=$D" --data-urlencode "file=$f" | jq -r '.data.content // empty')
  [ -n "$c" ] || { echo "$f: none"; continue; }
  echo "$f: $(jq -c '{recent: [.ip[]? | select((.last // 0) > now - 7200) | {misses: .n, last_min_ago: ((now - .last)/60|floor), lock_min_left: (((.until // 0) - now)/60|ceil)}], all_locked: ((.all.until // 0) > now), all_misses: .all.n}' <<<"$c")"
done
echo "goals-data files:"; SOFT=1 uapi Fileman list_files -G --data-urlencode "dir=$HOMEDIR/goals-data" | jq -r '.data[]? | "  \(.file | sub("[a-f0-9]{16,}";"[hex]")) changed \((now - (.mtime|tonumber))/60|floor) min ago"'
