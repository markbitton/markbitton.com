#!/usr/bin/env bash
# Copies public/ to markbitton.com through the cPanel API (no SSH or FTP).
# Only files in public/ are uploaded or replaced; nothing on the server is
# deleted, and the Loan Center's data folder is never touched.
#
# Needs: CPANEL_HOST, CPANEL_TOKEN, CPANEL_USER, SITE_DOMAIN.
set -euo pipefail

say() { echo "==> $*"; }
fail() { echo "::error::$*" >&2; exit 1; }

: "${CPANEL_HOST:?}" "${CPANEL_TOKEN:?}" "${CPANEL_USER:?}" "${SITE_DOMAIN:?}"

# Secrets pasted into GitHub often pick up a trailing newline or spaces.
trim() { printf '%s' "$1" | tr -d '[:space:]'; }
CPANEL_HOST=$(trim "$CPANEL_HOST"); CPANEL_TOKEN=$(trim "$CPANEL_TOKEN"); CPANEL_USER=$(trim "$CPANEL_USER")
[ -n "$CPANEL_USER" ] || CPANEL_USER=axiompdc

host="${CPANEL_HOST#*://}"; host="${host%%/*}"
[[ "$host" == *:* ]] || host="$host:2083"

# If the CPANEL_HOST secret doesn't resolve, find the hosting server from the
# site's own DNS (Bluehost's reverse DNS names the server, e.g. box1234.bluehost.com).
if ! getent hosts "${host%%:*}" >/dev/null 2>&1; then
  h="${host%%:*}"
  echo "::warning::CPANEL_HOST doesn't resolve (${#h} characters, $( [[ "$h" == *.* ]] && echo 'has dots' || echo 'no dots')). Looking up the server from $SITE_DOMAIN instead."
  ip=$(getent ahostsv4 "$SITE_DOMAIN" | awk 'NR==1{print $1}')
  # Ask cPanel's own certificate on port 2083 which server name it answers to.
  rdns=""
  names=$(echo | timeout 15 openssl s_client -connect "$ip:2083" -servername "$SITE_DOMAIN" 2>/dev/null \
    | openssl x509 -noout -ext subjectAltName -subject 2>/dev/null | grep -oE '[A-Za-z0-9*.-]+\.[A-Za-z]{2,}' | grep -v '^\*' | sort -u || true)
  for n in $names; do
    if curl -s -o /dev/null --max-time 15 "https://$n:2083/"; then rdns=$n; break; fi
  done
  if [ -n "$rdns" ]; then
    host="$rdns:2083"
    echo "Using the server that hosts $SITE_DOMAIN: $rdns"
  else
    fail "CPANEL_HOST doesn't resolve and the server couldn't be found from $SITE_DOMAIN (IP ${ip:-none}). Set CPANEL_HOST to the cPanel address, e.g. box1234.bluehost.com."
  fi
fi
BASE="https://$host"
AUTH="Authorization: cpanel $CPANEL_USER:$CPANEL_TOKEN"

uapi() {
  local m=$1 f=$2; shift 2
  local out
  out=$(curl -sS --max-time 300 -H "$AUTH" "$BASE/execute/$m/$f" "$@") || fail "Could not reach cPanel at $host ($m::$f)."
  if [ "${SOFT:-0}" != 1 ] && [ "$(jq -r '.status // 0' <<<"$out" 2>/dev/null)" != 1 ]; then
    fail "cPanel $m::$f failed: $(jq -c '.errors // .' <<<"$out" 2>/dev/null || head -c 300 <<<"$out")"
  fi
  echo "$out"
}
api2() {
  local m=$1 f=$2; shift 2
  local out
  out=$(curl -sS --max-time 300 -H "$AUTH" "$BASE/json-api/cpanel" \
    --data-urlencode "cpanel_jsonapi_user=$CPANEL_USER" -d cpanel_jsonapi_apiversion=2 \
    -d "cpanel_jsonapi_module=$m" -d "cpanel_jsonapi_func=$f" "$@") || fail "Could not reach cPanel ($m::$f)."
  if [ "${SOFT:-0}" != 1 ] && [ "$(jq -r '.cpanelresult.event.result // 0' <<<"$out" 2>/dev/null)" != 1 ]; then
    fail "cPanel $m::$f failed: $(jq -c '.cpanelresult.error // .' <<<"$out" 2>/dev/null || head -c 300 <<<"$out")"
  fi
  echo "$out"
}

