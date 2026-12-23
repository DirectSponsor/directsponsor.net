# Move the chat from roflfaucet.com to directsponsor.net — verified plan (18 Dec 2026)

Status (18 Dec 2026, updated): **safe and parked; DNS can move; chat NOT cut over.** Fresh final snapshot taken after stopping the bots and verified locally and on RN1 (`es7-chat-and-data-final-20261218-224521.tar.gz`, SHA-256 `bc8c5745…`, 134 message lines, 9 inbox files, 302 profile entries; includes the bots' shutdown messages). No more snapshots are planned; Andy accepted that any posts after this snapshot can be lost. The two Orange Pi bots are stopped and PM2 state saved (`pm2 save`), so they will not call the wrong host after DNS moves. DS repo commit `88b92a1` is pushed; the staged chat files are now also deployed on directsponsor.net (see §9b), but the floating chat widget is temporarily commented out on every page. No chat data is in live DS `userdata/` yet. Old roflfaucet profile files will **not** be copied into DirectSponsor. The DS repo commit `e007724` is pushed to `origin/main` (`88b92a1..e007724`) for the widget-off and Inbox-link disable changes; DNS and roflfaucet.com are untouched by me.

## 1. What exists now (checked read-only on es7, RN1 and Orange Pi)

### The chat is flat-file PHP on es7 (roflfaucet VPS), no database
Files in `/var/www/html/` on `es7-roflfaucet` (match the local repo `~/work/projects/roflfaucet/site/`):
- `chat.html` — full chat page (uses roflfaucet `main.css`, `scripts/unified-balance.js`, `scripts/site-utils.js`, roflfaucet nav/footer includes)
- `chat/chat.js`, `chat/chat-widget.css` — widget code + styles
- `chat-widget-frame.php` — iframe page for other sites; reads `?jwt=`, base64-decodes username/user_id, fakes `window.unifiedBalance`, loads `chat/chat.js`
- `api/simple-chat.php` — polling GET, POST messages/commands (`/tip`, `/rain`, `/balance`, `/online`, `/help`)
- `api/simple-notifications.php` — inbox notifications

Data is on es7, not in the web root:
- `/var/roflfaucet-data/userdata/chat/`: `messages.txt` (132 lines, 13 KB), `meta.txt`, `online.txt`, `ratelimit_*.txt` — total 76 KB
- `/var/roflfaucet-data/userdata/inbox/` — 52 KB
- `/var/roflfaucet-data/userdata/profiles/` — **302 entries: 300 `.txt` files covering 292 unique users, 8 duplicate/variant files, and 2 `.backup` files**. Chat uses these to map numeric user id ↔ `id-username` and to find @mentions. **These are not copied to DS** (see §1a).
- `/etc/jwt-secret` exists on es7; chat API does **not** verify JWTs at all. Identity for reads/writes is plain `user_id` + `username` in the request (by design, so the bots can post). The widget frame only decodes the JWT payload (no signature check), so a DirectSponsor JWT already works there.

**Existing bug to fix during the move:** `simple-notifications.php` defines `USERDATA_DIR` as `__DIR__ . '/../userdata'`, which is `/var/www/html/userdata` on es7 — that directory does not exist. `simple-chat.php` writes notifications to `/var/roflfaucet-data/userdata/inbox/`. So the Inbox tab likely cannot read what the chat API writes. On the new host both files must use the same data directory.

Chat balance/tip calls go to `https://auth.directsponsor.org/api/update_balance.php` / `get_balance.php` with `server_id => 'roflfaucet'` in the payload (changed to `directsponsor` in the DS copy).

### 1a. Auth database check (18 Dec 2026, read-only)

- Auth server `es3-auth`, MySQL `directsponsor_oauth`, table `users`: **303 users** (IDs 1–303).
- All **292 unique** roflfaucet profile users exist in `users` with matching ID and username. **0 roflfaucet profile users are missing from auth.**
- The 11 auth users with no roflfaucet profile are test/system accounts: `anarchist912` (10), `system` (11), `balancetest` (13), `balancetest2` (14), `creationtest` (15), `zek` (17), `andytest3` (18), `andytest4` (19), `cfctest1` (20), `cfctest2` (21), `zek2` (22).
- `signup_site` counts: clickforcharity.net 201, null/older 52, faucetlist.org 22, roflfaucet.com 15, directsponsor.net 13. These are shared network accounts, not mostly roflfaucet signups.
- DS `site/api/simple-profile.php` `action=profile` (POST with valid JWT) calls `loadProfileData()`: if no local file exists, it fetches the profile from the auth server and saves a file; if auth fails, it still saves a default profile with the username. The DS profile page, edit-fundraiser, admin page, and the new chat page/iframe all trigger this on use.
- **Decision:** do not copy old roflfaucet profile files into `/var/www/directsponsor.net/userdata/profiles/`. Users get a fresh DS profile when they log in or use the chat. The only effect is that `/tip username` and `@mentions` need the target user to have visited DS/logged in first; this is accepted.

### DirectSponsor host (RN1, 104.168.38.197)
- Web root: `/var/www/directsponsor.net/html/` (deployed by `deploy.sh`)
- User data: `/var/www/directsponsor.net/userdata/` (outside the web root, protected during deploy)
- PHP 8.4.27 on the CLI; Apache + HTTPS already serve `.php` (webhook.php, fundraiser.php work)
- `userdata/profiles/` has only **16** profiles (vs 302 on es7), no `inbox/`, no `chat/`, no `chat.html` / `chat-widget-frame.php` / `api/simple-chat.php` / `api/simple-notifications.php` yet at this first inspection. **Changed 18 Dec later:** those six chat files are now deployed live (see §9b), but live `userdata/chat` and `userdata/inbox` still do not exist.
- `/etc/ds-jwt-secret` exists and `api/jwt-verify.php` exists
- `deploy.sh` rsync include list is explicit: `*.html`, `*.php`, `styles/`, `js/`, `scripts/`, `api/`, `images/`, `assets/`, `.htaccess`, `.well-known/`. **A new `site/chat/` directory will not be deployed unless `--include='chat/' --include='chat/**'` is added.** Avoid `deploy.sh --auto` if the worktree has unrelated changes (it auto-commits everything).
- `site/cms/includes/social-layout-end.incl` holds the floating chat panel: iframe src is built lazily as `https://roflfaucet.com/chat-widget-frame.php?jwt=...`, header links to `https://roflfaucet.com/chat.html`. `.incl` files are chmod 444 (unlock → edit → re-lock → `build.sh`).
- `.htaccess` only rewrites `fundraiser.html?project=` and `posts.html?post_id=` — no conflict with `/chat*` or `/api/simple-*.php`.

### Bots (Orange Pi 5, `orangepi5`)
- PM2 (`/usr/bin/pm2` 6.0.13) runs two processes:
  - `anzar` → `/home/andy/roflbot/anzar_rainbot.py`
  - `roflbot` → `/home/andy/roflbot/roflbot_http.py`
- Both hardcode `https://roflfaucet.com/api/simple-chat.php`:
  - anzar: line 44
  - roflbot: line 138 (main config), lines 698 and 710 (test/production options)
- No env override for the chat URL; `.env` only has a stale unused `CHAT_WEBSOCKET_URL=wss://roflfaucet.com:8082/chat`. `nous_ai.py` has `roflfaucet.com` in the system prompt and `HTTP-Referer` (cosmetic, optional update).
- Bot API use: `GET ?action=get_messages&room=general` to poll and JSON POST `{action:'send_message', user_id:'anzar'|'roflbot', username, message}` to post. `simple-chat.php` ignores the extra fields and works.
- The live Orange Pi copies differ from the repo: `roflbot_http.py` live is 30,332 bytes vs 27,340 in repo; `anzar_rainbot.py` matches size. **Back up the live files and edit the live copies; do not deploy repo copies over them.**
- `roflbot` also calls a local wrapper at `http://127.0.0.1:8643/v1/public-chat` (Hermes, already running on the Pi) — unaffected by the move.
- No other files on the Pi reference the chat API.

## 2. Target (recommended)

Host the chat on **directsponsor.net** at the site root, same host as DS (no DNS or SSL changes needed, same-origin with DS pages):
- `https://directsponsor.net/chat.html` — full chat page
- `https://directsponsor.net/chat-widget-frame.php` — embed frame
- `https://directsponsor.net/chat/chat.js`, `chat/chat-widget.css`
- `https://directsponsor.net/api/simple-chat.php`, `api/simple-notifications.php`
- Data in `/var/www/directsponsor.net/userdata/chat/` and `/userdata/inbox/`
- No subdomain: `chat.directsponsor.net` would need a new DNS record, Apache vhost and certificate for no gain.

## 3. Decisions (confirmed by Andy, 18 Dec 2026)

1. **Address:** `directsponsor.net/chat.html` — a subdirectory of directsponsor.net is fine (no subdomain).
2. **Users and history:** keep chat history. **Do not copy the old roflfaucet profile files into DS**; the auth database already has all 292 users, and DS creates a profile from auth when a user logs in or uses the chat.
3. **Old chat on roflfaucet.com:** remove the chat from roflfaucet entirely at cutover (no long overlap).
4. **Bots:** only `anzar` and `roflbot` (PM2 on the Orange Pi).
5. **Timing:** prepare everything now, but do NOT deploy, switch bots or remove anything until Andy says go. Do the move while roflfaucet.com still points to es7.

## 4. Move steps

### Phase 0 — Backups and safety
- [ ] es7: backup `/var/www/html/chat*`, `/var/www/html/api/simple-chat.php`, `simple-notifications.php`, `/var/roflfaucet-data/userdata/{chat,inbox,profiles}` to a dated tar.
- [ ] RN1: backup `/var/www/directsponsor.net/userdata` (at least `profiles/`).
- [ ] Orange Pi: copy live `/home/andy/roflbot/{anzar_rainbot.py,roflbot_http.py,.env}` to a dated backup; note live `roflbot_http.py` differs from repo.
- [ ] Record current repo git status in both `roflfaucet` and `directsponsor.net` projects.

### Phase 1 — Adapt the code (local repos, not deployed yet)
In `directsponsor.net` repo (`site/`):
- [ ] Add `site/chat/chat.js` and `site/chat/chat-widget.css` from roflfaucet.
- [ ] Add `site/chat-widget-frame.php` adapted: title "DirectSponsor Chat"; keep iframe headers (`X-Frame-Options: ALLOWALL`, `frame-ancestors *`); keep JWT decode snippet. It uses relative `chat/...` assets so it works at the DS root.
- [ ] Add `site/chat.html` — **do not copy roflfaucet's chat.html** (it pulls roflfaucet `main.css`, `unified-balance.js`, `site-utils.js`, nav/footer, and `mobile-chat-nav.js`). Build a DS page using DS includes (`doctype-head`, layout start/end, footer) with the chat in a full-height container, reading DS `jwt` from storage and setting `window.unifiedBalance` (same logic as the widget frame), or simply embed `/chat-widget-frame.php` full-height inside the DS layout. Keep DS styling rules (one stylesheet for DS shell; widget keeps its own CSS).
- [ ] Add `site/api/simple-chat.php` adapted:
  - change data path from `/var/roflfaucet-data` to `/var/www/directsponsor.net/userdata` (or `DS_DATA_DIR` env fallback, matching DS `simple-profile.php`)
  - change `server_id` in `updateUserBalance()` from `'roflfaucet'` to `'directsponsor'` (check auth server logs after first tip; it accepts this field today for roflfaucet/DS)
  - review CORS: currently `*`; safe to keep, or restrict to `https://directsponsor.net` + `https://www.directsponsor.net` after old roflfaucet pages stop using the new API.
- [ ] Add `site/api/simple-notifications.php` adapted with the **same** `USERDATA_DIR` fix (`/var/www/directsponsor.net/userdata`), so inbox reads and writes match.
- [x] `site/api/simple-profile.php`: DS requires POST + JWT for `action=profile`; `chat.js` now tries GET then falls back to POST with `jwt`, and reads `display_name || username` (done in commit `88b92a1`).
- [ ] Update `site/cms/includes/social-layout-end.incl` (unlock chmod 444 → edit → chmod 444):
  - link `https://roflfaucet.com/chat.html` → `chat.html` (or full DS URL)
  - iframe src `https://roflfaucet.com/chat-widget-frame.php...` → `https://directsponsor.net/chat-widget-frame.php...` (or relative `chat-widget-frame.php?...`)
  - change/remove header text "via roflfaucet.com"
- [ ] Update `deploy.sh` include list: add `--include='chat/'` and `--include='chat/**'`.
- [ ] Run `build.sh site` after include edits; commit DS changes as one commit.
- [ ] In `roflfaucet` repo (optional but clean): update docs (`docs/chat-system.md`, `AGENTS.md`) and any links to DS; if old pages keep chat sidebar, point sidebar iframe at the new DS frame. Do not deploy roflfaucet game changes that break anything.

### Phase 2 — Move data to RN1 (before switching bots)
- [ ] On es7: stop nothing yet; copy a consistent snapshot:
  - `chat/messages.txt`, `chat/meta.txt` → `/var/www/directsponsor.net/userdata/chat/`
  - all `inbox/*.txt` → `/var/www/directsponsor.net/userdata/inbox/`
  - skip `online.txt` and `ratelimit_*.txt` (fresh presence/limits on new host)
  - **Do not copy profiles.** Leave the old roflfaucet profile files in backup/staging only; DS creates profiles from auth when users log in or use the chat.
  - No database dump needed (flat files).
- [ ] `chown -R www-data:www-data` and sane perms on new userdata dirs/files (`755` dirs, `644` files; chat needs write on `chat/`, `inbox/`).
- [ ] Verify `messages.txt` line count (expect 132 at the time of copy) and inbox files count.

### Phase 3 — Deploy and test on directsponsor.net while old chat is still live
- [ ] Deploy DS repo (`bash deploy.sh`; watch it includes `chat/`, `chat.html`, `chat-widget-frame.php`, `api/simple-*.php`). Avoid `--auto` if unrelated changes exist.
- [ ] Verify via curl:
  - `GET https://directsponsor.net/api/simple-chat.php?since=0&guest=1` returns JSON with the 132 messages (or current count)
  - POST a test message with a test user, confirm it appears in `messages.txt`
  - `GET .../api/simple-notifications.php?action=all&user_id=...` returns the migrated inbox
  - `GET https://directsponsor.net/chat-widget-frame.php` returns HTML with iframe headers; loading with a DS JWT shows the user identity
  - open `https://directsponsor.net/chat.html` as guest and logged-in user; send a message; check `/tip`/`/help`/`/online`
  - check DS pages' floating chat button loads the new iframe (same-origin) and does not call roflfaucet.com
- [ ] Check RN1 Apache PHP error log and `userdata/chat/` file ownership after writes.
- [ ] Optional: add a test room/user note so bots do not respond to the test message before cutover. Test with the bots' usernames only after cutover; or pause bots briefly.

### Phase 4 — Cutover
- [ ] Announce a short maintenance note in the old chat.
- [ ] Final file sync: copy the latest `messages.txt`, `meta.txt`, and updated `inbox/*` from es7 to RN1 (last seconds; preserves messages sent during testing). Do not copy `online.txt`/ratelimit.
- [ ] Update Orange Pi bots:
  - backup live scripts (done in Phase 0)
  - change every `https://roflfaucet.com/api/simple-chat.php` to `https://directsponsor.net/api/simple-chat.php` in `/home/andy/roflbot/anzar_rainbot.py` (line 44) and `/home/andy/roflbot/roflbot_http.py` (lines 138, 698, 710; confirm on live file)
  - optional cosmetic: update `nous_ai.py` prompt/Referer and `.env` `CHAT_WEBSOCKET_URL` (unused)
  - `pm2 restart anzar roflbot` then `pm2 save` (do not run `pm2 update`; the two-PM2 trap is documented in roflfaucet AGENTS.md — `which pm2` is `/usr/bin/pm2` here)
  - watch `pm2 logs` / `~/.pm2/logs/{anzar,roflbot}-http-out.log` for polling success and no connection errors
  - confirm bot messages appear in `https://directsponsor.net/chat.html`; verify a normal user message gets a ROFLBot reply and rain schedule remains :30
  - update repo copies of the bot scripts to match the new URL (keep live and repo in sync; live roflbot has extra code not in repo, so do not overwrite live from repo)
- [ ] Remove chat from roflfaucet.com (decision 3) after DS is verified and bots are moved:
  - remove chat files and page/sidebar/nav links from the roflfaucet repo; rebuild and deploy (`roflfaucet/deploy.sh`)
  - optional 301 `/chat.html` → `https://directsponsor.net/chat.html`
  - keep old data + backups on es7; do not delete yet
- [ ] End-to-end checks: new message from DS page, bot reply, tip, rain, inbox/notifications, old bookmarks redirect, mobile frame at 390px width.

### Phase 5 — Cleanup after a stable period
- [ ] Confirm old es7 access logs show no calls to `/api/simple-chat.php` or `chat-widget-frame.php` from bots/browsers for several days.
- [ ] Remove chat files from roflfaucet (or leave redirects until roflfaucet.com DNS is repointed to the new FaucetPay hosted site).
- [ ] Only after chat is fully off roflfaucet.com: repoint roflfaucet.com DNS to FaucetPay (new hosted site).
- [ ] Update docs: roflfaucet `docs/chat-system.md` + `AGENTS.md`, directsponsor `AGENTS.md` (Community chat section), add changelog entries in both projects.
- [ ] Keep backups until the DS chat has run cleanly for a week.

## 5. Rollback
- Before cutover: nothing public changes; revert DS repo/deploy and remove new userdata files.
- During cutover: restore Orange Pi bot scripts from backup and `pm2 restart anzar roflbot`; restore old DS include if needed; the old es7 chat files and data stay untouched until Phase 5, so pointing clients back restores the old chat.
- DB: none, so rollback is restoring the small chat/inbox files (profiles are not moved).

## 6. Risks / gotchas
- **Profile creation / lookup:** old roflfaucet profile files are not copied. DS creates a profile from auth on the first `action=profile` call (profile page, edit-fundraiser, admin, or chat display-name lookup). `/tip username` and `@mentions` need the target to have a DS profile already, which happens once they log in/use DS; accepted.
- **Notifications path bug:** fixed in both DS API files (both now use `/var/www/directsponsor.net/userdata`); verify live during cutover.
- **Live bot copy drift:** live `roflbot_http.py` has changes not in the repo. Edit live files directly after backup; do not deploy repo copy over it.
- **DS deploy filter:** `chat/` needs explicit include in `deploy.sh`, otherwise `chat.js`/`chat-widget.css` will 404 on RN1.
- **Do not touch roflfaucet.com DNS** until chat is completely moved and FaucetPay's new site is ready.
- **Security note (not required for move):** the chat API trusts `user_id`/`username` from the request; anyone can post as `anzar`/`roflbot`. The move keeps current behavior. Later, add bot tokens or session auth and reserve bot names.

## 7. Prep done 18 Dec 2026 (NOT cut over)

- **Backups** in `~/backups/chat-move-2026-12-18/`:
  - `es7-chat-and-data.tar.gz` (337 entries: chat code, chat data, inbox, 302 profiles)
  - `rn1-userdata.tar.gz` (188 entries)
  - `orangepi-bots.tar.gz` (4 entries: live anzar, roflbot, .env, nous_ai)
  - `social-layout-end.incl` (3643 bytes, mode 444, SHA-256 `6af3bc8afb4b060d204a544ff3c17ddd6cf897dedb1592d84222f9bba136fe34`): local DS include with the temporary widget comment; backed up here because `.gitignore` excludes `site/cms/includes/`.
- **DS repo** `~/work/projects/directsponsor.net`, commit `88b92a1` (pushed to `origin/main`):
  - new `site/chat/chat.js`, `site/chat/chat-widget.css`, `site/chat-widget-frame.php`, `site/api/simple-chat.php`, `site/api/simple-notifications.php`, `site/chat.html`
  - chat data path on DS userdata (`DS_USERDATA` override), `server_id` = `directsponsor`, notifications path fixed
  - chat.js display-name lookup falls back to POST + JWT on DS; welcome text changed to DirectSponsor
  - `social-layout-end.incl` now loads `/chat-widget-frame.php?...` and links to `chat.html`; all pages rebuilt with `build.sh site`
  - `deploy.sh` includes `chat/` and `chat/**`; `styles/directsponsor-v2.css` has `.ds-chat-embed`
  - local PHP 8.3 test passed: guest poll (122 messages), notifications read, chat page/frame/JS 200, POST message writes to temp data; `php -l` clean
- **RN1 staging** (outside web root, chmod 700): `/var/www/directsponsor.net/chat-move-staging-es7-data.tar.gz` (sha256 matches local `4fb9abe5...`) and extracted copy at `/var/www/directsponsor.net/chat-move-staging/data/var/roflfaucet-data/userdata/` (132 message lines, 9 inbox files, 302 profile entries — profiles are kept in staging/backup only and must **not** be copied into live DS `userdata/profiles/`).
- **Not done at prep time:** no deploy to RN1 web root, no data copied into live DS `userdata/`, no bot changes, no roflfaucet edits/removal, no DNS changes. **Later on 18 Dec:** widget-off deploy done (§9b), and bots parked (§9a); still no chat data copied, no bot URL changes, no roflfaucet edits/removal, no DNS changes.

## 8. Cutover checklist (when Andy says go)

1. Final snapshot while old chat is live: re-tar es7 chat data, copy latest `messages.txt`, `meta.txt`, `inbox/*` into `/var/www/directsponsor.net/userdata/{chat,inbox}` (www-data writable). **Do not copy profiles**; DS creates them from auth on login/chat.
2. Deploy DS repo: `cd ~/work/projects/directsponsor.net && bash build.sh site && bash deploy.sh` (verify deploy includes chat/, chat.html, chat-widget-frame.php, api/simple-*.php). Deploy first to verify DS chat works; do not remove roflfaucet yet.
3. Verify on live DS: guest poll, login via DS JWT, send message, /tip, /help, inbox, floating chat button on a normal DS page.
4. Update Orange Pi bots: backup done; replace `https://roflfaucet.com/api/simple-chat.php` with `https://directsponsor.net/api/simple-chat.php` in live `/home/andy/roflbot/anzar_rainbot.py` (line 44) and `/home/andy/roflbot/roflbot_http.py` (lines 138, 698, 710; verify live line numbers); `pm2 restart anzar roflbot && pm2 save`; watch logs and messages. Update repo bot copies to match (do not overwrite live roflbot with stale repo).
5. Remove chat from roflfaucet.com: in `~/work/projects/roflfaucet` remove/disable chat files/links/sidebar (chat.html, chat-widget-frame.php, api/simple-chat.php, api/simple-notifications.php, chat/, nav/sidebar chat links, scripts referencing chat); deploy roflfaucet; optional 301 `/chat.html` → `https://directsponsor.net/chat.html`. Keep es7 backups.
6. Verify old site no longer offers chat, DS chat and bots run cleanly; update docs/AGENTS/changelogs for both repos; only then repoint roflfaucet.com DNS to the new FaucetPay site.

## 9. Rollback
- Before step 2, nothing live changed; revert commit or ignore staging.
- During cutover, old chat remains on es7 until step 5; restore Orange Pi bot scripts from `~/backups/chat-move-2026-12-18/orangepi-bots.tar.gz` and restart PM2; redeploy old DS pages if needed (`git revert 88b92a1` + deploy).
- Chat data is only flat files, so restoring messages/inbox is a copy from the backups; profiles stay in the backups only.

## 9a. Parking before DNS move (done 18 Dec 2026)

- Local backup: `~/backups/chat-move-2026-12-18/es7-chat-and-data-final-20261218-224521.tar.gz` (SHA-256 `bc8c5745fd3ddb2cf84e8eeece76f6bbff7cf48b1b0e5d4af77e3bacfa33933d`).
- RN1 copy: `/var/www/directsponsor.net/chat-move-staging-es7-chat-and-data-final-20261218-224521.tar.gz` (same SHA-256).
- Orange Pi PM2 processes `anzar` and `roflbot` are **stopped**; `pm2 save` saved the stopped state. Stopping posted two shutdown messages in chat, so the final snapshot above includes them. To restart later (after chat is live and bot URLs are updated): edit the live scripts to `https://directsponsor.net/api/simple-chat.php`, then `ssh orangepi5 "pm2 start anzar roflbot && pm2 save"` (check `pm2 status` and logs).
- Old chat remains readable on roflfaucet.com until DNS changes. Since bots are stopped, no new messages should appear. **No more snapshots will be taken**; Andy accepted that posts after the final snapshot can be lost.
- To make chat available later on DS: run the remaining steps in §10 (do not redo the old cutover checklist steps that are already done).

## 9b. Floating chat widget temporarily disabled on directsponsor.net (done 18 Dec 2026)

- **Include change:** in `directsponsor.net/site/cms/includes/social-layout-end.incl` (chmod 444 -> unlocked -> restored 444), the whole chat panel, button and script block is wrapped in one HTML comment. The first line is `<!-- Floating Chat Button + Panel - TEMPORARILY DISABLED 2026-12-18. Remove this outer comment to restore the chat widget.`; the closing `-->` is right after the widget `</script>`, before the sticky header script.
- **Build/deploy:** ran `bash build.sh site` (13 pages rebuilt) and `bash deploy.sh` with git commit/push skipped and deploy confirmed. No JS syntax check exists locally (node not installed); DOM check of 14 built HTML pages found 0 active chat panel/button/iframe elements.
- **Live verification:** `https://directsponsor.net/index.html` had 0 active chat panel/button/iframe, 0 `roflfaucet.com/chat` refs, and the disabled marker present. Remote live HTML files had 0 `roflfaucet.com/chat` refs. No browser visual check was done.
- **Side effect of full deploy:** the six staged chat files are now present in the live DS web root: `chat.html`, `chat-widget-frame.php`, `chat/chat.js`, `chat/chat-widget.css`, `api/simple-chat.php`, `api/simple-notifications.php`. Live DS has no `userdata/chat` or `userdata/inbox` yet, so chat has no history. The chat page can still be reached directly if someone knows the URL.
- **Inbox link disabled (18 Dec 2026):** in `directsponsor.net/site/scripts/site-utils.js`, added early `return;` lines marked `TEMPORARILY DISABLED 2026-12-18` in `loadNotifications()`, `updateNotificationUI()`, and `openNotifications()`. This stops the user-menu Inbox link and its notification badge from appearing. `bun build` syntax check passed; the file was copied directly to RN1 (`/var/www/directsponsor.net/html/scripts/site-utils.js`, owner www-data, mode 755). Live check found 3 disabled markers in the served JS, and 0 active chat widget elements / 0 roflfaucet chat refs in the live home page. The two `chat.html#inbox` lines remain as unreachable code after the returns.
- **To restore the widget later:** remove the opening marker line and closing `-->` in the include, remove the three `return;` lines in `site-utils.js`, rebuild with `bash build.sh site`, deploy with `bash deploy.sh`. Restore the widget after copying the chat/inbox data.
- **Repo state:** DS changes are committed locally as `e007724` (`Temporarily disable the DirectSponsor chat widget and inbox link.`, 15 files: `AGENTS.md`, `site/scripts/site-utils.js`, and 13 rebuilt HTML pages). Pushed to `origin/main` (`88b92a1..e007724`); local `main` matches `origin/main` and the working tree is clean. `site/cms/includes/social-layout-end.incl` is ignored by `.gitignore` (`includes/`), so the widget comment exists only in the local include file and in the committed built HTML pages.

## 10. Remaining steps later, after DNS points roflfaucet.com to FaucetPay

DNS can move now. Nothing else is required before pointing the domain away: backups are verified locally and on RN1, bots are stopped, and the DS widget is disabled.

1. **Copy chat data into live DS `userdata/`:** extract the final snapshot (or use RN1 staging) and copy `chat/messages.txt`, `chat/meta.txt`, and `inbox/*.txt` into `/var/www/directsponsor.net/userdata/{chat,inbox}`; skip `online.txt`, `ratelimit_*`, and all profiles. Set ownership `www-data:www-data` and writable perms for chat/inbox. **Do not copy profiles.** DS creates profiles from auth on login/chat.
2. **Restore the floating widget:** uncomment the block in `social-layout-end.incl`, `bash build.sh site`, `bash deploy.sh` (chat page/frame/API files are already live from the widget-off deploy). Check the DS repo changes and commit when ready.
3. **Switch and start bots:** edit live Orange Pi copies `/home/andy/roflbot/anzar_rainbot.py` (line 44) and `/home/andy/roflbot/roflbot_http.py` (lines 138, 698, 710; verify live line numbers) to `https://directsponsor.net/api/simple-chat.php`. Start them with `ssh orangepi5 "pm2 start anzar roflbot && pm2 save"` (do not run `pm2 update`), then check logs and messages. Update repo bot copies to match (do not overwrite live roflbot with stale repo).
4. **Live verification:** guest poll, DS login/JWT, first-login profile creation, message send, `/tip`, `/help`, `/online`, inbox/notifications, floating chat button loading the same-origin frame, Apache/PHP error logs, and file ownership. No live browser/UI check has been done yet.
5. **Cross-origin embed check:** before using the widget on another origin (e.g. clickforcharity.net), make `chat-widget-frame.php` expose the JWT to `chat/chat.js` (e.g. `window.DS_CHAT_JWT`) and have `chat.js` use it; currently `chat.js` reads storage from the iframe origin. Not needed for the DirectSponsor page itself.
6. **Old roflfaucet cleanup:** in the local `roflfaucet` repo remove chat files, links, sidebar/nav chat widgets, scripts referencing chat, and docs; decide whether to leave a 301 on `/chat.html`; keep es7 backups. Old chat is already unreachable via roflfaucet.com once DNS points to FaucetPay.
7. **Docs/changelog after cutover:** update roflfaucet `AGENTS.md` + `docs/chat-system.md`, finish directsponsor `AGENTS.md`/changelog entries, and keep backups until DS chat runs cleanly for a week.
