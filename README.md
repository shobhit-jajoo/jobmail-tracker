# JobMail Tracker

**Live:** https://frontend-red-eight-78.vercel.app · API: https://jobmail-tracker.onrender.com/api/health

Send job mails to recruiters from your own Gmail, let the app watch your inbox for their replies,
and get a **Telegram** message for each recruiter mail. The message carries a **one-tap link that sends a follow-up mail**.

Optional **Gemini smart mode** (each user brings their own API key and picks a model) filters out false alarms,
summarises recruiter mail and writes the follow-up from the whole conversation.

**Stack:** React (Vite) · PHP 8.3 · MongoDB · Gmail (SMTP/IMAP with an App Password) · Telegram Bot API · Google Gemini API
**Hosting (free):** Vercel (frontend) · Render (PHP API, Docker) · MongoDB Atlas (database) · cron-job.org (scheduler)

---

## How it works

```
 React (Vercel)  ──/api rewrite──►  PHP API (Render)  ──►  MongoDB Atlas
                                   │   ▲
               SMTP / Apps Script  │   │ IMAP (imap.gmail.com:993)
                     relay ▼       │   │
                               Your Gmail
                                   │
   cron-job.org ──every 5 min──► /api/cron  → scan inboxes → Telegram Bot ──► you
                                                              (follow-up link)
   Telegram ──webhook──► /api/telegram/webhook  (/start linking, /pending, /stats)
```