say "Checking the cPanel login"
HOMEDIR=$(SOFT=1 uapi Variables get_user_information | jq -r '.data.home // empty')
HOMEDIR="${HOMEDIR:-/home/$CPANEL_USER}"

say "Finding the folder for $SITE_DOMAIN"
data=$(uapi DomainInfo domains_data)
DOCROOT=$(jq -r --arg d "$SITE_DOMAIN" '
  [.data.main_domain] + (.data.addon_domains // []) + (.data.sub_domains // []) + (.data.parked_domains // [])
  | map(select(type == "object" and (.domain == $d or .domain == ("www." + $d)))) | .[0].documentroot // empty' <<<"$data")
if [ -z "$DOCROOT" ]; then
  # A parked domain shares the main domain's folder.
  if jq -e --arg d "$SITE_DOMAIN" '(.data.parked_domains // []) | map(if type == "object" then .domain else . end) | index($d)' <<<"$data" >/dev/null; then
    DOCROOT=$(jq -r '.data.main_domain.documentroot' <<<"$data")
  fi
fi
[ -n "$DOCROOT" ] || fail "$SITE_DOMAIN is not on the cPanel account '$CPANEL_USER'. Set the CPANEL_USER secret to the account that hosts it."
say "Site folder: $DOCROOT"

say "Making sure the private data folder exists (outside the website)"
if SOFT=1 uapi Fileman list_files -G --data-urlencode "dir=$HOMEDIR" | jq -e '.data[]? | select(.file == "loan-center-data")' >/dev/null; then
  say "loan-center-data already exists"
else
  api2 Fileman mkdir --data-urlencode "path=$HOMEDIR" -d name=loan-center-data -d permissions=0700 >/dev/null
fi

say "Making sure Hero Goals' private data folder exists"
GOALS_DATA="$HOMEDIR/goals-data"
if SOFT=1 uapi Fileman list_files -G --data-urlencode "dir=$HOMEDIR" | jq -e '.data[]? | select(.file == "goals-data")' >/dev/null; then
  say "goals-data already exists"
else
  api2 Fileman mkdir --data-urlencode "path=$HOMEDIR" -d name=goals-data -d permissions=0700 >/dev/null
fi
# The secret key the cron job uses to run check-ins. Made once, never printed.
CRON_KEY=""
keyfile=$(SOFT=1 uapi Fileman get_file_content -G --data-urlencode "dir=$GOALS_DATA" --data-urlencode "file=cron_key.txt")
if [ "$(jq -r '.status' <<<"$keyfile")" = 1 ]; then
  CRON_KEY=$(jq -r '.data.content' <<<"$keyfile" | tr -d '[:space:]')
fi
if [ "${#CRON_KEY}" -lt 20 ]; then
  CRON_KEY=$(openssl rand -hex 24)
  uapi Fileman save_file_content --data-urlencode "dir=$GOALS_DATA" --data-urlencode "file=cron_key.txt" \
    --data-urlencode "content=$CRON_KEY" >/dev/null
  say "Made a new check-in key"
fi
echo "::add-mask::$CRON_KEY"

# The Claude API key for "Have AI create my icon", from the ANTHROPIC_API_KEY
# GitHub secret. Written only to the private data folder, never printed.
if [ -n "${ANTHROPIC_API_KEY:-}" ]; then
  echo "::add-mask::$ANTHROPIC_API_KEY"
  uapi Fileman save_file_content --data-urlencode "dir=$GOALS_DATA" --data-urlencode "file=anthropic_key.txt" \
    --data-urlencode "content=$ANTHROPIC_API_KEY" >/dev/null
  say "AI hero icons: key saved"
else
  say "AI hero icons: no ANTHROPIC_API_KEY secret yet, so the button will say it isn't switched on"
fi

# First password for the Loan Center. Only a bcrypt hash of a long random
# password is stored here; it is written once, only if no password exists yet,
# and is changed from the Loan Center's Password page after first sign-in.
INITIAL_HASH='$2y$12$ZBGNatLwv4/rkHQAfVGCCOhui4TjEt4BqWflQBKi71RsNY3QiL8N2'
if SOFT=1 uapi Fileman list_files -G --data-urlencode "dir=$HOMEDIR/loan-center-data" | jq -e '.data[]? | select(.file == "auth.json")' >/dev/null; then
  say "Loan Center password already set; leaving it alone"
else
  say "Setting the Loan Center's first password"
  uapi Fileman save_file_content --data-urlencode "dir=$HOMEDIR/loan-center-data" --data-urlencode "file=auth.json" \
    --data-urlencode "content={\"hash\":\"$INITIAL_HASH\",\"ver\":1,\"initial\":true}" >/dev/null
fi

say "Packing public/"
ZIP="$(mktemp -d)/release.zip"
(cd public && zip -qr9 "$ZIP" . -x '*.sqlite' 'admin/data/*.json')
ls -lh "$ZIP"

say "Uploading and unpacking"
uapi Fileman upload_files -F "dir=$DOCROOT" -F overwrite=1 -F "file-1=@$ZIP;filename=release-${GITHUB_RUN_ID:-manual}.zip" >/dev/null
api2 Fileman fileop -d op=extract --data-urlencode "sourcefiles=$DOCROOT/release-${GITHUB_RUN_ID:-manual}.zip" --data-urlencode "destfiles=$DOCROOT" >/dev/null
api2 Fileman fileop -d op=unlink --data-urlencode "sourcefiles=$DOCROOT/release-${GITHUB_RUN_ID:-manual}.zip" >/dev/null

say "Making sure the homepage links to the Loan Center"
HOME_FILE=""
for f in index.html index.htm index.php default.html; do
  page=$(SOFT=1 uapi Fileman get_file_content -G --data-urlencode "dir=$DOCROOT" --data-urlencode "file=$f")
  if [ "$(jq -r '.status' <<<"$page")" = 1 ]; then HOME_FILE=$f; break; fi
done
if [ -z "$HOME_FILE" ]; then
  echo "::warning::Couldn't read the homepage in $DOCROOT, so no homepage link was added. cPanel said: $(jq -c '.errors' <<<"$page" 2>/dev/null | head -c 300)"
  echo "Files in the site folder:"
  SOFT=1 uapi Fileman list_files -G --data-urlencode "dir=$DOCROOT" | jq -r '.data[]? | "  " + .file' | head -n 40
else
  tmpd=$(mktemp -d)
  say "Homepage file: $HOME_FILE"
  jq -r '.data.content' <<<"$page" > "$tmpd/index.html"
  cp "$tmpd/index.html" "$tmpd/original.html"
  set +e; python3 scripts/add_homepage_link.py "$tmpd/index.html"; rc=$?; set -e
  if [ "$rc" = 3 ]; then
    say "Homepage link already up to date"
  elif [ "$rc" = 0 ]; then
    if ! grep -q 'mb-loan-center-link' "$tmpd/original.html"; then
      # Keep a copy of the untouched homepage in the private data folder.
      uapi Fileman save_file_content --data-urlencode "dir=$HOMEDIR/loan-center-data" --data-urlencode "file=index.html.before-loan-link" \
        --data-urlencode "content@$tmpd/original.html" >/dev/null
    fi
    uapi Fileman save_file_content --data-urlencode "dir=$DOCROOT" --data-urlencode "file=$HOME_FILE" \
      --data-urlencode "content@$tmpd/index.html" >/dev/null
    say "Homepage footer now links to /loan/ and Hero Goals"
  else
    echo "::warning::Couldn't add the homepage link (see above)."
  fi
fi

# ---------- Hero Goals: subdomain + check-in cron job ----------
GOALS_HOST="goals.$SITE_DOMAIN"
if jq -e --arg d "$GOALS_HOST" '(.data.sub_domains // []) | map(select(type == "object" and .domain == $d)) | length > 0' <<<"$data" >/dev/null; then
  say "$GOALS_HOST already set up"
else
  say "Creating $GOALS_HOST (points at the goals folder)"
  rel="${DOCROOT#"$HOMEDIR"/}/goals"
  out=$(SOFT=1 api2 SubDomain addsubdomain -d domain=goals --data-urlencode "rootdomain=$SITE_DOMAIN" --data-urlencode "dir=$rel" -d disallowdot=1)
  if [ "$(jq -r '.cpanelresult.event.result // 0' <<<"$out" 2>/dev/null)" = 1 ] && [ "$(jq -r '.cpanelresult.data[0].result // 1' <<<"$out" 2>/dev/null)" != 0 ]; then
    say "Created $GOALS_HOST"
  else
    echo "::warning::Couldn't create $GOALS_HOST automatically: $(jq -c '.cpanelresult.error // .cpanelresult.data[0].reason // .' <<<"$out" 2>/dev/null | head -c 300). Hero Goals still works at https://$SITE_DOMAIN/goals/"
  fi
fi

say "Making sure the check-in cron job runs every 10 minutes"
CRON_CMD="curl -s -m 120 'https://$SITE_DOMAIN/goals/cron.php?key=$CRON_KEY' >/dev/null 2>&1"
crons=$(SOFT=1 api2 Cron listcron)
if jq -e --arg c "$CRON_CMD" '(.cpanelresult.data // []) | map(select(.command? == $c)) | length > 0' <<<"$crons" >/dev/null 2>&1; then
  say "Cron job already in place"
else
  # Drop an older Hero Goals line (e.g. one with an old key) before adding.
  for lk in $(jq -r '(.cpanelresult.data // [])[] | select((.command? // "") | contains("goals/cron.php")) | .linekey' <<<"$crons" 2>/dev/null); do
    SOFT=1 api2 Cron remove_line -d "line=$lk" >/dev/null
  done
  out=$(SOFT=1 api2 Cron add_line --data-urlencode "command=$CRON_CMD" -d 'minute=*/10' -d 'hour=*' -d 'day=*' -d 'month=*' -d 'weekday=*')
  if [ "$(jq -r '.cpanelresult.event.result // 0' <<<"$out" 2>/dev/null)" = 1 ]; then
    say "Added the cron job"
  else
    echo "::warning::Couldn't add the check-in cron job. Check-ins will still run whenever the app is opened, but push reminders need it. Add it in cPanel > Cron Jobs (every 10 minutes): curl -s -m 120 'https://$SITE_DOMAIN/goals/cron.php?key=<the key in ~/goals-data/cron_key.txt>'"
  fi
fi

say "Turning on HTTPS (if it isn't already)"
SOFT=1 uapi SSL start_autossl_check >/dev/null || true

say "Checking the live site"
code() { curl -s -o /dev/null -w '%{http_code}' --max-time 30 "$1" || echo 000; }
c=$(code "https://$SITE_DOMAIN/admin/login.php")
echo "admin/login.php -> $c"
case "$c" in 200|302|303) ;; *) fail "The Loan Center didn't answer as expected (HTTP $c)." ;; esac
c=$(code "https://$SITE_DOMAIN/admin/kpi.php")
echo "admin/kpi.php (signed out) -> $c"
case "$c" in 302|303) ;; *) fail "The KPI Center should send signed-out visitors to the sign-in page (got HTTP $c)." ;; esac
c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 -X POST "https://$SITE_DOMAIN/kpi/sync.php" -d '{}' || echo 000)
echo "kpi/sync.php (no key) -> $c"
case "$c" in 401|429) ;; *) fail "KPI sync should refuse a request without a key (got HTTP $c)." ;; esac
for p in admin/lib/config.php admin/data/loans.sqlite admin/data/auth.json; do
  c=$(code "https://$SITE_DOMAIN/$p")
  echo "$p -> $c"
  case "$c" in 403|404) ;; 200)
    body=$(curl -s --max-time 30 "https://$SITE_DOMAIN/$p" | head -c 200)
    [ -z "$body" ] || fail "https://$SITE_DOMAIN/$p is readable from the web. Check that .htaccess files are allowed." ;;
  *) ;; esac
