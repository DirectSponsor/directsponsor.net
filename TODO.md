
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
- [ ] Show the fiat goal to donors next to the sats goal, e.g. "Goal: 1,285,281 sats (≈ 12,500 GHS
  at today's rate)". `fundraiser-api.php` already returns `goal_currency` and `goal_fiat_amount`, and
  `goal_amount` is that fiat goal converted at the 1-hour cached rate, so the page needs no new
  request: show the figure with a label that says the sats side moves. `fundraisers.html` tiles
  show sats only too; decide whether they need the same note. Keep the sats number as the goal the
  webhook checks against. (Added 2026-12-09)

## Donation amount in USD

- [ ] Show a USD value under the `custom-amount` field in the donate modal (it also has 1,000 /
  5,000 / 10,000 / 50,000 preset buttons), updated as the donor types or picks a preset,
  e.g. `1,000 sats ≈ $0.90`. USD only — no other currency conversion in the browser; most donors
  have a rough idea of what a dollar buys, and a full converter is overkill. Price source: the page
  already talks to `fundraiser-api.php`, which has `getFxRates()` with a 1-hour cache; the cheapest
  route is to add `btc_usd` to its response rather than call mempool.space from the browser. Fetch
  the price once when the modal opens, never per keystroke. Leave the field itself in sats.
  (Added 2026-12-09)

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

*Last updated: 2026-12-09*