1. **Sign up** on the website. This is our own login (email + bcrypt password in MongoDB, short JWT access token + rotating refresh cookie), not Firebase.
   See [Login security](#-login-security).
   Logging in doesn't give mail access; that comes from step 2. "Sign in with Google" would only identify you. Reading and sending Gmail through Google
   sign-in needs *restricted* Gmail OAuth scopes, and a public app using them has to pass Google's security review. The App Password avoids that.
2. **Connect Gmail** with a Gmail App Password. The server checks it with a real IMAP login and stores it encrypted with AES-256-GCM.
3. **Link Telegram (per user)**: after logging in, *Settings → Connect Telegram* creates a one-time link `t.me/<bot>?start=<code>` for that user
   (valid 30 minutes) and offers two ways to open it: **Open Telegram app** on this computer (`tg://resolve?...`, with a Telegram Web fallback),
   or a **QR code** to scan with your phone. Pressing **Start** in Telegram ties that chat to that account, so every user gets only their own notifications.
4. **Compose**: write to a recruiter (templates, or **✨ Write with Gemini** from your resume profile) and attach your resume.
   The mail goes out from your Gmail and is saved in MongoDB with its `Message-ID`. **Attachments are never stored on the server**: see below.
5. **Tracking**: every few minutes the API reads your INBOX over IMAP. A mail counts as recruiter mail when:
   - it replies to a mail you sent (`In-Reply-To`/`References` match), or it comes from someone you emailed, **or**
   - it contains a keyword (interview, hiring, offer, shortlisted, …), and the sender isn't a no-reply address.
6. **Telegram notification**: sender, company, role, subject, time and a preview, plus a **↩️ Send follow-up mail** button.
   Clicking it opens `/api/followup/<one-time-token>`, which sends a follow-up **in the same Gmail thread** and shows a confirmation page.
   If Telegram rejects the message (for example a button URL it doesn't accept), it is resent as plain text with the links written out.
   Failed notifications are retried at the start of every scan (up to 5 times, for 3 days), and the error is stored on the mail
   (`notify_error`, `notify_button_error`). **Bounces** (mailer-daemon "address not found") are sent as *⚠️ Your mail bounced* and don't mark the mail as replied.
   **↻ Check inbox now** is on the Dashboard and the Recruiter inbox page. Automatic checks need the cron job (section 3.4).
7. **No reply after N days** (default 3): Telegram sends a reminder with the same one-tap follow-up link.
8. Bot commands: `/pending` lists mails waiting for a reply, each with a follow-up link. `/stats` shows your numbers. `/help` explains the bot.
   They appear in Telegram's **/** menu. The app sets the menu automatically (`setMyCommands`) when the webhook is registered, when someone creates a
   connect link, and when the local worker starts. To change them, edit `Telegram::COMMANDS`. You can also set them by hand in @BotFather → `/setcommands`.

### ✨ Gemini smart mode (optional, per user)
*Settings → Gemini smart mode*: paste a key from https://aistudio.google.com/apikey. The app lists the models your key can use
(only those that support `generateContent`; embedding and image models are hidden), and you choose one. *Flash* models are fast and cheap.
The key is stored encrypted. **Test with sample mails** runs one interview invite and one shopping "Congratulations! offer" through the model.

When smart mode is on:
- **Buzzword check.** A mail that matched only keywords (offer, recruit, congratulations, selected, …) goes to Gemini first.
  If Gemini says it isn't genuine hiring mail (newsletter, job-alert digest, shop "offer", spam), it is kept under **Recruiter inbox → Filtered by Gemini** and is **not** sent to Telegram.
  The **Not spam** button moves it back. Replies to your own mails are always notified; Gemini only adds information to them.
- **One Gemini call per mail** returns: category (interview, offer, assessment, rejection, …), confidence, a 1–2 sentence summary, whether a reply is expected, and a **follow-up draft** written from the whole context (your original mail, their message).
- **Telegram** shows the category, the summary and a preview of the draft. The **↩️ Send this follow-up** button sends exactly the previewed text.
- **No-reply reminders** contain a nudge that Gemini drafts from your original mail.
- In the dashboard, the follow-up dialog shows "✨ Drafted by Gemini". You can type what to change ("say I'm free Monday after 3pm") and click **Regenerate**.
- **Safety nets.** If Gemini fails or times out, the mail is still notified as before (the error is shown in the inbox). The prompt tells the model that
  mail text is untrusted data and that it must not invent dates, salary or availability (it writes placeholders like `[your availability]`). Always read the draft before sending.

### 📄 Resume profile (Gemini)
*Settings → Resume profile → Choose & scan resume* (PDF, DOCX or TXT, up to 5 MB). The file is sent to Gemini once (PDFs as a document,
DOCX/TXT as extracted text) and then discarded. Only the extracted **profile** is saved: headline, summary, location, every skill,
experience (organization, role, period, highlights), **projects** (summary, tech stack, every stated metric such as "137 automated tests" or
"88% line coverage", repo links, why the project is relevant to your target roles), education (degree, institution, CGPA, period),
achievements, certifications, labelled links (portfolio / LinkedIn / GitHub) and target roles. Phone number, email and street address are
deliberately **not** extracted. The extraction prompt runs at temperature 0 with strict rules: only what is literally written, no added
technologies, numbers copied exactly. Check the result anyway and remove anything wrong in the Skills box. You can edit the profile and add **notes for Gemini** ("available from June 2027").
The profile and notes go into **every Gemini prompt that writes text**: follow-up drafts, reply drafts in the Telegram message, reminder nudges,
and *Compose → Write with Gemini*. So drafts mention your real skills and projects. The prompt tells Gemini to use only facts from the profile.

### 📎 Attachments stay on your computer
A web page can't open a file by its path (`C:\...\resume.pdf`); browsers forbid that. So the app remembers your resume **in your browser**:
- **Chrome / Edge**: it keeps a *file handle* (File System Access API) in IndexedDB. That's a pointer to the file on your disk, so the
  **latest version** is read each time you send. The browser may ask once per visit to allow reading the file.
- **Firefox / Safari**: no file handles, so a copy is kept in this browser's IndexedDB.

When you send, the file goes through the API straight to Gmail and is **not stored** on the server or in MongoDB (only its name is
saved with the mail). *Attach a different file once* sends any other file for a single mail. Follow-ups sent from the Telegram one-tap
link have no attachment, because the server never has the file.

### 🔐 What is stored, and how
| data | where | how |
|---|---|---|
| login password | MongoDB `users.password_hash` | bcrypt hash, can't be reversed |
| Gmail App Password | `users.gmail.app_password_enc` | AES-256-GCM encrypted with `APP_KEY` (server env only) |
| Gemini API key | `users.ai.key_enc` | AES-256-GCM encrypted with `APP_KEY`; never sent back to the browser |
| refresh tokens | `sessions.refresh_hash` | SHA-256 hash only |
| Telegram | `users.telegram` | chat id + username (not secret: they only identify the chat). The **bot token** is only in the server env |
| resume profile | `users.profile` | plain text (it's what goes into prompts); no phone, email or address |
| resume file / attachments | nowhere on the server | stay on your computer (see above) |
| sent mails, detected replies | `emails`, `replies` | plain text, filtered by user id |

### 🔐 Login security
- **Passwords** are hashed with bcrypt. Rules: at least 8 characters with a letter and a number, max 72, not containing your email name.
  The login check takes the same time whether or not the email exists.
- **Two tokens.** A 15-minute **access token** (JWT) lives only in the page's memory, never in localStorage.
  A **refresh token** lives in an `HttpOnly`, `SameSite=Strict` cookie that JavaScript can't read. It is limited to `/api/auth`, stored
  only as a SHA-256 hash in MongoDB, and **rotated on every use**. Replaying an old refresh token ends the session (theft detection).
  Two tabs refreshing at once get a 30-second grace window.
- **One active session.** Logging in on another device or browser ends the old session. Each request checks the session in MongoDB, and the
  open page asks the server every 30 s (and when the tab regains focus), so the old page goes to the login screen with
  *"You were logged out because your account was signed in on another device or browser."*
- **Inactivity logout** after 30 minutes. A "Still there?" dialog appears one minute before. Activity in any tab counts for all tabs.
  The server enforces the same limit, so a closed or sleeping laptop is logged out too.
- **Max session length** is 7 days, after which you log in again.
- **Logging out in one tab logs out all tabs** of that browser (BroadcastChannel).
- **Brute-force protection.** After 5 wrong passwords for one email from one network (or 20 from anywhere) in 15 minutes, login is paused for 15 minutes.
  Sign-ups are limited to 10 per hour per network.
- **Telegram security alerts** (if linked): new login, password changed, login paused after failed attempts, session ended for token reuse.
- **Settings → Security** shows recent sign-ins (browser, IP, status) and lets you **change your password**, which logs out every other session.
- **Headers.** The API sends `nosniff`, `X-Frame-Options: DENY`, `no-referrer`, `Cache-Control: no-store`, a strict CSP and HSTS on HTTPS.
  Vercel serves the app with a CSP and the same protections (`frontend/vercel.json`).
- **CSRF.** The cookie endpoints (`/api/auth/refresh`, `/logout`) require an `X-Requested-With: jobmail` header and a SameSite=Strict cookie.
  Every other endpoint uses the `Authorization` header, which browsers never send on their own.
- The timings can be changed with the env vars `ACCESS_TOKEN_MINUTES`, `SESSION_IDLE_MINUTES` and `SESSION_MAX_DAYS`.

### MongoDB collections

| collection | what it stores |
|---|---|
| `users` | name, email, password hash, Gmail address + encrypted App Password, Telegram chat id, settings (templates, keywords, reminder days, mail transport), `ai` (encrypted Gemini key, model, enabled), `profile` (resume metadata + notes) |
| `emails` | each mail sent to a recruiter: to, company, role, subject, body, Message-ID, status (`sent` / `followed_up` / `replied`), follow-ups[] |
| `replies` | each detected recruiter mail: from, subject, body, match type (`reply` / `keyword`), linked email, `ai` verdict (category, summary, follow-up draft…), `ignored` (filtered by Gemini) |
| `followup_tokens` | the one-time tokens behind the Telegram follow-up links, plus the exact draft each link sends |
| `sessions` | one per login: user, refresh-token hash (+ previous hash), created / last seen / expires, IP, browser, ended reason. Removed after expiry (TTL index) |
| `rate_limits` | failed-login and sign-up counters (keys are hashed). Removed automatically (TTL index) |

### API endpoints

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/api/auth/register`, `/api/auth/login` | – | account; returns a 15-min access token + sets the refresh cookie; ends other sessions |
| POST | `/api/auth/refresh` | cookie + `X-Requested-With` | new access token, rotates the refresh cookie |
| POST | `/api/auth/logout` | cookie / JWT | ends the session, clears the cookie |
| GET | `/api/auth/session?active=1` | JWT | heartbeat: 401 with `code` (`session_signed_in_elsewhere`, `session_idle`, …) when the session ended |
| GET | `/api/auth/sessions` | JWT | recent sign-ins for Settings → Security |
| POST | `/api/auth/password` | JWT | change password (`current_password`, `new_password`); ends other sessions |
| GET | `/api/me` | JWT | current user |
| PUT | `/api/settings` | JWT | templates, keywords, reminder days, transport |
| POST | `/api/gmail/connect` · `/disconnect` · `/test-relay` | JWT | Gmail connection |
| POST/GET | `/api/telegram/link` · `/status` · `/unlink` · `/test` | JWT | Telegram linking |
| GET/POST | `/api/emails` | JWT | list (filter `status`, search `q`) / send (multipart, optional `attachment`) |
| GET/DELETE | `/api/emails/{id}` | JWT | mail with its replies and follow-ups |
| GET/POST | `/api/emails/{id}/followup` | JWT | preview (`?fresh=1&hint=…` regenerates with Gemini) / send follow-up |
| GET | `/api/inbox`, `/api/inbox/{id}` | JWT | detected recruiter mails (`?filtered=1` = mails Gemini filtered out) |
| GET/POST | `/api/inbox/{id}/followup` | JWT | follow-up to a detected mail (same params) |
| POST | `/api/inbox/{id}/restore` | JWT | "Not spam": move a filtered mail back |
| POST | `/api/ai/connect` | JWT | save Gemini key (validated by listing models), returns models |
| GET / PUT | `/api/ai/models` · `/api/ai` | JWT | list models / set `model`, `enabled` |
| POST | `/api/ai/test` · `/api/ai/disconnect` | JWT | run sample mails through Gemini / remove key |
| POST | `/api/ai/compose` | JWT | draft a first mail (`to, recruiter_name, company, role, kind, hint`) → `subject, body` |
| POST | `/api/profile/resume` | JWT | multipart `resume` (PDF/DOCX/TXT ≤ 5 MB) → Gemini extracts the profile; file discarded |
| PUT / DELETE | `/api/profile` | JWT | edit (headline, summary, skills, target_roles, notes…) / delete the profile |
| POST | `/api/scan` | JWT | check my inbox now |
| GET | `/api/stats` | JWT | dashboard numbers |
| GET | `/api/followup/{token}` | token | **Telegram link**: sends the follow-up |
| POST | `/api/telegram/webhook` | secret header | Telegram updates |
| GET | `/api/cron?key=…` | CRON_KEY | scan all inboxes + reminders |
| GET | `/api/telegram/register-webhook?key=…` | CRON_KEY | one-time webhook setup |
| GET | `/api/health` | – | health check |

---

## 1. Things to create first (all free)

1. **MongoDB Atlas**: https://cloud.mongodb.com → create a free **M0** cluster.
   - *Database Access* → add a user + password.
   - *Network Access* → add `0.0.0.0/0` (Render has no fixed IP).
   - *Connect → Drivers* → copy the `mongodb+srv://…` string and put your password in it.
2. **Telegram bot**: in Telegram open **@BotFather** → `/newbot` → choose a name and a username ending in `bot`.
   Copy the **token**, and note the **username**.
3. **Gmail App Password** (each user does this on the website): Google Account → Security → turn on **2-Step Verification** →
   https://myaccount.google.com/apppasswords → create → copy the 16 letters.
4. A **GitHub** account (Render and Vercel deploy from a repo).
5. *(Optional)* a **Gemini API key** (each user adds their own on the website): https://aistudio.google.com/apikey → *Create API key*.

---

## 2. Run locally

Requirements: **PHP 8.2+** with the `mongodb`, `curl`, `openssl`, `mbstring`, `fileinfo`, `zip` extensions, **Composer**, and **Node 18+**.
(On Windows: install PHP from windows.php.net, download `php_mongodb.dll` for your PHP version from
https://downloads.php.net/~windows/pecl/releases/mongodb/ into `ext/`, and add `extension=mongodb` to `php.ini`.
Also download https://curl.se/ca/cacert.pem and set `curl.cainfo` and `openssl.cafile` to its path in `php.ini`. Otherwise
Gemini and Telegram calls fail with *"SSL certificate … unable to get local issuer certificate"*.)

```bash
# API
cd backend
composer install
cp .env.example .env        # fill MONGODB_URI, secrets, TELEGRAM_BOT_TOKEN, TELEGRAM_BOT_USERNAME
php -S localhost:8000 -t public public/index.php

# Frontend (second terminal)
cd frontend
npm install
cp .env.example .env        # keep VITE_API_URL empty: Vite proxies /api to localhost:8000
npm run dev                 # http://localhost:5173
```

Locally there is no webhook and no cron:
- **Bot commands** (`/pending`, `/stats`, `/help`): run the local worker in a third terminal, `cd backend && php bin/telegram-poll.php`.
  It long-polls Telegram, so replies arrive within a second. It also sets the bot's "/" command menu. Stop it before registering a webhook.
- Telegram linking works even without the worker, because the Settings page polls the bot (`getUpdates`) while it waits for you to press **Start**.
- Use **↻ Check inbox now** on the dashboard (or open `http://localhost:8000/api/cron?key=<CRON_KEY>`) to scan.
- Telegram doesn't accept `localhost` links as buttons, so locally the follow-up link is printed in the message text. Clicking it works on the computer running the API.

To generate secrets: `php -r "echo bin2hex(random_bytes(32));"`

---

## 3. Deploy

### 3.1 Push to GitHub
```bash
git add .
git commit -m "JobMail Tracker"
git branch -M main
git remote add origin https://github.com/<you>/jobmail-tracker.git
git push -u origin main
```

### 3.2 API on Render
1. https://render.com → **New → Blueprint** → select the repo. `render.yaml` creates the `jobmail-api` Docker service on the free plan.
   (Or **New → Web Service** → repo → *Root directory* `backend`, *Runtime* Docker, plan Free, then add the env vars below.)
2. Fill the env vars:
   - `MONGODB_URI`: the Atlas string
   - `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`: from BotFather
   - `APP_URL`: the Render URL, e.g. `https://jobmail-tracker.onrender.com`
   - `FRONTEND_URL` and `CORS_ORIGINS`: the Vercel URL from step 3.3 (set them after that step, then **Manual Deploy**)
   - `APP_KEY`: **paste the same value as in your local `backend/.env`** if local and Render use the same Atlas database. Gmail App Passwords and Gemini keys are encrypted with it, so a different key can't decrypt them. For a fresh database, any long random string works. **Never change it later.**
   - `JWT_SECRET`, `CRON_KEY`, `TELEGRAM_WEBHOOK_SECRET` are generated by the blueprint.
3. When it is live, `https://<api>/api/health` should return `{"status":"ok","db":"ok",...}`.
4. **Register the Telegram webhook** once by opening this in a browser:
   `https://<api>/api/telegram/register-webhook?key=<CRON_KEY>`. The result should show `"ok":true`.

### 3.3 Frontend on Vercel
1. https://vercel.com → **Add New → Project** → import the repo.
2. **Root Directory:** `frontend`. Framework is detected as Vite.
3. **Leave `VITE_API_URL` empty.** `frontend/vercel.json` rewrites `/api/*` to `https://jobmail-tracker.onrender.com/api/*`.
   **If your Render URL is different, edit that line in `vercel.json`.** Going through the rewrite keeps the app and the API on one site,
   so the HttpOnly login cookie is first-party and works in every browser, Safari included.
   (Calling Render directly with `VITE_API_URL` also works, but then set `COOKIE_SAMESITE=None` on Render. Some browsers block such
   third-party cookies, which logs users out every 15 minutes.)
4. Deploy. Then copy the Vercel URL into Render's `FRONTEND_URL` and `CORS_ORIGINS`, and redeploy the API.

### 3.4 Scheduler (checks inboxes and keeps the free API awake)
https://cron-job.org → create a free account → **Create cronjob**:
- URL: `https://<api>/api/cron?key=<CRON_KEY>`
- Every **5 minutes**, request timeout 60s or more.

### 3.5 ⚠️ Sending mail on Render's free plan
Render's **free** web services **block outbound SMTP** (ports 25/465/587), so the API can't reach `smtp.gmail.com` there.
Reading mail over IMAP (port 993) is not affected. You have two options:

- **Free: Apps Script relay.** Each user deploys `backend/relay/Code.gs` as a Google Apps Script web app in their own Google account. The steps are at the top of that file and take about 5 minutes.
  Then on the website: **Settings → How mail is sent → Apps Script relay**, paste the URL and secret, **Save**, **Test relay**.
  The API builds the complete mail and the relay sends it with the Gmail API over HTTPS. It still goes out from your own Gmail, in the right thread.
- **Paid:** upgrade the Render service to *Starter*, where SMTP 587 is allowed, and keep "Gmail SMTP".

Locally, "Gmail SMTP" usually works with no extra setup. The API tries port **465** first, then **587**, with a 12-second timeout each
(`SMTP_PORTS` overrides the order). **Some networks block both**, many campus/hostel Wi-Fi networks among them. You'll see
*"Could not reach Gmail's mail server (tried port 465 and 587)"*. Then use the Apps Script relay (it only needs HTTPS) or another network
such as a phone hotspot. To check a network in PowerShell: `Test-NetConnection smtp.gmail.com -Port 465`.

---

## 4. Demo script (for the evaluation)
1. Register → Settings: connect Gmail, link Telegram (a welcome message arrives in the bot).
2. Compose a mail to a second email address you own (it plays the recruiter), with your resume attached.
3. From that second address, **reply** to the mail.
4. Wait for the cron, or click **Check inbox now**. Telegram shows "📬 Recruiter replied!" with the details.
5. Tap **↩️ Send follow-up mail** in Telegram. A confirmation page opens, and the follow-up appears in the same Gmail thread.
6. Open the dashboard: the stats, the mail's status (**Replied**) and the full conversation thread are updated.
7. In the bot, send `/pending` and `/stats`.
8. **Smart mode:** in Settings add a Gemini key, pick a model, and click **Test with sample mails**. Then send yourself a promo mail ("Congratulations! Special offer…") and a fake interview invite from your second address.
   The promo ends up under *Filtered by Gemini* with no Telegram message. The invite arrives on Telegram with a category, a summary and a ready Gemini draft that the button sends.

## Project structure
```
backend/                 PHP API
  public/index.php       routes (front controller) + .htaccess
  src/Auth.php           register / login (lockout, password rules) / change password / current-user guard
  src/Session.php        sessions: access JWT + rotating refresh cookie, one active session, idle timeout
  src/RateLimit.php      failed-login / sign-up counters with lockout
  src/Settings.php       settings, Gmail connect, templates
  src/MailService.php    sending: Gmail SMTP or Apps Script relay (PHPMailer)
  src/InboxScanner.php   IMAP inbox scan + recruiter detection
  src/Telegram.php       Bot API, webhook commands, chat linking
  src/Notifier.php       Telegram notification messages (Gemini summary + draft preview)
  src/Gemini.php         Gemini smart mode: model list, triage, follow-up / application drafts, resume extraction, profileContext()
  src/Profile.php        resume scan (PDF inline / DOCX text), profile edit/delete
  src/FollowUp.php       follow-up drafts, one-time links
  src/Emails.php         sent mails / inbox REST handlers
  src/Stats.php, Cron.php, Db.php, Crypto.php, Http.php, Router.php, Env.php
  relay/Code.gs          optional Google Apps Script mail relay
  Dockerfile             PHP 8.3 + Apache + mongodb extension
frontend/                React + Vite
  src/pages/             AuthPage, Dashboard, Compose, Emails, EmailDetail, Inbox, Settings
  src/components/        Layout, shared UI (badges, follow-up dialog)
  src/api.js, auth.jsx   API client + auth context
  src/resumeStore.js     remembers the resume on this computer (file handle or IndexedDB copy)
render.yaml              Render blueprint
```

---

## Status
- ✅ Built and tested locally: auth, compose + attachment, reply/keyword detection, follow-up drafts, the one-tap Telegram link, reminders, dashboard.
- ✅ Gemini smart mode tested against a local fake Gemini API and a fake Telegram API: promo filtered, interview confirmed with summary and draft, link sends the previewed draft, regenerate with a hint, falls back when Gemini fails.
- ✅ Login security tested with curl and in Chrome: refresh rotation, token-reuse detection, one active session (the other page logged out
  within 30 s with the message), idle warning + logout, server-side idle, lockout after 5 failures, password change, security headers.
- ✅ Resume profile tested against a fake Gemini: PDF sent as a document, DOCX text extracted, fake PDF rejected, phone/email not stored,
  edits + notes appear in compose and triage prompts, Write with Gemini fills the form; Settings and Compose screenshotted, QR code rendered.
- ⏳ Not tested automatically: picking/re-reading the remembered resume file (the browser file dialog can't be scripted). Try it by hand in Chrome.
- ⏳ Still to check with real accounts: Gmail send/receive with a real App Password, the live Telegram bot, a **real Gemini key** (model names and answer quality), the Render deploy, the Apps Script relay.
- Developer notes, decisions and gotchas are in [CLAUDE.md](CLAUDE.md).

## Changelog
- **2026-12-15**: Telegram notifications are reliable: plain-text fallback when buttons are rejected, retry of failed ones at every scan, error stored on the mail. Bounces get their own message and don't count as replies. *Check inbox now* also on the Recruiter inbox page.
- **2026-12-15**: Frontend live on Vercel (https://frontend-red-eight-78.vercel.app). Checked in production: /api rewrite, security headers, register, Secure HttpOnly refresh cookie, refresh, logout.
- **2026-12-15**: Deployed API: https://jobmail-tracker.onrender.com (vercel.json `/api` rewrite points there).
- **2026-12-15**: First deploy prep: code on GitHub (public), `APP_KEY` in render.yaml is now entered by hand (must match the key the stored secrets were encrypted with).
- **2026-12-15**: Fixed "IMAP error: BAD Could not parse command" (inbox scan now searches by date instead of a quoted UID range).
  APP_URL / FRONTEND_URL are validated (a bad APP_URL falls back to the request host); `/api/health` lists `config_warnings`.
- **2026-12-15**: Gmail SMTP tries port 465 (implicit TLS) first, then 587 (STARTTLS), 12 s timeout each, with a clear message when a network blocks both.
- **2026-12-15**: Bot command menu (/pending, /stats, /help) is set automatically. New `backend/bin/telegram-poll.php` answers bot commands locally (long polling).
- **2026-12-15**: Resume profile is much more detailed (projects with stack, metrics, links and relevance; experience with periods; education
  with CGPA; labelled links; achievements) and extracted with strict "only what is written" rules at temperature 0. Fixed: a profile scanned
  while the dev API was pointed at the test mock contained fake data ("Shobhit Test", PHP); it was removed.
- **2026-12-15**: Resume profile: Gemini scans the resume once, only the metadata is kept, and it is added to every draft prompt (with your notes).
  New *Write with Gemini* on Compose. The resume is remembered on the user's computer (file handle / IndexedDB) and never stored on the server.
  Telegram connect offers *Open Telegram app* or a QR code for the phone. Docs: table of what is stored and how.
- **2026-12-15**: Docs: Windows PHP needs a CA bundle (`curl.cainfo`) for Gemini/Telegram HTTPS calls.
- **2026-12-15**: Login security. 15-min access token in memory plus a rotating HttpOnly refresh cookie with reuse detection.
  One active session per user (other pages are logged out with a message), 30-min inactivity logout with a warning, cross-tab logout,
  login lockout, stronger password rules, change password, recent sign-ins, Telegram security alerts, security headers and CSP.
  The frontend now calls `/api` on its own origin (Vite proxy / Vercel rewrite). Fixed "Cannot create field 'link_code' in element {telegram: null}" when connecting Telegram on a new account.
- **2026-12-15**: Gemini smart mode (per-user key and model picker, buzzword check, summaries, AI follow-up drafts in Telegram and the dashboard, "Filtered by Gemini" inbox). New buzzwords: offer, recruit, congratulations, selected. Keywords now match word starts. Real env vars now override `.env`.
- **2026-12-15**: First version: PHP API, React frontend, Telegram bot, Gmail SMTP/IMAP and Apps Script relay, Render/Vercel deploy config.
