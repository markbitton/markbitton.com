#!/usr/bin/env bash
# One-off: clears the single active borrower sign-in lockout. Prints counts only (public log).
set -euo pipefail
eval "$(sed '/^say "Finding the folder/,$d' scripts/diagnose.sh)"
D="$HOMEDIR/loan-center-data"
read_t() { uapi Fileman get_file_content -G --data-urlencode "dir=$D" --data-urlencode "file=throttle-borrower-login.json" | jq -r '.data.content'; }
count() { jq '[.ip[]? | select((.until // 0) > now)] | length' <<<"$1"; }
t=$(read_t)
n=$(count "$t")
echo "Active address lockouts: $n; site-wide lockout: $(jq '(.all.until // 0) > now' <<<"$t")"
echo "last miss $(jq "[.ip[]? | select((.until // 0) > now) | ((now - .last)/60|floor)]" -c <<<"$t") min ago"
[ "$n" = 1 ] || { echo "Not exactly one lockout, so nothing was changed."; exit 1; }
new=$(jq -c '.ip |= with_entries(select((.value.until // 0) <= now))' <<<"$t")
uapi Fileman save_file_content --data-urlencode "dir=$D" --data-urlencode "file=throttle-borrower-login.json" --data-urlencode "content=$new" >/dev/null
echo "Active address lockouts now: $(count "$(read_t)")"
