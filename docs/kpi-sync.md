# KPI Center sync instructions

The KPI Center at **markbitton.com/kpi/** is Mark's private dashboard for all
his businesses. Each business sends its own numbers to it several times a day.
This page is everything a developer (or a Claude session) working on one of
those businesses needs to set that up.

Hand each business its section under [What each business sends](#what-each-business-sends),
plus the shared parts: [How it works](#how-it-works), [The payload](#the-payload)
and [Sending it](#sending-it).

## How it works

1. Mark opens **KPI Center > Connections** (markbitton.com/admin/kpi-sync.php)
   and clicks **Create key** for the business. The key looks like
   `kpi_rentduck_` followed by 40 hex characters and is shown once.
2. The key is stored as a secret named `KPI_SYNC_KEY` wherever that business's
   sync job runs. Never commit it: several of these repos are public.
3. A scheduled job in that business's own project gathers its numbers and
   POSTs them as JSON to `https://markbitton.com/kpi/sync.php` with
   `Authorization: Bearer <key>`.
4. Each sync replaces that business's previous numbers. Until a business
   syncs for the first time, the dashboard shows made-up sample numbers for it,
   with a "sample" tag.

**Schedule:** run the job at least 5 times a day. The suggested times are 6 AM,
10 AM, 2 PM, 6 PM and 10 PM Mountain time. A business that hasn't synced in
8 hours is flagged on the dashboard.

**Business ids:** `rentduck`, `atlas`, `axiom`, `hbc`. Each key only works for
its own business.

## The payload

```json
{
  "business": "rentduck",
  "sources": ["Stripe", "Google Analytics 4"],
  "metrics": [
    {
      "section": "financial",
      "label": "Revenue (30 days)",
      "unit": "usd",
      "agg": "sum",
      "better": "up",
      "key": true,
      "target": 20000,
      "daily": [512.4, 498.0, "... 60 numbers in all, oldest first, ending today"]
    },
    {
      "section": "financial",
      "label": "Paid listings live",
      "unit": "int",
      "agg": "last",
      "value": 468,
      "prev": 441
    }
  ],
  "channels": { "Organic search": 61, "Direct": 18, "Paid": 11, "Referral": 6, "Social": 4 },
  "alerts": [ { "level": "warn", "text": "Stripe payouts paused: card on file expired." } ]
}
```

### Metric fields

| Field | Required | Meaning |
|---|---|---|
| `section` | yes | `financial`, `marketing` or `traffic`. Only web businesses (Rent Duck, Atlas Adventurer, HBC Investor) send `traffic`. |
| `label` | yes | Plain-English name shown on the dashboard, up to 60 characters. Add "(30 days)" to period totals. |
| `unit` | yes | `usd`, `int`, `pct` (send 45.2 for 45.2%), `x` (a ratio such as ROAS 2.9), `min` or `days`. |
| `agg` | yes | How 30 days become one number. Use `sum` for totals (revenue, sign-ups, sessions), `avg` for rates (bounce rate, conversion rate) and `last` for a level at a point in time (listings live, occupancy, email list size). |
| `better` | no | `up` (default) or `down`, for numbers where lower is better, such as costs, bounce rate, vacancies and days on market. The progress report uses this to decide whether a change is a gain or a loss. |
| `key` | no | `true` on the 1 or 2 headline numbers per section. The first key financial metric is the business's headline. |
| `target` | no | The goal for the 30-day value, which shows a progress bar. |
| `daily` | one of these | **Preferred.** 60 daily values, oldest first, ending today: the dashboard compares the last 30 days with the 30 before and draws the trend line. For `last` metrics, send each day's end-of-day level. |
| `value` + `prev` | one of these | If you can't send daily values, send the current 30-day value and the value for the 30 days before. You can also add `series` (up to 60 numbers) for the trend line. |

Send each metric every time, with the same label, even when it's zero.
4 to 8 metrics per section is plenty. The dashboard is meant to stay short.

### Other fields

- `sources`: names of the systems the numbers came from, shown as small tags.
- `channels` (web businesses): share of sessions by traffic source, as
  percentages, up to 8.
- `alerts`: up to 5 short notes for Mark, each with `level` (`warn`, `info`
  or `good`) and `text`. Use these sparingly, for things he should act on.
- `sites` (Axiom Properties only): one row per property, see below.
- `feed` (HBC Investor only): items tied to Mark Bitton or MBREC, see below.
- `dry_run: true`: checks the payload and replies without saving anything.
  Use it while building.

### Replies

| Status | Meaning |
|---|---|
| 200 | Saved, e.g. `{"ok": true, "business": "rentduck", "metrics": 14}` |
| 401 | Missing or wrong key. After 10 bad tries from one IP, sync pauses for that IP for a while (429). |
| 422 | The payload has problems; `errors` lists each one with its path, e.g. `metrics[3].unit: use one of usd, int, pct, x, min, days.` |
| 400 / 405 / 413 | Not JSON, not a POST, or over 2 MB. |

If your host strips the `Authorization` header, send the key as `X-KPI-Key: <key>` instead.

## Sending it

### PHP on a cPanel host (most of the businesses)

Keep the key in a file outside the website folder, e.g. `~/kpi-sync/key.txt`
(chmod 600), or in an environment variable.

```php
<?php
// kpi-sync.php: run from cron, not from the web.
$key = trim(getenv('KPI_SYNC_KEY') ?: file_get_contents(getenv('HOME') . '/kpi-sync/key.txt'));
$payload = [
    'business' => 'rentduck',
    'sources'  => ['Stripe', 'Google Analytics 4'],
    'metrics'  => build_metrics(),   // your code: query the database, Stripe, GA4...
];
$ch = curl_init('https://markbitton.com/kpi/sync.php');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 60,
]);
$out = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($code !== 200) { fwrite(STDERR, "KPI sync failed ($code): $out\n"); exit(1); }
```

cPanel cron (Mountain time, 5 times a day):

```
0 6,10,14,18,22 * * * /usr/local/bin/php $HOME/kpi-sync/kpi-sync.php >> $HOME/kpi-sync/sync.log 2>&1
```

### GitHub Actions (when the numbers come from APIs rather than the site's own database)

```yaml
name: kpi-sync
on:
  schedule:
    - cron: '0 13,17,21,1,5 * * *'   # 6 AM, 10 AM, 2 PM, 6 PM, 10 PM Mountain (UTC-7)
  workflow_dispatch:
jobs:
  sync:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - run: node scripts/kpi-sync.js   # builds payload.json
        env:
          GA4_CREDENTIALS: ${{ secrets.GA4_CREDENTIALS }}
      - run: |
          curl -sS --fail-with-body -X POST https://markbitton.com/kpi/sync.php \
            -H "Authorization: Bearer $KPI_SYNC_KEY" -H 'Content-Type: application/json' \
            --data-binary @payload.json
        env:
          KPI_SYNC_KEY: ${{ secrets.KPI_SYNC_KEY }}
```

Actions logs on a public repo are public: never print the key or raw financial
numbers in a log line.

### Site traffic (Google Analytics 4)

Use the GA4 Data API (`runReport`) with a service account that has Viewer
access on the property. Request `date` as the dimension and `sessions`,
`totalUsers` and `bounceRate` as metrics for the last 60 days, and
`sessionDefaultChannelGroup` with `sessions` for the last 30 days for
`channels`. GA4 returns `bounceRate` as a fraction, so multiply it by 100.

## What each business sends

These are the starting metrics, matching the sample layout Mark approved.
Swap any that don't exist yet for the closest real number, and keep the labels short.
★ means send `"key": true` (leave the ★ out of the label).

### Rent Duck (`rentduck`): rental listing marketplace, web

| Section | Label | unit / agg / better | Where it comes from |
|---|---|---|---|
| financial | Revenue (30 days) ★ | usd / sum / up | Payments (paid listings, Gold and Black Card upgrades), by day |
| financial | Paid listings live | int / last / up | Active paid listings at end of each day |
| financial | Gold / Black Card upgrades | int / sum / up | Upgrades purchased per day |
| financial | AdSense earnings | usd / sum / up | AdSense Management API |
| marketing | Landlord sign-ups ★ | int / sum / up | New landlord or property-manager accounts per day |
| marketing | Renter inquiries sent | int / sum / up | Contact-landlord messages per day |
| marketing | Ad spend | usd / sum / down | Google Ads / Meta Ads |
| marketing | Cost per landlord | usd / avg / down | Ad spend ÷ landlord sign-ups |
| traffic | Sessions ★, Users, Bounce rate (pct / avg / down), Organic search share (pct / avg / up) | | GA4 |

Also send `channels` from GA4.

### Atlas Adventurer (`atlas`): adventure travel club, web

| Section | Label | unit / agg / better | Where it comes from |
|---|---|---|---|
| financial | Commission revenue (30 days) ★ | usd / sum / up | Partner booking commissions, by booking date |
| financial | Trips booked | int / sum / up | Bookings made through the site |
| financial | Outfitter lead fees | usd / sum / up | Fees charged to adventure companies for leads and referrals |
| financial | Avg booking value | usd / avg / up | Booking value ÷ bookings |
| marketing | New members ★ | int / sum / up | Member sign-ups per day |
| marketing | Email list | int / last / up | Email platform subscriber count |
| marketing | Ad spend | usd / sum / down | Ad platforms |
| marketing | Return on ad spend | x / avg / up | Commission revenue ÷ ad spend |
| traffic | Sessions ★, Users, Avg time on site (min / avg / up), Trip planner starts (int / sum / up) | | GA4 (planner starts as a GA4 event) |

Also send `channels` from GA4.

### Axiom Properties (`axiom`): rental portfolio, not web (no traffic section)

| Section | Label | unit / agg / better | Where it comes from |
|---|---|---|---|
| financial | Rent collected (30 days) ★ | usd / sum / up | Property management system, payments by day |
| financial | Net operating income | usd / sum / up | Rent and other income minus operating expenses |
| financial | Occupancy ★ | pct / last / up, target 95 | Occupied units ÷ total units, end of day |
| financial | Delinquent rent | usd / last / down | Past-due balance, end of day |
| marketing | Vacant units | int / last / down | |
| marketing | Leads and inquiries | int / sum / up | Rent Duck and other listing inquiries |
| marketing | Showings | int / sum / up | |
| marketing | Avg days on market | days / avg / down | For units leased in the period |

Plus one `sites` row per property:

```json
"sites": [
  { "name": "Maple Court", "units": 48, "occupancy": 97.9, "rent_30d": 61200, "late_rent": 1250, "open_work_orders": 3 }
]
```

Open work orders can come from the Axiom maintenance site.

### HBC Investor (`hbc`): investor portal (hbcinvestor.com), web

| Section | Label | unit / agg / better | Where it comes from |
|---|---|---|---|
| financial | Capital under management ★ | usd / last / up | Portal database |
| financial | Capital raised (30 days) | usd / sum / up | New contributions by day |
| financial | Distributions paid (30 days) | usd / sum / up | |
| financial | Mark Bitton / MBREC position ★ | usd / last / up | Combined account value for Mark Bitton and MBREC |
| marketing | New investor accounts ★, Investor inquiries, Report email open rate (pct / avg / up), Active investors (int / last / up) | | Portal + email platform |
| traffic | Portal sign-ins ★, Documents viewed, Site sessions, Mobile share (pct / avg) | | Portal logs + GA4 |

**The Mark Bitton / MBREC feed.** HBC also sends `feed`: every portal item tied
to the investor accounts of **Mark Bitton** or **MBREC**, from the last 90 days,
newest first, up to 200. Send the full list each time; it replaces the last one.

```json
"feed": [
  { "at": "2026-12-09T07:00:00-07:00", "type": "distribution", "who": "MBREC",
    "title": "Quarterly distribution posted", "detail": "Fund II · Q4", "amount": 18450 },
  { "at": "2026-12-08T14:00:00-07:00", "type": "document", "who": "Mark Bitton",
    "title": "Capital account statement available", "detail": "Fund I · November" }
]
```

- `who` must be exactly `"Mark Bitton"` or `"MBREC"`. Anything else is rejected,
  so filter to those two accounts on the HBC side.
- `type`: `distribution`, `capital_call`, `document`, `report`, `message`,
  `valuation` or `other`.
- `amount` is optional (dollars). Keep `detail` short, and never include account
  numbers, tax IDs or links that work without signing in.

## Checklist for each business

1. Ask Mark to create the key in KPI Center > Connections, and store it as `KPI_SYNC_KEY`.
2. Build the payload from that business's real sources (the table above).
3. Test with `"dry_run": true` until the reply is `{"ok": true, ...}`.
4. Send for real once, and check the business loses its "sample" tag on the dashboard.
5. Schedule it 5 times a day, and make failures visible (a cron log or a failed Actions run).
