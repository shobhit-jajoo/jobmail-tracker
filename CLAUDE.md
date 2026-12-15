# CLAUDE.md — JobMail Tracker

College project for *Internet & Web Programming*. Required stack: **React + PHP + MongoDB + Telegram bot**, deployed.
Users send mails to recruiters from their own Gmail through the site. The app watches the inbox for recruiter mail and pushes
each one to Telegram, with a one-tap link that sends a follow-up mail. Human-facing docs live in [README.md](README.md).

**Keep both files current.** When a change touches features, endpoints, env vars, deployment or gotchas, update
this file and README.md in the same change. Add a line to the Changelog at the bottom of README.md.

## Decisions (made with the user, 2026-12-15)
- Gmail access uses an **App Password**: SMTP to send, IMAP to read. No OAuth.
- Hosting: **Render** (PHP API, Docker, free) + **Vercel** (React) + **MongoDB Atlas** M0 + **cron-job.org** every 5 min.
- Recruiter detection = **replies + keywords**: thread headers or a known recipient count as a reply; otherwise keyword match (no-reply senders skipped).
- **Multi-user** with our own JWT login (not Firebase). Login ≠ mail access. Gmail access comes from the App Password; Google sign-in would
  need restricted Gmail scopes and a security review. Telegram is linked per user via a one-time `t.me/<bot>?start=<code>` deep link.
- **Gemini smart mode** (added 2026-12-15, optional, per user): the user's own API key (encrypted) and a model picked from the live model list.
  One `triage()` call per matched mail returns is_recruiter/category/confidence/summary/follow_up_needed/reason/followup_draft.
  Keyword-only matches judged "not recruiter" are stored with `ignored: true` (no Telegram; shown under "Filtered by Gemini", with a "Not spam" restore).
  Replies to the user's own mails are never hidden. Any Gemini failure falls back to the old behaviour.
- **Login security** (added 2026-12-15, user asked for "full secure"): 15-min access JWT (`sid`, `typ: access`) kept **in memory only**.
  A rotating refresh token sits in an HttpOnly SameSite=Strict cookie on `/api/auth`, stored as a sha256 hash; reusing an old one after
  the 30 s grace period ends the session. **One active session per user**: login revokes the others. Every authed request checks the
  session doc. 30-min idle logout (client warning plus server check), 7-day max. Login lockout, password rules (8+ chars, letter + digit),
  change password, recent sign-ins, Telegram security alerts.
  The frontend calls **same-origin `/api`** (Vite proxy in dev, Vercel rewrite in prod), so the cookie is first-party (Safari-safe).
- **Resume profile** (added 2026-12-15): resume → Gemini once (PDF as inline_data, DOCX via ZipArchive text, TXT) → `users.profile`.
  The file is discarded. No phone/email/address (data minimisation, decided after the user asked what is stored).
  `Gemini::profileContext()` is appended to the triage, draftFollowUp and draftApplication system prompts.
- **Attachments are never stored server-side.** The user wanted "store the path on the PC". Browsers can't read by path, so
  `frontend/src/resumeStore.js` keeps a FileSystemFileHandle in IndexedDB (Chrome/Edge: reads the live file, permission re-prompt
  needs a user gesture, so call loadResume() first thing in the submit handler) or a Blob copy (Firefox/Safari).
  Telegram one-tap follow-ups therefore have no attachment.
- **Telegram connect UI**: `tg://resolve?domain=<bot>&start=<code>` button + Telegram Web link + QR (npm `qrcode`, data-URL `<img>`).

## Deployed (2026-12-15)
- Frontend: https://frontend-red-eight-78.vercel.app (Vercel, root `frontend`). API: https://jobmail-tracker.onrender.com (Render Docker,
  created as a plain Web Service, NOT from the blueprint: Root Directory had to be set to `backend` by hand; env vars entered manually).
- Once the Telegram webhook is registered, local `bin/telegram-poll.php` and local linking polls stop working (Telegram sends to Render).

