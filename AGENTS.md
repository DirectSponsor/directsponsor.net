# directsponsor.net — agent guide

Shared rules: `../../AGENTS.md` (house-wide) and `../AGENTS.md` (DirectSponsor network). Read
both first. Anything below takes precedence over them.

## Index

| Section | Use it for |
|---|---|
| **Brief** | What DS is, and what it deliberately isn't |
| **Current** | Server, paths, stack, what is live as of 2026-11-29 |
| **Data** | `userdata/` tree, file formats, key files, admin commands |
| **Systems** | Fundraiser queue, goals, donation flow, sponsorship groups, chat, cron, Nostr |
| **Rules** | Gotchas, ordered by how much damage they do |
| **Styling** | CSS and layout conventions |
| **Not built** | Planned work and the design intent behind it |
| **Archive** | Superseded sections, with what replaced them |

## Brief

Peer-to-peer support platform over Bitcoin Lightning. Two mechanisms: **fundraisers** (one-off
campaigns) and **sponsorship groups** (ongoing monthly commitments). Sponsorship groups are the
more important of the two — they give a recipient reliable income and a lasting human
relationship, not just a transaction.

Money never touches the platform. Every payment goes recipient-to-recipient through the
recipient's own Coinos wallet; no intermediary holds funds. Storage is file-based, no database.

**Structural integrity over rules** — the system is built so misuse is structurally impossible
("can not", not "should not"): money never passes through a single intermediary, common funds stay
under collective control, coordinator roles are administrative only.

Two things that follow from that, and are easy to undo by accident:

- **No accounts / transaction-overview page.** All flows are peer-to-peer, so a platform-level
  accounts UI would imply financial responsibility that doesn't exist and would make DS look like a
  traditional charity. Donor accountability comes from the donor's own profile page and each
  project's donation list.
- **Not a growing platform.** The long-term shape is a network of independent nodes linked via
  Nostr, each serving its own community. `directsponsor.net` is the proof of concept; successful
  groups spawn their own nodes.

### Terminology

| Term | Meaning |
|---|---|
| **Recipient** | The person (or small group) receiving support — e.g. `evans`, `lightninglova` |
| **Recipient group** | Up to 12 recipients cooperating on a shared project. Each member receives their own income directly; any common fund is collectively controlled, never by one person |
| **Project** | The recipient's overarching initiative (Badilisha Food Forest, Bitcoin4Ghana). A content page, not a system entity |
| **Fundraiser** | A managed campaign — goal, progress, donate button — stored as a numbered HTML file (`001.html`) |
| **Sponsorship group** | Up to 12 sponsors making a monthly commitment to one recipient. Tiers: `active`, `standby`, `queued` |

## Current (2026-11-29)

| Thing | State |
|---|---|
| Server | RN1, `root@104.168.38.197`, SSH alias `RN1` in `~/.ssh/config` |
| Web root (server) | `/var/www/directsponsor.net/html/` — built + deployed files |
| User data (server) | `/var/www/directsponsor.net/userdata/` — **never** overwritten by deploy; edited on the server only, not in the repo |
| Local repo | `~/work/projects/directsponsor.net/` |
| Storage | flat files under `userdata/`, no database, no runtime templating |
| Build | `bash build.sh site` — expands CMS includes into `site/` |
| Deploy | `bash deploy.sh` — rsync to RN1, protects `userdata/`; `--auto` auto-commits and pushes the whole worktree, so avoid it when unrelated changes exist |
| Auth | shared JWT from `auth.directsponsor.org` (es3), stored client-side as `jwt` in `localStorage`/`sessionStorage`, verified server-side |
| Page weight | home page 5.7KB gzipped HTML, 19KB uncompressed (measured 2026-11-29) — nowhere near the ~200KB network budget |
| Sponsorship groups | live since 2026-05-03; reminders since 2026-05-28 |
| Nostr relay | live, `wss://relay.directsponsor.net`; NIP-65 relay lists deployed 2026-11-13 |

## Data

### `userdata/` layout

