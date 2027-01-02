
## Login across tabs (fixed 2027-01-02)

- [x] Keep the login in new tabs. Before, the page login code saved the JWT only in
  `sessionStorage`, which is separate for each tab, so a new tab showed the user as logged out
  (found 2027-01-02 when a save failed in a new tab). All 14 pages (`index`, `about`, `contact`,
  `profile`, `fundraiser`, `fundraisers`, `edit-fundraiser`, `admin`, `posts`, `chat`,
  `sponsorships`, `how-to-donate`, `evans-project`, `group.php`) now also write the JWT to
  `localStorage`. The pages already read it from there, and logout and the expiry check already
  clear both stores, so a new tab stays logged in until the token expires or the user logs out.
  The login code for the HTML pages lives in `site/cms/includes/doctype-head.incl` (gitignored,
  built into the pages by `build.sh`); editing the built pages alone is lost on the next build.

## Image optimisation (added 2027-01-02)

- [ ] Review where DirectSponsor re-encodes or resizes images, and stop doing it where the
  image is already optimised. `site/api/upload-project-image.php` now leaves project images
  under 80 KB as uploaded (2027-01-02); images of 80 KB or more still convert to WebP at
  1200 px wide, and GIFs are never touched. Check the other paths too: `optimize-images.sh`
  (resizes over 1920 px and recompresses JPEGs over 500 KB), the profile and post image
  uploads, and any other place that runs images through GD or ImageMagick. Decide per path
  whether hand-optimised files should be kept as-is (for example by a size limit or an
  opt-out), and record the rule.

## Login return from sponsorship email link (found 2027-01-01)

- [x] Fix the case where a user opens the regular sponsorship payment link from an email, is
  told to log in, and after returning from login the page still shows them logged out. Fixed
  2027-01-01: the email links point to `group.php`, which read `jwt` only from the query string,
  but the auth login returns it in the URL hash (`#jwt=`). `group.php` now reads the hash (with a
  query-string fallback), stores the JWT in `sessionStorage`, and removes it from the URL. It also
  clears an expired stored JWT, matching the other pages. (Reported by Andy 2027-01-01)

## news.directsponsor.net (outline only, added 2027-01-01)

- [ ] Decide whether to build the `news.directsponsor.net` news aggregation idea. The outline is
  `news.directsponsor.net-concept-outline.md` in this repo; read it before starting. If it goes
  ahead, make a separate project folder under `~/work/projects/` and move the outline there. It
  needs its own DNS record, Apache vhost and certificate (the same setup `chat.directsponsor.net`
  would have needed — see `CHAT-MOVE-PLAN.md`), plus a static generator and a Hermes agent on the
  Orange Pi.

## Coinos API outage / keys (2026-12-30)

- [ ] Follow up on Coinos reply regarding all stored `-ro` API keys (`evans`, `kelvin`,
  `lightninglova`, `maibelris`) returning `HTTP 401 Unauthorized` on `GET /api/me` and
  `HTTP 500 - user not provided` on `POST /api/invoice` after the Coinos outage (last worked
  2026-12-24). Wait to see if Coinos restores existing keys; if not, collect fresh keys from
  recipients and update both `projects/<user>/<id>-config.json` and `profiles/<id>-<user>.txt`
  on RN1 (and verify any auth/payload changes if Coinos changed `/api/invoice`).
- [ ] Decide whether to manually record Andy's 2026-12-30 direct Coinos payment to
  `maibelris/005` in `005.html` (it bypassed `webhook.php`).

## Promotion agent handoff

- [ ] Configure the downstream agent with the token from local `pass` entry
  `infrastructure/ds-agent-token` through its own secret manager; verify an
  authenticated roster request from the agent host. Never put it in code or a browser.

## Payment recovery — before real user traffic

