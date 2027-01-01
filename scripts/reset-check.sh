#!/usr/bin/env bash
# One-off, read-only: why a password reset email didn't arrive. No addresses are printed (public log).
set -euo pipefail
eval "$(sed '/^# ---- Read-only/,$d' scripts/diagnose.sh)"
redact2() { sed -E 's/[A-Za-z0-9._%+=-]+@[A-Za-z0-9.-]+/[email]/g; s/\b[0-9]{1,3}(\.[0-9]{1,3}){3}\b/[ip]/g'; }
KEY=$(uapi Fileman get_file_content -G --data-urlencode "dir=$HOMEDIR/goals-data" --data-urlencode "file=cron_key.txt" | jq -r '.data.content' | tr -d '[:space:]')
echo "::add-mask::$KEY"
F="check-$(openssl rand -hex 12).php"
cleanup() { api2 Fileman fileop -d op=unlink --data-urlencode "sourcefiles=$DOCROOT/goals/$F" >/dev/null; }
trap cleanup EXIT
uapi Fileman save_file_content --data-urlencode "dir=$DOCROOT/goals" --data-urlencode "file=$F" --data-urlencode "content@scripts/check-once.php" >/dev/null
curl -sS --max-time 30 -b humans_21909=1 -w '\nHTTP %{http_code}\n' --data-urlencode "key=$KEY" "https://$SITE_DOMAIN/goals/$F" | redact2 | head -c 4000
cleanup; trap - EXIT
echo "helper after removal: HTTP $(curl -s -o /dev/null -w '%{http_code}' -b humans_21909=1 "https://$SITE_DOMAIN/goals/$F")"
echo "mail log:"
{ SOFT=1 uapi EmailTrack search -G -d success=1 -d defer=1 -d failure=1 -d inprogress=1 --data-urlencode "start_time=$(( $(date +%s) - 100000 ))" \
 | jq -r 'if .status == 1 then (.data[]? | select(((.sender // "") + (.email // "")) | test("markbitton.com")) | "\(((now - ((.sendunixtime // .actionunixtime // 0)|tonumber))/60)|floor) min ago to @\((.recipient // "?") | sub(".*@";"") | .[0:1]) type=\(.type // "?") msg=\((.message // "")[0:160])") else "unavailable" end' | redact2 | tail -25; } || echo "mail log could not be read"