```
userdata/
  profiles/{userId}-{username}.txt        # JSON: roles, display_name, coinos_api_key,
                                          #   donations_made[], nostr_privkey/nostr_pubkey
  archive/profiles/                       # retained malformed profiles; not scanned by site
  projects/{username}/
    {id}-config.json                      # Coinos API key for this project
    active/001.html                       # comment-tags hold all data + donor list + promote
    active/002.html                       # queued next fundraiser
    completed/001.html                    # moved here by the webhook on goal reached
    archive/                              # old/migrated files, kept for reference
  data/project-donations-pending/pending.json   # in-flight invoices
  data/transaction-ledger.json            # audit trail of confirmed payments
  data/fx-rates.json                      # FX cache, 1 hour TTL
  data/post-notify-state.json             # cron watermark
  sponsorship-groups/{username}.json      # one file per recipient
  posts/{username}/*.json                 # top-level posts including promote; replies in comments/
  logs/project_payments.log
  logs/webhook.log
```

### Fundraiser file format

All project data lives in HTML comment tags:

```html
<!-- OWNER: username -->
<!-- title -->Project Title<!-- end title -->
<!-- short-description -->...<!-- end short-description -->
<!-- full-description -->...<!-- end full-description -->
<!-- goal-currency -->GHS<!-- end goal-currency -->
<!-- goal-fiat-amount -->12500<!-- end goal-fiat-amount -->
<!-- target-amount -->1285281<!-- end target-amount -->
<!-- current-amount -->0<!-- end current-amount -->
<!-- status -->active<!-- end status -->
<!-- location -->Ghana<!-- end location -->
<!-- website-url --><!-- end website-url -->
<!-- image-url --><!-- end image-url -->
<!-- lightning-address --><!-- end lightning-address -->
<!-- recent_donations --><!-- end recent_donations -->
```

`recent_donations` is appended to by the webhook. **Every new fundraiser stub must contain it**, or
donations never appear on the page.

### Goals are fiat, sats are the rail

- **`goal-currency` + `goal-fiat-amount`** — the canonical target, in the recipient's local
  currency. Optional but strongly recommended for all new fundraisers.
- **`target-amount`** — sats snapshot taken at creation. Display fallback only; not used for
  completion when a fiat goal exists.
- **`current-amount`** — cumulative sats received. The webhook writes it with thousands commas
  (`number_format`), e.g. `319,009`, and every reader strips the commas before `intval()`.
- **No fiat tally — sats only.** Nothing records the BTC price at the time of a payment: pending
  records, `transaction-ledger.json` and `donations_made` hold `amount_sats` only. So the platform
  cannot build a fiat total afterwards, and it does not try. A fiat amount is true only at the
  moment of payment; converting the fiat goal at the live rate is the one place fiat is used.
- **`current-fiat-amount`** — **retired 2026-12-09.** The stub wrote it as `0` and no code ever read
  it (see Archive). `save-fundraiser.php` no longer writes it; existing files keep the tag and it
  means nothing. `evans/002` carries `8.014` from a manual seed. Do not add code that reads it.

Completion in `webhook.php` has two branches, checked in this order:

1. **Fiat goal** — when `goal-currency` and `goal-fiat-amount` are set, convert the goal to sats at
   the live rate and compare with `current-amount`. The sats needed therefore move with the BTC
   price, so a fundraiser's local-currency percentage can rise or fall between donations.
2. **Legacy sats target** — otherwise, when `target-amount > 0`, compare `current-amount` with it
   as a fixed sats number.

If neither applies the fundraiser never completes on its own. Today `andytest2/001` (status
`hidden`, sats target 20000, no fiat goal) is the only branch-2 case, and `evans/002` and
`maibelris/005` use branch 1.

FX rates are cached in `userdata/fx-rates.json` for 1 hour (mempool.space + jsdelivr); a fresh
cache means no external call. A cron job refreshes that file every 30 minutes
(`refresh-fx-rates.php`, see Systems → Cron), so normally no visitor waits for a fetch. Advise recipients to withdraw and convert promptly — a fixed fiat
goal is reached faster or slower in sats as the price moves, and the platform cannot protect them
from a later price fall. The fundraiser page shows the fiat goal under the sats goal
(`goal-fiat-note`, labelled as moving with the price) and the donate modal shows the dollar value of
the chosen sats amount in a greyed "approx" field (`custom-amount-usd`), which also sets the sats
field when the donor types dollars (rounded up). Both read `btc_usd`, which `fundraiser-api.php` returns
with `get` and from `action=price` (same 1-hour cache). `get` reads the cache only and never
fetches, so a stale cache cannot hold the page; `btc_usd` is `0` until `action=price` refreshes it
when the modal opens. The `fundraisers.html` tiles show sats only, on purpose: a tile already gives
raised, goal and percent, and `action=list` carries no price.