- [ ] Verify Coinos read-only payment-history reconciliation after restoring
  RN1 userdata. Check whether the read-only token can list retained invoices
  (`GET /invoices`) and match their hashes/status to Coinos `GET /payments`.
  A paid invoice created by this site is a stronger recovery candidate than
  an arbitrary payment to the same wallet. However, the current project
  invoice memo contains only the project title and optional message, and the
  local donation ID is generated *after* Coinos creates the invoice. Prove
  that invoice details identify the site and project; another invoice in the
  recipient's wallet is not necessarily ours. Consider a non-sensitive,
  site-specific reference created before invoice creation if Coinos retains it.
  The form's editable `donor_name` could also be retained on the invoice for
  **public display attribution** if the donor opts in; it is currently only
  in local pending data, not the Coinos memo. Verify Coinos retains that field
  and make the visibility clear to the donor. An anonymous choice should omit
  it, not infer a name from the wallet, amount or timestamp.
  Do not put a raw DirectSponsor user ID or personal details in a shareable
  Lightning invoice memo. `project-donations-api.php` now validates the JWT
  server-side to derive donor ID/username; older pending invoices have no
  verified attribution flag and will be treated as guests if paid later.
  An anonymous donation has no verified DS donor. Even a verified invoice creator may not
  be the person whose wallet pays the invoice; use an independently backed-up
  invoice-to-donor mapping for recovery and treat the payer as unknown unless
  Coinos proves otherwise.
  The local `project-donations-pending/pending.json` maps payment hashes to donor,
  fundraiser and recipient; `webhook.php` needs that match before updating
  `transaction-ledger.json` and fundraiser totals. Test whether each recipient
  wallet's history and retained invoice details suffice when the pending
  record is lost. Add stable external references and idempotent/manual
  reconciliation for unmatched payments before claiming automatic recovery;
  do not credit a donation from amount or timestamp alone. RN1 backups are
  currently every six hours, independently of es3. (Added 2026-12-01)
- [ ] Make the donation name field genuinely optional for logged-in donors.
  `site/fundraiser.html` autofills the name, and if it is cleared,
  `requestInvoice()` falls back to the login username; the pending-record
  builder also falls back to `donor_username`. Decide whether anonymous means
  only anonymous on the public page or also absent from the donor's profile,
  then implement and test the intended behavior before adding names to
  invoices. (Found 2026-12-01)
- [x] Stop logging full wallet config and API-key fragments from
  `site/api/project-donations-api.php`. Done 2026-12-09: the config dump and both
  key previews are gone; the log now records the project and username only.
- [x] Clear the key material from `userdata/logs/project_payments.log`. Done
  2026-12-09: 711 lines dropped (237 full config dumps, 474 key previews),
  3954 → 3243 lines, no `eyJ` left, owner and mode unchanged. The old code wrote
  these from 2026-03-21 to 2026-12-09 and covered 10 distinct Coinos keys. Andy
  confirmed the keys are read-only and the wallets are public, so no rotation.
- [x] Copies in the six-hourly backups. Decided 2026-12-09 to leave them. 120
  archives on `backup-server` and 120 on `backup-server-2`, 2026-11-09 to now,
  1.3G per host, still hold the old log; they age out after 30 days, so the last
  key-bearing archive goes around 2027-01-08. Rewriting them means unpacking and
  rebuilding each nested tarball, which risks the backups themselves. Revisit
  only if the Coinos keys turn out to be writable. (Found 2026-12-09)


## Goal tracking

- [x] Decide the fate of `current-fiat-amount`. Decided 2026-12-09: **sats only**. A fiat amount is
  true only at the moment of payment, and nothing records the BTC price at that moment, so a fiat
  tally would be an approximation dressed up as accounting. The platform records sats; the
  recipient converts to local currency promptly. `save-fundraiser.php` no longer writes the tag;
  existing files keep it and nothing reads it. No backfill — `evans/002`'s `8.014` stays as the
  dead seed it is. If a future funder needs a fiat figure, take the sats total and one stated rate
  for one stated date; do not store it as a running total.
