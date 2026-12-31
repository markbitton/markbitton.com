#!/usr/bin/env bash
# One-off: clears the single active Goal Hero sign-in lockout. Prints counts only (public log).
set -euo pipefail
eval "$(sed '/^# ---- Read-only/,$d' scripts/diagnose.sh)"
c=$(SOFT=1 uapi Fileman get_file_content -G --data-urlencode "dir=$HOMEDIR/loan-center-data" --data-urlencode "file=throttle-borrower-login.json" | jq -r '.data.content // empty')
echo "borrower sign-in lockouts: $([ -n "$c" ] && jq '[.ip[]? | select((.until // 0) > now)] | length' <<<"$c" || echo none)"
KEY=$(uapi Fileman get_file_content -G --data-urlencode "dir=$HOMEDIR/goals-data" --data-urlencode "file=cron_key.txt" | jq -r '.data.content' | tr -d '[:space:]')
echo "::add-mask::$KEY"
F="unlock-$(openssl rand -hex 12).php"
cleanup() { api2 Fileman fileop -d op=unlink --data-urlencode "sourcefiles=$DOCROOT/goals/$F" >/dev/null; }
trap cleanup EXIT
uapi Fileman save_file_content --data-urlencode "dir=$DOCROOT/goals" --data-urlencode "file=$F" --data-urlencode "content@scripts/unlock-once.php" >/dev/null
curl -sS --max-time 30 -b humans_21909=1 -w '\nHTTP %{http_code}\n' --data-urlencode "key=$KEY" "https://$SITE_DOMAIN/goals/$F" | head -c 600
cleanup; trap - EXIT
echo "helper after removal: HTTP $(curl -s -o /dev/null -w '%{http_code}' -b humans_21909=1 "https://$SITE_DOMAIN/goals/$F")"