### Profile file format

JSON in `{userId}-{username}.txt`:

```json
{
  "user_id": "4",
  "username": "lightninglova",
  "roles": ["member", "recipient"],
  "coinos_api_key": "eyJ...",
  "coinos_username": "lightninglova",
  "donations_made": [
    {"project_id": "001", "username": "lightninglova", "amount": 1000, "date": "2026-03-29"}
  ]
}
```

Default role `member`. `recipient` and `admin` are assigned manually — via SSH (below) or
`site/admin.html`. **Roles are read server-side from this file, never from the JWT.**
The `simple-profile.php?action=recipients` roster requires `X-Agent-Token`; RN1 reads the
server-only `/etc/ds-agent-token` (root:www-data, 640), outside the web root. It returns only
usernames and fails closed with 403 if the file is missing or the token does not match.
The matching local encrypted `pass` entry is `infrastructure/ds-agent-token`; pass it to the
downstream agent through its secret manager, never through this repo or a browser.

### Key files

| File | Purpose |
|---|---|
| `site/fundraiser.html` | Fundraiser page + donate modal |
| `site/fundraiser.php` | Thin wrapper injecting per-fundraiser OG meta tags for crawlers; `.htaccess` rewrites `fundraiser.html?project=` here |
| `site/fundraisers.html` | Listing, API-driven tiles |
| `site/edit-fundraiser.html` | Recipient create/edit form |
| `site/profile.html` | Profile (own + public) and donations made |
| `site/admin.html` | Role management |
| `site/webhook.php` | Payment webhook: updates fundraiser HTML, advances queue, writes profile, ledger |
| `site/api/project-donations-api.php` | Coinos invoice creation |
| `site/api/fundraiser-api.php` | Fundraiser data reader (parses comment-tags) |
| `site/api/refresh-fx-rates.php` | CLI only: refresh the FX cache from cron; writes the file both APIs read |
| `site/api/save-fundraiser.php` | Create/update fundraiser HTML + `config.json` |
| `site/api/simple-profile.php` | Profile CRUD, role management, token-protected `recipients` roster, `my_donations` action |
| `site/api/sponsorship-api.php` | Sponsorship groups (see Systems) |
| `site/api/save-post.php` | News posts; also publishes to Nostr over WebSocket |
| `site/api/jwt-verify.php` | Shared JWT HMAC-SHA256 verification, secret from `/etc/ds-jwt-secret` |
| `site/api/nostr-nip65.php` | NIP-65 relay list (kind 10002) |
| `site/api/publish-relay-lists.php` | Backfill/republish relay lists: `php html/api/publish-relay-lists.php` on RN1 |
| `site/.well-known/nostr.php` | NIP-05 (`/.well-known/nostr.json`), rewrite in the SSL vhost |
| `site/cms/includes/social-layout-start.incl` | Shared nav: login link, user menu, chat panel |
| `site/styles/directsponsor-compact.css` | The single stylesheet |
| `build.sh` / `deploy.sh` | Build, deploy |
| `PROGRESS.md` | Ongoing notes, bug history, pending tasks |
| `archive/` | `old-projects-hardcoded.md`, `grant-annegret-project.html` |

### Admin commands

```bash
# assign a role
ssh RN1 "python3 -c \"
import json
f = '/var/www/directsponsor.net/userdata/profiles/4-username.txt'
d = json.load(open(f)); d['roles'].append('recipient')
json.dump(d, open(f,'w'), indent=2)\""

# rotate a project's Coinos API key
ssh RN1 "python3 -c \"
import json
f = '/var/www/directsponsor.net/userdata/projects/USERNAME/001-config.json'
d = json.load(open(f)); d['recipient_wallet']['api_key'] = 'NEW_KEY_HERE'
json.dump(d, open(f,'w'), indent=2)\""

# rotate the JWT secret (must match the auth server afterwards)
ssh es3-auth "grep jwt_secret /var/www/auth.directsponsor.org/public_html/config.local.php"
ssh RN1 "echo 'SECRET' > /etc/ds-jwt-secret && chmod 640 /etc/ds-jwt-secret && chown root:www-data /etc/ds-jwt-secret"
```