- [x] Show the fiat goal to donors next to the sats goal. Done 2026-12-09: `fundraiser.html` shows
  `≈ 12,500 GHS at today's rate — the sats goal moves with the BTC price` under the progress bar and
  `≈ 12,500 GHS target` in the donate box, from `goal_currency` / `goal_fiat_amount` in the existing
  `get` response. The webhook still checks the sats number. `fundraisers.html` tiles still show sats
  only — decided 2026-12-09: no fiat on the tiles. A tile already reads "x / y sats (z%)", and a
  fiat figure would make it look like an equation. `action=list` carries no price either, so fiat
  there would need a fetch or a change to the listing. (Added 2026-12-09, decided 2026-12-09)

## Donation amount in USD

- [x] Show a USD value under the `custom-amount` field in the donate modal, updated as the donor
  types or picks a preset. Done 2026-12-09: `1,000 sats ≈ $0.90`, USD only, from `btc_usd` on the
  `get` response and refreshed once per modal open from the new `action=price`. Verified locally in
  a browser (typing and the 50,000 preset). The field stays in sats. (Added 2026-12-09)
- [x] Make the dollar value a greyed "approx" field beside the sats field, and let the donor type
  dollars to set the sats. Done 2026-12-09: `custom-amount-usd` (label `approx`, USD), rounded up
  to whole sats; the sats field stays the amount sent. CSS in `directsponsor-v2.css`.

## Warm FX cache from cron

- [x] Install the 30-minute FX refresh job on RN1. Done 2026-12-09: root's crontab runs
  `7,37 * * * * /usr/sbin/runuser -u www-data -- php /var/www/directsponsor.net/html/api/refresh-fx-rates.php >> /var/log/ds-fx-refresh.log 2>&1`.
  A manual run wrote `userdata/fx-rates.json` and kept it `www-data` owned. Andy chose 30 minutes
  over 15: both are far inside the fair-use limits, and the fiat table only changes daily.
  Moved from `0,30` to `7,37` on 2026-12-10: at minute 0 the rename collided with the 6-hourly
  backup tar and aborted the backup (tar exit 1, "file changed as we read it"). The backup script
  now treats tar exit 1 as a warning rather than a failure. (Added 2026-12-09)

## Recipient guidance on conversion

- [ ] Nothing tells recipients on the site to convert sats to local currency promptly. The advice
  lives in `AGENTS.md` and in the planned guidance page in `PROGRESS.md`, and donor-facing
  `how-to-donate.html` says recipients "can convert to local currency if needed" with a TODO. The
  sats-only model depends on prompt conversion, so this copy matters. (Found 2026-12-09)

## Evans update tool

- [ ] Give Evans a way to post his own updates and raise the tree count on
  `site/evans-project.html` himself. Today the tree figures are hardcoded in the
  page and in its meta description, and the sponsorship bar is a fixed width, so
  every change needs an edit plus a deploy. Agree the posting method with him
  first; he has no tooling for it yet. Likely shape: keep the numbers in comment
  tags like a fundraiser file, let him update them through a small form, and set
  the progress bar width from the same value. (Added 2026-12-09)


Worthwhile soon:

Lightning explainer / donor onboarding page (how-to-donate.html) — already well-specced in PROGRESS.md: why Lightning, why not bank transfers, how to get started via Coinos + litebits/satsman + Mt Pelerin
Longer term:

Nostr integration — there's a nostr-integration.md with a full plan

The donor onboarding page is probably the most impactful for real users right now — anyone landing on a fundraiser who doesn't know Lightning is a dead end without it. Want to start there, or tackle one of the smaller items first?


=========================================

lightningminer
1000+500+420+2950+3600+5200+8200+1800+1357+850+620+420+180+135
=27232
+ 18%
32133

*Last updated: 2027-01-02*