## Layout
```
backend/   PHP 8.3, no framework. public/index.php = front controller + ALL routes. src/ = App\ namespace (PSR-4)
  src/Auth.php          register/login (lockout, constant-time), changePassword, claims()/user($touch) guard, publicUser() strips secrets
  src/Session.php       sessions: start() (revokes others), refresh() (rotation + reuse detection), validate(), logout(), recent()
  src/RateLimit.php     check/hit/clear counters with lockout (hashed keys) for login, change-password, register
  src/Settings.php      settings defaults/update, Gmail connect (tests IMAP login), template fill {name}{company}{role}{my_name}
  src/MailService.php   PHPMailer 7. Transport 'smtp' (smtp.gmail.com:587) or 'relay' (POST raw MIME to Apps Script)
  src/InboxScanner.php  webklex/php-imap 6 (native socket protocol, no ext-imap). UID-incremental scan, classify(), store()
  src/FollowUp.php      draft()/send(), single-use tokens -> GET /api/followup/{token} sends + renders HTML page
  src/Telegram.php      Bot API, webhook update handler (/start <code>, /pending, /stats), poll() for local dev
  src/Notifier.php      Telegram message texts (AI category/summary + draft preview; the link token stores that exact draft).
                        Cron.php: scan all users + no-reply reminders. Stats.php, Emails.php
  src/Gemini.php        REST generateContent with responseMimeType JSON (json() takes extra parts, temperature, timeout); listModels()
                        filters to generateContent text models; triage(), draftFollowUp(), draftApplication(), extractResume(),
                        profileContext(), stripQuoted(); connect/update/test endpoints
  src/Profile.php       scan() (upload → Gemini → clean() fixed shape), update(), delete(), out()
  InboxScanner::aiCheck() runs triage between classify() and store(). FollowUp::draft() body order:
                        stored triage draft → fresh Gemini draft (allowAi) → template; returns `source`
  src/Db.php            MongoDB client (typeMap = arrays), lazy index creation guarded by a temp-file flag, Db::out() for JSON
  relay/Code.gs         Google Apps Script Gmail relay (uses the Advanced Gmail service)
  Dockerfile            php:8.3-apache + pecl mongodb + zip; listens on $PORT
frontend/  React 19 + Vite + react-router 7, plain CSS (src/index.css), no UI lib
  src/api.js (fetch wrapper; access token in a module variable, refreshSession() single-flight via Web Locks, retries once on 401)
  src/auth.jsx (context: boot via /api/auth/refresh, 30 s heartbeat, idle timer + "Still there?" modal, BroadcastChannel cross-tab logout,
  `notice` = logout reason shown on AuthPage). Settings.jsx has SecurityCard (sessions + change password)
  src/pages/ AuthPage Dashboard Compose Emails EmailDetail Inbox Settings; src/components/ Layout, ui.jsx (FollowUpDialog etc.)
render.yaml  Render blueprint (rootDir backend)     frontend/vercel.json  /api rewrite to Render (URL hard-coded!) + SPA + CSP headers
```
MongoDB collections: `users`, `emails` (outgoing; status sent|followed_up|replied, followups[]), `replies` (detected incoming,
unique on user_id+message_id), `followup_tokens`,
`sessions` (TTL on expires_at), `rate_limits` (TTL). Index set is versioned by the temp flag name `jobmail_indexes_v2` in Db.php: bump it when adding indexes.

## Commands
```bash
# backend (needs PHP 8.2+ with mongodb, curl, openssl, mbstring, fileinfo, zip)
cd backend && composer install && php -S localhost:8000 -t public public/index.php
# frontend
cd frontend && npm install && npm run dev      # build: npm run build
# bot commands locally (no webhook): long-poll worker, also sets the command menu
cd backend && php bin/telegram-poll.php
# trigger a scan/reminders locally
curl "http://localhost:8000/api/cron?key=$CRON_KEY"
```
Env vars: see `backend/.env.example` (MONGODB_URI, JWT_SECRET ≥32 chars, APP_KEY, CRON_KEY, APP_URL, FRONTEND_URL,
CORS_ORIGINS, TELEGRAM_BOT_TOKEN/USERNAME/WEBHOOK_SECRET, MAIL_TRANSPORT, APP_TIMEZONE, APP_DEBUG; optional ACCESS_TOKEN_MINUTES,
SESSION_IDLE_MINUTES, SESSION_MAX_DAYS, COOKIE_SAMESITE). Frontend: `VITE_API_URL` (keep **empty** = same origin; dev proxy target `API_PROXY_TARGET`).
Test-only overrides: `GEMINI_BASE_URL`, `TELEGRAM_API_BASE` (point at local mock servers). **Real process env vars override `.env`**
(Env::get checks getenv() first), so tests can run e.g. `MONGODB_URI=... GEMINI_BASE_URL=http://127.0.0.1:8098/v1beta php -S ...`.