The secret's source of truth is `$jwt_secret` in
`/var/www/auth.directsponsor.org/public_html/config.local.php` on es3-auth. Locally it lives at
`/etc/ds-jwt-secret` on RN1, `root:www-data 640`, never in git.

## Systems

### Fundraiser queue

A recipient can hold several files in `active/`. The **lowest-numbered file is live**; the rest are
queued.

- `active/001.html` — live, accepting donations
- `active/002.html` — queued ("○ Queued" on the profile page, edit link visible to the recipient)
- `completed/001.html` — moved by the webhook when the goal is reached

**Advancement is automatic** — when the webhook confirms the completing payment it moves the file
to `completed/`, and the next lowest number takes over. No manual step.

**Partial balances carry.** A queued fundraiser may already have `current-amount > 0` from early
donations. That is fine and intentional.

**Display rules:** `fundraisers.html` shows only the lowest-numbered active file per recipient;
the profile page shows all active files (Active first, Queued after) plus completed ones
separately. Donors *can* donate to a queued fundraiser — deliberate, no blocking code (YAGNI).

### Donation flow

1. Donor opens the modal — name pre-filled from the JWT (editable), guests may type or leave blank
2. Amount → JS sends the JWT (if logged in) and editable display name to
   `project-donations-api.php`; the endpoint verifies the JWT and derives donor ID/username
3. That endpoint finds `{username}/{id}-config.json`, reads the Coinos key, POSTs to Coinos
4. Invoice + QR shown; poll loop checks payment every 3s
5. Coinos fires the webhook → `webhook.php` confirms
6. `webhook.php` updates `<!-- current-amount -->` and appends an `<li>` to
   `<!-- recent_donations -->`
7. Goal reached → file moves to `completed/`, queue advances
8. `webhook.php` appends verified account donations to `donations_made`, lazily creating the
   exact `{id}-{username}.txt` profile via `wh_ensureDonorProfileFile()`; guests are public
   display names only, never account attribution
9. `transaction-ledger.json` updated

### Sponsorship groups (live)

One file per recipient at `userdata/sponsorship-groups/{username}.json`:

```json
{
  "recipient_username": "evans",
  "description": "Support the Badilisha Food Forest",
  "suggested_monthly_sats": 10000,
  "created_date": "2026-05-03",
  "members": [
    {"username": "alice", "display_name": "Alice", "tier": "active",
     "joined_date": "2026-05-03", "note": ""}
  ]
}
```

`site/api/sponsorship-api.php`:

| Action | Method | Who |
|---|---|---|
| `list` | GET | public — all groups |
| `get&username=X` | GET | public — one group |
| `setup` | POST | recipient — description + `suggested_monthly_sats` |
| `join` | POST `{recipient, jwt}` | any logged-in user — joins the queue |
| `leave` | POST `{recipient, jwt}` | member |
| `manage` | POST `{recipient, target_username, op: set_tier\|remove, tier?, jwt}` | recipient or admin |

Max 12 active members, enforced server-side. Tiers: `active`, `standby`, `queued`.

Reminders shipped 2026-05-28: email day 1/4/7, demotion day 8, Telegram alert to admins. Plan and
open questions: `sponsorship-reminder-plan.md`.

Design intent worth keeping: groups are often smaller than 12 by design (see
nimno.net/notes/small-groups/); a full waiting list is a signal of value, not a problem;
non-responsive actives are replaced because the structure requires it, not as a punishment.

### Community chat

Status (18 Dec 2026): the chat code has been copied from roflfaucet into this repo and deployed,
but the floating chat widget is **temporarily disabled** on every page while roflfaucet.com moves.
No chat data is in DS `userdata/` yet. Moving plan, backups, and remaining steps:
`CHAT-MOVE-PLAN.md`.

- Panel HTML + JS: `site/cms/includes/social-layout-end.incl` (read-only, see Rules). The whole
  widget block is wrapped in one HTML comment starting `TEMPORARILY DISABLED 2026-12-18`; remove
  the outer comment, rebuild, and deploy to restore it.
