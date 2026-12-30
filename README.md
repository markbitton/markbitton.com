# markbitton.com

Code for markbitton.com that is deployed from GitHub. Every push to `main` is tested and copied to the site through the cPanel API by the **deploy** GitHub Action (no SSH, FTP or local computer needed).

Today this repo holds:

- `public/admin/`: the **Loan Center**, a private, password-protected loan tracker at https://markbitton.com/admin/
- `public/loan/`: the read-only **borrower view**, opened with a private link per loan
- `public/goals/`: **Hero Goals**, a private goal tracker you can install on your phone, at https://goals.markbitton.com/ (also https://markbitton.com/goals/)

The rest of the site (index.html, css, js, contact.php) is still managed by hand on the server. The deploy only adds or replaces the files in `public/`; it never deletes anything on the server.

## Secrets (Settings → Secrets and variables → Actions)

| Secret | Value |
| --- | --- |
| `CPANEL_HOST` | cPanel address, e.g. `box1234.bluehost.com:2083` |
| `CPANEL_TOKEN` | cPanel → Security → Manage API Tokens |
| `CPANEL_USER` | cPanel username (defaults to `axiompdc` if not set) |

Until `CPANEL_HOST` and `CPANEL_TOKEN` are set, the action only runs the tests.

## First sign-in

The first deploy writes a starting password (only its bcrypt hash is in this repo; the password itself was given to Larry privately). Sign in at https://markbitton.com/admin/ and change it on the **Password** page; the Loan Center reminds you until you do. Deploys never overwrite an existing password.

Forgot the password? Delete `auth.json` from `~/loan-center-data` in cPanel File Manager and re-run the deploy action; the starting password comes back.

## Admins

The owner (Mark) manages admins on the **Admins** page: invite by name and email (they get a one-time link, valid 7 days, to set a password), resend an invite or send a reset link, or remove someone (signs them out everywhere). Admins sign in with email and password and can use **Forgot your password?** Emails come from `loans@markbitton.com` (set in `public/admin/lib/config.php`). Every invite or reset also shows the link on screen in case an email doesn't arrive.

## Lenders