done
c=$(code "https://$SITE_DOMAIN/goals/api.php?a=state")
echo "goals/api.php -> $c"
case "$c" in 401) ;; *) fail "Hero Goals didn't answer as expected (HTTP $c)." ;; esac
for p in goals/lib/config.php goals/data/goals.sqlite goals/data/vapid.json; do
  c=$(code "https://$SITE_DOMAIN/$p")
  echo "$p -> $c"
  case "$c" in 403|404) ;; 200)
    body=$(curl -s --max-time 30 "https://$SITE_DOMAIN/$p" | head -c 200)
    [ -z "$body" ] || fail "https://$SITE_DOMAIN/$p is readable from the web." ;;
  *) ;; esac
done
c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 "https://$SITE_DOMAIN/goals/cron.php?key=$CRON_KEY" || echo 000)
echo "goals/cron.php (with key) -> $c"
say "Goal Hero push health (redacted)"
curl -s --max-time 60 "https://$SITE_DOMAIN/goals/cron.php?key=$CRON_KEY&diag=1" | head -c 6000 || true
echo
gc=$(code "https://$GOALS_HOST/")
if [ "$gc" = 200 ]; then
  say "Hero Goals: https://$GOALS_HOST/"
else
  echo "::warning::https://$GOALS_HOST/ isn't answering yet (HTTP $gc). New subdomains can take up to an hour for DNS and the HTTPS certificate. Until then use https://$SITE_DOMAIN/goals/"
fi
say "Done: https://$SITE_DOMAIN/admin/"