- Live chat files: `/chat.html`, `/chat-widget-frame.php`, `/chat/chat.js`, `/chat/chat-widget.css`,
  `/api/simple-chat.php`, `/api/simple-notifications.php`. Data path on DS:
  `/var/www/directsponsor.net/userdata/{chat,inbox}` (not created yet).
- Styles: the `.chat-float-*` block in `directsponsor-compact.css`
- Auth: the DS JWT is passed as a URL param; the frame fakes `window.unifiedBalance` so the widget
  sees a logged-in user. Cross-origin embeds (e.g. clickforcharity.net) need the frame to expose
  the JWT to `chat/chat.js` (e.g. `window.DS_CHAT_JWT`) before they can load user profiles.
- The iframe `src` is set lazily by JS, when the panel is opened
- The user-menu Inbox link and notification UI are also temporarily disabled in
  `site/scripts/site-utils.js` (early `return` lines marked `TEMPORARILY DISABLED 2026-12-18`
  in `loadNotifications`, `updateNotificationUI` and `openNotifications`). Remove those returns to restore.
- Bots are currently stopped on the Orange Pi; update their URLs to
  `https://directsponsor.net/api/simple-chat.php` before starting them.

### Cron and notifications

Scripts live at `/root/scripts/` on RN1, logs in `/var/log/`. All bots post to the
**satoshihost-alerts** group, chat ID `-1002247747301`.

| Bot | Credentials on RN1 | Purpose |
|---|---|---|
| `@DS_AuthBot` | `/root/.telegram-ds-reconcile` | Weekly reconciliation report, Sunday 03:00 (`reconcile-notify.sh` → `reconcile.py`) |
| `@DSSitesCheckBot` | `/root/.telegram-sites-check` | New directsponsor.net posts, hourly |
| backup alerts | `/root/.telegram-backup-alerts` on **es3-auth** | Backups |

`notify-new-posts.py` — hourly (`0 * * * *`), log `/var/log/ds-post-notify.log`, state
`userdata/data/post-notify-state.json`. Scans `userdata/posts/*/*.json` for `created` newer than the
watermark, groups by user, one Telegram message per user, advances the watermark. 10-minute
per-user cooldown guards against a double fire. Only top-level posts: replies live in `comments/`.
Stdlib only (`urllib`, `json`, `glob`).

`site/api/refresh-fx-rates.php` — CLI only, run every 30 minutes so the FX cache is always warm:

```cron
7,37 * * * * /usr/sbin/runuser -u www-data -- php /var/www/directsponsor.net/html/api/refresh-fx-rates.php >> /var/log/ds-fx-refresh.log 2>&1
```

Runs off the top of the hour: at minute 0 its `rename()` of `userdata/fx-rates.json` collided with
the 6-hourly backup tar and made it exit 1 ("file changed as we read it"), which aborted the whole
backup (2026-12-09). The backup script now treats tar exit 1 as a warning and continues, so any
`userdata` writer during a backup is safe — but keeping the schedule clear of minute 0 stops the
guaranteed four warnings a day.