Any admin can invite other lenders on the **Lenders** page. A lender signs in at the same address but gets a private book: only their own loans, borrowers, notes and export. They can't open admins' loans, other lenders' loans, the KPI Center or settings, and admins can view a lender's loans, notes and export. To fix something, an admin clicks **Open as them** (`as.php`): they see that lender's account and can change it, with a bar on every page to go back. They can't change the lender's login or sign a note as them, and entries they add are marked with their name. Lenders are told admins can view and help fix their loans. Borrower pages, emails and notes carry the lender's own name. Removing a lender signs them out and keeps their loans; inviting the same email again restores them. In code, `loans.lender_id` is the owner of a loan (NULL = the admins' shared book) and every admin page must go through `load_loan()`, `book_where()` or `view_where()`; `tests/lenders_test.php` checks the separation.

## Where the data lives

`~/loan-center-data/loans.sqlite` in the cPanel home folder, outside every website (the deploy creates the folder). Deploys never touch it. Back it up by downloading that file, or use **Export CSV** in the Loan Center.

## Interest

Default is **simple interest, Actual/365**. Each loan can use Actual/360, 30/360 or compound daily, and an optional higher default rate after maturity. Payments go to fees, then accrued interest, then principal.

## Payment terms

Each loan can have no set payments (all due at maturity), interest-only payments, or amortized payments, monthly through yearly, biweekly or weekly. An amortization longer than the term makes a balloon; an amortized loan can start interest-only; the payment can be set by hand. The equal payment is worked out with the loan's own day count so the balance reaches zero (30/360 matches a mortgage calculator, and new amortized loans default to it). Loans also carry points and closing fees (withheld or paid at closing; neither changes the balance), a late charge with a grace period, a prepayment charge (percent, step-down, months of interest, or minimum interest) and an exit fee.

The loan page shows the schedule: past due dates with what was paid, then upcoming payments from the real balance. Payments cover the oldest unpaid installment first; **Extra principal** goes straight to principal and doesn't count as a payment. Late charges are offered, never added automatically. Recording a payoff adds the prepayment charge and exit fee; a smaller payoff waives them. The code is `public/admin/lib/schedule.php`, checked by `tests/schedule_test.php`.

## Borrower view

On a loan's page, type the borrower's email and click **Email invite to borrower**: they get their private link and access code by email (replies go to the admin who sent it).

The homepage footer links to **Loan Center** (`/loan/`), where a borrower types their access code (or Larry follows "Sign in here" to `/admin/`). On a loan's page, **Create borrower link** makes a private, unguessable link (`/loan/?k=…`) and a short access code showing that loan's balance, payoff (today or a future date) and payment history. It never shows your notes or contact info, and can't change anything. **Turn off link** or **Make a new link** stops the old link and code working immediately. The deploy adds the footer link to the live `index.html` once and keeps the original in `~/loan-center-data/index.html.before-loan-link`.

## Promissory notes

Each loan page has a **Create a Promissory note** button. It opens a draft filled
from the loan's terms; edit the fields or the text, then **Send to borrower for
signature**. That locks the text with a SHA-256 fingerprint and emails the
borrower a private signing link (`/loan/sign.php?t=...`). The borrower agrees to
sign electronically, types their name and can draw a signature. The lender signs
on the note page only if "Lender also signs" is checked (off by default, since only the borrower must sign a note; on by default for amended notes). When everyone has signed, both get an email, and the note
shows a signature certificate (times, IP addresses, fingerprint) and can be
printed or saved as PDF. Voiding a note cancels its signing links.

The note's principal is the original amount plus every "Additional advance"
recorded on the loan, listed in a Schedule of Advances, and it can allow future
advances (optionally capped). If money is advanced after a note is signed, the
note page offers **Create amended note with all advances**: an Amended and
Restated note that replaces the old one once everyone signs it.

The template is a starting point, not legal advice. Have an attorney review it.

## Security

- Server-side login, bcrypt-hashed password, HTTP-only/Secure/SameSite=Strict session cookie scoped to `/admin/`, 4-hour idle sign-out.
- 5 wrong passwords lock that address out for 15 minutes; 25 in an hour lock all logins for 15 minutes. Bad borrower links are rate-limited too.
- CSRF tokens on every form, parameterized SQL, noindex and no-cache headers, `.htaccess` denies on `lib/` and `data/`.
- After each deploy the action checks that the Loan Center answers and that its private files are not readable from the web.

## Tests

`php tests/interest_test.php` checks the interest math (day counts, compounding, default rate, payment allocation, payoff).

## Hero Goals

A personal goal tracker (installable phone app / PWA) with hero meters that level up. PHP + SQLite like the Loan Center, but with its own accounts.

- **Goals**: daily, chosen days of the week, N times a week, monthly or yearly. Categories start as Physical, Mental, Emotional, Spiritual, Sexual and Financial; add your own.
- **Check-ins**: each category (or a single goal) gets check-in times, either set times or every few hours. A push notification carries a quote from a historical figure on Honor, Persistence, Work Ethic or Growth, then the app asks: done? If not: *Yes, right now* (follow-up in 45 min), *No, but I will today* (encouragement, and a follow-up in 1 h, 3 h or this evening), or *I'm not able to right now* (no more reminders for that goal today). Several goals due at once come as one notification. Quiet hours per person.
- **Hero meters**: finishing a goal earns XP for its category (streaks add up to +50%). Each hero takes a chosen percentage of each category's XP, so Bond can be part Physical, Mental, Sexual and Financial. Levels start at 100, 300, 600, 1000 XP...; every two levels unlocks a new rank. "Power" is how strong the hero's categories were this week. Heroes can be added from a gallery, customized, or created from scratch.
- **Family**: the owner invites people from Settings › Family (a one-time link to text them). Everyone has their own login, goals and heroes.

Sign in the first time with username `mark` and the starting password (given privately; only its bcrypt hash is in `public/goals/lib/config.php`). The app makes you change it right away.

The deploy also creates the `goals.markbitton.com` subdomain, the private `~/goals-data` folder (database, push keys, cron key), and a cPanel cron job that runs check-ins every 10 minutes through `goals/cron.php` with a secret key. Check-ins also run whenever the app is opened, as a backup.

On iPhone, notifications only work after **Share › Add to Home Screen** and opening the app from the home screen (iOS 16.4+). Then turn them on in Settings › Notifications.

`php tests/goals_test.php` checks levels, periods, check-in times, streaks and the push encryption.