### This machine (Windows)
- **PHP and Composer are NOT installed system-wide.** For testing, Claude used a portable PHP 8.3 NTS zip from windows.php.net,
  plus `php_mongodb.dll` (downloads.php.net/~windows/pecl/releases/mongodb/) and composer.phar, all in the session scratchpad.
  The scratchpad can be wiped, and antivirus once deleted php.exe. Re-download when needed.
  **php.ini must set `curl.cainfo` and `openssl.cafile` to a CA bundle** (https://curl.se/ca/cacert.pem). Without it every curl HTTPS call
  (Gemini, Telegram sendMessage, relay) fails with "unable to get local issuer certificate (20)". The Docker image doesn't need this.
  Extensions to enable: curl, openssl, mbstring, fileinfo, zip, mongodb.
- No Docker and no local MongoDB. `mongodb-memory-server` (npm) works as a throwaway mongod: the binary download is ~600 MB and slow.
- Chrome is installed. `puppeteer-core` pointed at `C:/Program Files/Google/Chrome/Application/chrome.exe` works for screenshots.

## Gotchas (learned the hard way)
- **Render free tier blocks outbound SMTP 25/465/587.** That's why the Apps Script relay exists. IMAP 993 is fine.
  **The user's own Wi-Fi (Windows dev machine) also blocks 465 and 587** (IPv4 + IPv6, checked 2026-12-15; 443 and 993 open), so local
  sending needs the relay too, or a hotspot. MailService tries SMTP_PORTS (default 465,587) and only moves on after a *connection* error.
- **webklex strips `<>`** from message_id / in_reply_to / references. InboxScanner::extract() re-wraps them; stored ids always include `<>`.
- The webklex lock needs **ext-zip**. The official php image lacks it (the Dockerfile installs it).
- Composer blocks phpmailer <7.4 and php-jwt <7 (security advisories). Keep the majors at ^7.
- Telegram rejects `localhost` URLs in inline buttons: Telegram::send() moves such links into the message text.
- **Never rotate APP_KEY** in production. Gmail app passwords are encrypted with it (AES-256-GCM).
- **Never use `whereUid("n:*")`**: webklex quotes it (`UID "n:*"`) and Gmail answers "BAD Could not parse command". The scanner searches
  `SINCE (gmail.last_ok_scan_at - 1 day)` (first scan: connected_at - 2 days) and still skips uid <= last_uid and stored message ids.
- **APP_URL / FRONTEND_URL must be real http(s) URLs.** On 2026-12-15 Render had APP_URL set to a Windows path to `.env` and no FRONTEND_URL,
  so Telegram links were `C:\...\.env/api/followup/...` and `http://localhost:5173/...` (buttons rejected, links not clickable).
  `Env::isWebUrl()` now validates; a bad APP_URL falls back to the request host. `/api/health` returns `config_warnings`.
- The follow-up link is a GET that sends mail. The token is claimed atomically (used_at) before sending and released on failure.
- Telegram linking in local dev: /api/telegram/status calls getUpdates only when no webhook is set.
  Bot commands locally need `bin/telegram-poll.php` running (getUpdates long poll, 25 s). Only ONE getUpdates consumer at a time: a
  concurrent call gets 409 Conflict. The Settings linking poll may hit that while the worker runs; harmless, the worker handles /start.
  The offset lives in sys_get_temp_dir()/jobmail_tg_offset and is written after each update. Command menu: Telegram::COMMANDS +
  ensureCommands() (temp-file flag; called by createLink, register-webhook, the worker).
- Gemini docs (Dec 2026) moved to aistudio.google.com and now feature the newer **Interactions API** (`POST /v1beta/interactions`,
  `response_format`). We deliberately use `models/{id}:generateContent` + `generationConfig.responseMimeType` and only offer models whose
  `supportedGenerationMethods` contains generateContent. If Google retires generateContent, switch `Gemini::json()` to Interactions.
  Model names change fast (gemini-3.x/4-*): never hard-code one; `defaultModel()` prefers a non-preview "flash".
- Gemini answers may be wrapped in ```json fences and contain `thought: true` parts: `Gemini::json()` strips both.
- Keywords match at word **start** (`\bkw`), so "recruit" hits "recruiter". Broad buzzwords are fine only because Gemini double-checks them.
- Already-stored message ids are skipped **before** calling Gemini (no paying twice).
- On Windows, `TaskStop` on a backgrounded `npx vite` can leave the node child running on :5173. Kill it by PID (`netstat -ano`).
- Vite and `php -S localhost` listen on IPv6 `[::1]` only. Headless Chrome (puppeteer) sometimes tries 127.0.0.1 and gets random
  ERR_CONNECTION_REFUSED on modules (blank page): use `http://[::1]:5173` in scripts. Also give puppeteer a unique `userDataDir`.
  Editing vite.config.js makes a running Vite restart itself, sometimes into a broken state: restart it by hand.
- **MongoDB can't `$set` a dotted path inside a null field** ("Cannot create field 'x' in element {telegram: null}"). New users have
  `gmail/telegram/ai: null`: write the whole sub-document (see Telegram::createLink).
- Session::start() must run before any output: it calls setcookie(). Http::json() sets headers, so never echo in handlers.
- Local php.ini from php.ini-development has upload_max_filesize=2M: raise it to 8M / post_max_size 10M (Dockerfile already does).
- Headless Chrome against the **Vite dev server** randomly fails module loads here (ERR_CONNECTION_REFUSED / ERR_NETWORK_ACCESS_DENIED,
  blank page). For screenshots use `npm run build && npx vite preview --port 4173` (same /api proxy) at `http://[::1]:4173`.
  Adding an npm dependency makes Vite re-optimise and reload the page mid-test.
- **Never point the API the user is using (localhost:8000) at a mock** (GEMINI_BASE_URL etc.). On 2026-12-15 the user scanned
  their real resume during a mock test and got the mock's fake profile ("Shobhit Test", PHP). Run mocks on a *second* PHP server
  (e.g. :8001 with API_PROXY_TARGET for a second Vite / preview) and use throwaway accounts.
- Profile shape (v2): links [{label,url}], experience [{organization, role, period, highlights}], projects [{name, summary, stack,
  metrics [{value, context}], links, relevance}], education [{degree, institution, score, period}], achievements. clean() also maps
  the old keys (title/company, description, year, backend_relevance) and plain-string education.
- The Claude Code safety check sometimes flags inline `node -e`/heredoc JS as a dangerous `rm`. Write test scripts to files instead.
- Notifier::deliver() records notified / notify_error / notify_button_error / notify_attempts on each reply; retryPending() runs at the
  start of InboxScanner::scan(). On 2026-12-15 the user's first live recruiter reply was detected but `notified: false`: the cause was
  unknown because only error_log had it (Render logs). Check `notify_button_error` on that reply after the next scan.
- Inbox scans only happen via /api/cron (cron-job.org) or "Check inbox now"; without the cron job nothing is detected automatically.
- Telegram::send() takes a timeout; security alerts use 4 s so login never hangs on Telegram.
- `/api/telegram/status` polls getUpdates, and Settings calls it every 3 s while linking. Each call counts as activity (touches the session).

## Testing done (2026-12-15)
- **Verified:** all REST endpoints with curl; classify/store/draft/relay via a PHP harness (17/17 checks pass); mail extraction from a raw
  Gmail-style MIME message; the one-tap link (sent, then "Already sent", then 404); multipart attachment checks; a real IMAP connection to Gmail
  (fails as expected with fake creds); all pages screenshotted in Chrome; a register flow in the browser.
- **Gemini smart mode:** 18/18 checks pass against local mocks (fake Gemini :8098, fake Telegram :8097, fake relay :8099):
  model list filtering + default pick, bad key error, fenced JSON parsing, promo filtered (ignored, no Telegram), interview confirmed with
  summary + draft in the Telegram text, link token sends the previewed draft via the relay, regenerate with a hint, AI-off → template,
  Gemini error → still notified, reminder nudge drafted by Gemini; HTTP: inbox `?filtered=1`, restore, stats. UI screenshotted.
- **Login security** (curl + puppeteer, two browser contexts against Atlas): weak password rejected, cookie is HttpOnly on /api/auth,
  refresh without header → 403, rotation, old cookie in grace OK / after 32 s → session ended (token_reuse), login on B ended A
  (A's page went to /login in ~25 s with the message), idle warning modal + "Stay logged in", client idle logout, server idle (aged
  last_seen_at), lockout on the 6th wrong password, change password keeps the current session, logout → 401 session_logout, headers present,
  no token in localStorage, `document.cookie` empty. Test users were deleted afterwards.
- **Resume / compose / Telegram QR** (fake Gemini on :8098 logging requests): before-Gemini error, fake PDF rejected, PDF sent as
  inline_data, DOCX text extracted, phone/email dropped, profile edit, profile + notes present in compose and triage prompts, Gemini key
  stored only as key_enc (raw doc check), UI screenshots. **Not automated:** the file picker / remembered handle (needs a human click).
- **Not yet verified with real accounts:** an actual Gmail send/receive, the real Telegram bot/webhook, a **real Gemini key** (model ids, JSON
  quality, latency), the Docker build on Render, the Apps Script relay.
- There is no automated test suite in the repo yet. The test scripts lived in the scratchpad.

## Conventions
- Errors: throw `HttpError(status, message)`; Router turns it into `{"error": ...}` JSON. Handlers return arrays (→ JSON).
- Every query on user data must filter by `user_id` (multi-user isolation).
- Frontend: plain CSS variables in index.css (paper/navy/amber theme, Instrument Serif + IBM Plex). No Tailwind.
- Git: public repo https://github.com/shobhit-jajoo/jobmail-tracker, branch `main` (first push 2026-12-15). `.env`, `vendor/`,
  `node_modules/`, `dist/` are ignored. Local dev and Render share ONE Atlas DB, so Render's APP_KEY must equal the local one (render.yaml: sync false).