It writes `userdata/fx-rates.json` in the same shape `getFxRates()` reads, and leaves the old file in
place if either API fails (exit 1). Run it as `www-data` (`runuser`, in root's crontab), or the file
ends up root-owned and Apache can no longer rewrite it. Without the job the site still works: `get`
reads whatever is cached, and `action=price` fetches when the file is missing or over an hour old.
Installed in root's crontab on RN1 2026-12-09.

### Social media — deliberately not supported

X, Facebook and the rest are used only to pull people toward DS or Nostr. No bot posting: it needs
paid API tiers, and Andy won't pay on principle — those platforms charge real users while bot spam
goes unchecked. Nostr is where DS is heading.

What stays: OG tags and the Share button, so a pasted link leads back here, plus a recipient news
post becoming a ClickForCharity task asking users to share it. See `social-sharing.md` and
`../clickforcharity.net/share-news-posts.md`.

The Hermes `ds-social-drafts` job on the Orange Pi (id `a50dea6217a3`) was **paused 2026-11-05** and
isn't needed. Leftovers kept until Andy removes them: `~/.hermes/scripts/ds-recipient-posts.py`,
`~/.hermes/ds-social/`, `~/work/hermes-agent/workspace/social-drafts/`.

### Nostr

- **Relay** strfry on RN1, `127.0.0.1:7777`, public `wss://relay.directsponsor.net`
- **Systemd** `/etc/systemd/system/strfry.service`, boot-enabled
- **Config** `/opt/strfry/strfry.conf` · **DB** `/var/lib/strfry/db/` (LMDB, root-owned)
- **Write policy** `/opt/strfry/write-policy.py` — currently open (accepts all); to be tightened to
  DS-issued pubkeys
- **Signing** `/opt/strfry/nostr-sign.py` — pure-Python BIP340 Schnorr, used by `save-post.php`
- **Keypairs** generated on first post, stored as `nostr_privkey` / `nostr_pubkey` in the profile
- **External relays** new posts also go to `relay.damus.io`, `relay.primal.net`, `nos.lol`
- **Kind 0** published on first post — `name` + `nip05`, tracked by `nostr_metadata_hash`
- **NIP-65 (kind 10002)** `site/api/nostr-nip65.php`; republished on post and profile save when
  `nostr_relay_list_hash` changes. Advertises the DS relay as write, the three public relays as
  both, `purplepag.es` as read
- **NIP-05** `site/.well-known/nostr.php`, rewrite in the SSL vhost
- **Apache** `/etc/apache2/sites-available/relay.directsponsor.net.conf` — HTTP/2 disabled for WS
- **SSL** Let's Encrypt via acme.sh: `directsponsor.net`, `www.`, `relay.`
- **Plans** `nostr-relay/nostr-integration.md`, and `lnurl-zap-integration.md` (zaps via Coinos,
  not built)

```bash
ssh RN1 "/opt/strfry/strfry --config /opt/strfry/strfry.conf scan --count '{}'"   # event count
ssh RN1 "systemctl status strfry"
ssh RN1 "journalctl -u strfry -f"
```

## Rules

Ordered by damage. Each of these has cost a debugging session.

1. **`.incl` files are read-only (chmod 444).** `site/cms/includes/*.incl` are intentionally
   immutable: `chmod u+w` → edit → `chmod u-w` → `bash build.sh site && bash deploy.sh --auto`.
   The comment at the top of each file says so too.
2. **`mbstring` is not installed on RN1.** Use `strlen()` / `substr()`, never `mb_strlen()`,
   `mb_strimwidth()` and friends in anything that runs there.
3. **Apache strips the `Authorization` header.** Send the JWT in the request body as `jwt`;
   `save-post.php` and `save-fundraiser.php` both fall back to `$input['jwt']`.
4. **The donor profile may not exist yet.** Donating is often a user's first action here.
   `project-donations-api.php` verifies the JWT, records verified attribution in pending data,
   and `webhook.php` creates only the exact `{id}-{username}.txt` on confirmation.
   Unverified/legacy pending payments remain financially recorded but get no account attribution.
   Check `webhook.log` for failed profile writes.
5. **Profile IDs must come from a verified login.** Own-profile actions require POST + JWT
   for own-profile reads/writes; GET `public_profile` remains public. The exact filename is
   `{numeric-id}-{username}.txt`, never a glob by username or a request-supplied combined ID.
   The malformed `1-clickforcharity.txt` was moved to `userdata/archive/profiles/` on
   2026-12-06 after its donation was copied to `263-clickforcharity.txt`. It is retained
   root-only; never delete it without specific approval.
6. **`recent_donations` must exist** in every fundraiser file, or donations stay invisible. Patch
   old ones:
   `sed -i 's|</body>|<!-- recent_donations --><!-- end recent_donations -->\n</body>|' <file>`
7. **`my_donations` requires a verified JWT in the POST body.** Apache
   strips Authorization headers, so do not rely on them for this or other own-profile actions.
8. **Coinos keys are Bearer JWTs and they expire.** `user not provided` from invoice creation means
   the key needs regenerating in the Coinos account settings.
9. **strfry's DB is not writable by `www-data`.** `/var/lib/strfry/db/` is root-owned, so PHP-FPM
   can't run `strfry import`. `save-post.php` publishes over a raw WebSocket to `127.0.0.1:7777`
   instead, bypassing Apache and file permissions. **Do not "fix" this with sudo or chown** — the
   WebSocket path is deliberate.
10. **`nostr-sign.py` is pure Python BIP340.** stdlib only. Don't swap in a library without first
    confirming it exists on RN1.
11. **`donor_name` falls back** to `donor_username`, then `Anonymous`.
12. **RN1 SSH uses the `hp3` key** — `IdentityFile ~/.ssh/hp3` in the `RN1` entry in `~/.ssh/config`,
    with its public key in RN1's `authorized_keys`. `deploy.sh` sets `SSH_KEY_PATH="~/.ssh/hp3"` to
    match. A wrong `-i` path only prints `Identity file ... not accessible` and the config key still
    connects, so a deploy can succeed while showing that warning.
13. **No global `ul` reset** (removed 2026-04-03). Lists that need markers stripped use
    `class="plain-list"`; WYSIWYG and post-body lists get explicit `list-style` in the stylesheet.
14. **Commits and pushes are routine here.** Andy is the only developer, so an agent may commit its
    own change and push `main` to `origin` without asking each time. This overrides the shared
    rule to ask first. Keep each change in its own commit, match the message style in the log,
    and say in the final message what was committed and pushed. Still avoid `deploy.sh --auto`
    when the worktree holds unrelated changes, because it commits the whole worktree.
15. **Both payment logs rotate themselves and DEBUG is off by default.** `logProjectPayment()` in
    `project-donations-api.php` and `logWebhook()` in `webhook.php` drop `DEBUG` lines unless
    `userdata/logs/payment-debug.on` exists — one flag for both — and roll their file to `.1` at
    1MB, keeping one older file. Switch DEBUG on with
    `ssh RN1 "touch /var/www/directsponsor.net/userdata/logs/payment-debug.on"`, then remove it;
    left on, the logs grow by a block per payment. Never log a Coinos key or the config file.

## Styling

- **One stylesheet**, `site/styles/directsponsor-compact.css`, for everything including posts and
  the WYSIWYG. No page-level `<style>` blocks.
- **CSS table layout** (`display: table` / `table-cell`) — no flexbox, no float hacks, no
  `@supports`.
- **Units** `em` and `%` throughout; `1px` borders are the only exception.
- **Viewport** 390px minimum (iPhone 14/15 and most Android). 320px unsupported unless someone
  reports it. `max-width: 40em` stacks the two-column layout.
- **No framework CSS** — handcrafted only.
- **No inline colours** — use classes, never `style="color:#888"`. Exception: colours JS sets at
  runtime.
- **Colours are CSS variables** — `--bg-card`, `--bg-page`, `--text`, `--text-muted`, `--border`,
  `--link`, defined in `:root`, overridden under `[data-theme="dark"]`.

## Not built

- **Recipient group tools** — common fund accounting (income + outgoings, visible to all),
  coordinator action log, decision documentation, cross-node identity for multi-node groups.
  The brand conditions a group must meet: each member paid directly by their own sponsors;
  ≤12 members; any common fund voluntary and under collective control; no individual with
  discretionary power over it; coordinator administrative only; decisions and coordinator actions
  documented in-system; all activity inside the public DS system — soliciting outside it forfeits
  the DS name. There is no enforcement; the value of membership is the incentive.
- **Sponsorship group UI** — sponsors joining, viewing commitments, seeing recipient updates;
  recipients seeing their own group composition. The API exists; the interface is partial
  (`sponsorship-api.php` + admin tooling).
- **LNURL-pay / NIP-57 zaps** routed through Coinos with DS accounting intact —
  `lnurl-zap-integration.md`.
- **Nostr deeper integration** — cross-node identity, flagging, fraud prevention —
  `nostr-relay/nostr-integration.md`.
- **Web of Trust network** — independent verifiers vouching for recipients across nodes. **Future
  plan, not current state:** today one node checks each recipient, in person or through contacts we
  know. Early ideas are in `../DIRECTSPONSOR_TRUST_SYSTEM.md` (outside this repo and not in git; its
  trust scores, KYC-lite and sponsor dashboards conflict with the rules above, so treat it as a
  sketch, not a plan). Site copy must not claim a network exists — pages say "personally checked by
  the people who run this site".
- **Auth server post-verification screen** — show all three sites.
- **`delete-user.sh`** — add the clickforcharity.net cleanup step.
- **GitHub push checks → Telegram** — per-push CI on org repos (free Actions), plan in
  `~/work/monitors/` → `github-push-checks.md`.
- **Grant & Annegret** — on hold: Bitcoin isn't viable in Namibia. Page archived to
  `archive/grant-annegret-project.html`; may return with a third-party runner handling bank
  transfers.
- **news.directsponsor.net** — a planned news aggregation subdomain about Big Charity waste and
  scandals, run by a Hermes agent on the Orange Pi as a static site with its own look. Outline
  only: `news.directsponsor.net-concept-outline.md` (copied from the desktop, 2027-01-01). It is
  not built and has no code, DNS or vhost yet. It will probably become its own folder under
  `~/work/projects/` when work starts; until then the outline lives here.

### Deleting a user

Order matters: **site data first, then auth**, to avoid dangling references.

```bash
ssh RN1 "~/scripts/delete-user.sh <username>"        # profile, projects, roflfaucet data
ssh es3-auth "php /root/scripts/delete-auth-user.php <username>"   # credentials, sessions, tokens
```

Both scripts live in the auth-server repo: `~/work/projects/auth-server/scripts/`. Check them there
before running, since they're the authoritative copies.

## Archive

Superseded 2026-11-29. Nothing was dropped without saying where it went.

- **"Sponsorship Groups — remaining phases (planned)"** — archived as superseded. That section
  called the feature "currently in design stage" and listed sponsor tier management
  (active/standby/queued) as still to build, but the tier API had shipped 2026-05-03 and reminders
  2026-05-28. Its line "slot model is full/available only — no promotion queue" also contradicted
  the live `queued` tier. What survived moves to **Systems → Sponsorship groups**; what is genuinely
  unbuilt is now under **Not built → Sponsorship group UI**.
- **"Live Fundraisers (as of 2026-04-03)"** — archived, seven months stale, and it will always be
  stale two weeks after any rewrite. Query the server instead:
  `ls /var/www/directsponsor.net/userdata/projects/*/active/`.
- **"Project Overview" + "Philosophy"** — the stack rules (static-first, no dependencies, graceful
  degradation, filesystem over database) now live once in `../AGENTS.md`; the parts unique to DS
  (structural integrity, not-a-platform, no accounts page) are in **Brief**.
- **`<500KB per core page`** — removed. It was looser than the network's ~200KB gzipped budget and
  never measured. The home page measures 5.7KB gzipped, so the budget has real headroom and there
  is no DS-specific exception to argue for.
- **Changelog block** (`./add-changelog.sh`, categories, what counts as significant) — now in
  `../AGENTS.md`. Kept here: **DS also uses an `Auth` category**, which the network list omits; and
  the deploy after it is `bash deploy.sh --auto`.
- **`site/api/webhook.php`** — corrected to **`site/webhook.php`**, where the file actually is. It
  was wrong in four places.
- **`./delete-user.sh <username>`** — corrected. No such file in the DS repo; the script is at
  `projects/auth-server/scripts/delete-user.sh`.
- **`direct_sponsor_sponsorship_groups.docx` / `direct_sponsor_recipient_groups.docx`** — dead
  references. Neither file exists anywhere under `~/work` (checked 2026-11-29). The terminology
  table above is now the whole definition; restore the pointers if the documents turn up.
- **"This file provides guidance to AI coding assistants (Cascade/Windsurf, Warp, etc.)"** — the
  tool list is gone; the shared template's pointer line covers every agent.
- **"Reconciliation script (backend only, no UI)"** listed as pending — it exists: the weekly
  `@DS_AuthBot` report at 03:00 Sunday, driven by `reconcile.py` / `reconcile-notify.sh`. Removed
  from pending.
- **The three-tier completion check and `current-fiat-amount` tally** — never built. Commit
  `4f5751b` (2026-08-01, "track fiat value at receipt") says it added `satsToFiat()` and the tally
  to `webhook.php`, but that commit changed only `AGENTS.md`; the deployed `webhook.php` has no
  `current-fiat` or `satsToFiat` code. What runs is the two-branch check in **Data → Goals are
  fiat, sats are the rail**.

*Last updated: 2027-01-01*

## Open

Pending work lives in `TODO.md` — read it before starting, and say what is still open.
