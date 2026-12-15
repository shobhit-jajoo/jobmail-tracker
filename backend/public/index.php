<?php
declare(strict_types=1);

/*
 * JobMail Tracker API — front controller.
 * Local dev:  php -S localhost:8000 -t public public/index.php
 */

use App\Auth;
use App\Cron;
use App\Db;
use App\Emails;
use App\Env;
use App\FollowUp;
use App\Gemini;
use App\Http;
use App\HttpError;
use App\InboxScanner;
use App\Router;
use App\Session;
use App\Settings;
use App\Stats;
use App\Telegram;

require __DIR__ . '/../vendor/autoload.php';

Env::load(dirname(__DIR__));
date_default_timezone_set('UTC');
Http::cors();
Http::securityHeaders();

$r = new Router();

/** ?hint=... from the follow-up dialog ("mention I'm free Monday"). */
function draftHint(): ?string
{
    $h = trim((string) ($_GET['hint'] ?? ''));
    return $h === '' ? null : mb_substr($h, 0, 500);
}

function draftResponse(array $d): array
{
    return ['to' => $d['to'], 'subject' => $d['subject'], 'body' => $d['body'], 'source' => $d['source'], 'ai_error' => $d['ai_error']];
}

// ---------- public ----------
$r->add('GET', '/', fn() => ['name' => 'JobMail Tracker API', 'status' => 'ok']);
$r->add('GET', '/api/health', function () {
    Db::col('users')->estimatedDocumentCount();
    $warnings = Env::urlWarnings();
    return ['status' => 'ok', 'db' => 'ok', 'telegram' => Telegram::enabled()] + ($warnings ? ['config_warnings' => $warnings] : []);
});
$r->add('POST', '/api/auth/register', fn() => Auth::register(Http::input()));
$r->add('POST', '/api/auth/login', fn() => Auth::login(Http::input()));
// refresh cookie -> new access token (rotates the cookie); logout ends the session
$r->add('POST', '/api/auth/refresh', fn() => Session::refresh());
$r->add('POST', '/api/auth/logout', fn() => Session::logout());

// one-tap follow-up link from Telegram
$r->add('GET', '/api/followup/{token}', fn($token) => FollowUp::handleLink($token));

// Telegram webhook (secured with the secret_token header set during setWebhook)
$r->add('POST', '/api/telegram/webhook', function () {
    $secret = Env::get('TELEGRAM_WEBHOOK_SECRET');
    if ($secret && !hash_equals($secret, $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')) {
        throw new HttpError(403, 'Forbidden');
    }
    $update = json_decode(file_get_contents('php://input') ?: '', true);
    if (is_array($update)) {
        try {
            Telegram::handleUpdate($update);
        } catch (\Throwable $e) {
            error_log('Telegram update failed: ' . $e->getMessage()); // still 200, so Telegram doesn't retry forever
        }
    }
    return ['ok' => true];
});

// scheduler endpoints (protected by CRON_KEY)
$r->add('GET', '/api/cron', fn() => Cron::run());
$r->add('POST', '/api/cron', fn() => Cron::run());
$r->add('GET', '/api/telegram/register-webhook', function () {
    if (!hash_equals(Env::require('CRON_KEY'), (string) ($_GET['key'] ?? ''))) {
        throw new HttpError(403, 'Bad key');
    }
    $params = ['url' => Env::appUrl() . '/api/telegram/webhook', 'allowed_updates' => ['message']];
    if ($s = Env::get('TELEGRAM_WEBHOOK_SECRET')) {
        $params['secret_token'] = $s;
    }
    $res = Telegram::api('setWebhook', $params);
    Telegram::ensureCommands(true);
    return ['setWebhook' => $res, 'info' => Telegram::api('getWebhookInfo')['result'] ?? null];
});

// ---------- authenticated ----------
$r->add('GET', '/api/me', fn() => ['user' => Auth::publicUser(Auth::user())]);
// heartbeat: tells an open page if its session ended (login elsewhere, idle). ?active=1 = the user was active.
$r->add('GET', '/api/auth/session', function () {
    Auth::user(($_GET['active'] ?? '') === '1');
    return ['ok' => true, 'idle_minutes' => Session::idleMinutes()];
});
$r->add('GET', '/api/auth/sessions', function () {
    $u = Auth::user();
    return ['sessions' => Session::recent($u, (string) Auth::$sid), 'idle_minutes' => Session::idleMinutes(),
        'password_changed_at' => Db::date($u['password_changed_at'] ?? null)];
});
$r->add('POST', '/api/auth/password', fn() => Auth::changePassword(Auth::user(), Http::input()));
$r->add('PUT', '/api/settings', fn() => ['user' => Settings::update(Auth::user(), Http::input())]);
$r->add('POST', '/api/gmail/connect', fn() => ['user' => Settings::connectGmail(Auth::user(), Http::input())]);
$r->add('POST', '/api/gmail/disconnect', fn() => ['user' => Settings::disconnectGmail(Auth::user())]);
$r->add('POST', '/api/gmail/test-relay', function () {
    $s = Settings::of(Auth::user());
    if (empty($s['relay_url']) || empty($s['relay_secret'])) {
        throw new HttpError(422, 'Save the relay URL and secret first.');
    }
    return \App\MailService::relayCall($s, ['action' => 'ping']);
});

$r->add('POST', '/api/telegram/link', fn() => Telegram::createLink(Auth::user()));
$r->add('GET', '/api/telegram/status', function () {
    Telegram::poll(); // local dev without webhook
    return ['user' => Auth::publicUser(Auth::user())];
});
$r->add('POST', '/api/telegram/unlink', function () {
    $u = Auth::user();
    Db::col('users')->updateOne(['_id' => $u['_id']], ['$set' => ['telegram' => null]]);
    return ['user' => Auth::publicUser(Db::col('users')->findOne(['_id' => $u['_id']]))];
});
$r->add('POST', '/api/telegram/test', function () {
    $u = Auth::user();
    if (empty($u['telegram']['chat_id'])) {
        throw new HttpError(422, 'Telegram is not connected.');
    }
    $res = Telegram::send($u['telegram']['chat_id'], "🧪 <b>Test message</b>\nYour JobMail Tracker notifications are working!");
    if (empty($res['ok'])) {
        throw new HttpError(502, 'Telegram error: ' . ($res['description'] ?? 'unknown'));
    }
    return ['ok' => true];
});

$r->add('GET', '/api/stats', fn() => Stats::forUser(Auth::user()));
$r->add('GET', '/api/emails', fn() => Emails::list(Auth::user()));
$r->add('POST', '/api/emails', fn() => Emails::create(Auth::user()));
$r->add('GET', '/api/emails/{id}', fn($id) => Emails::get(Auth::user(), $id));
$r->add('DELETE', '/api/emails/{id}', fn($id) => Emails::delete(Auth::user(), $id));
$r->add('GET', '/api/emails/{id}/followup', function ($id) {
    return draftResponse(FollowUp::draft(Auth::user(), Db::id($id), null, true, draftHint(), isset($_GET['fresh'])));
});
$r->add('POST', '/api/emails/{id}/followup', function ($id) {
    return FollowUp::send(Auth::user(), Db::id($id), null, Http::str(Http::input(), 'body'));
});

$r->add('GET', '/api/inbox', fn() => Emails::inbox(Auth::user()));
$r->add('GET', '/api/inbox/{id}', fn($id) => Emails::reply(Auth::user(), $id));
$r->add('GET', '/api/inbox/{id}/followup', function ($id) {
    return draftResponse(FollowUp::draft(Auth::user(), null, Db::id($id), true, draftHint(), isset($_GET['fresh'])));
});
$r->add('POST', '/api/inbox/{id}/restore', fn($id) => Emails::restore(Auth::user(), $id));

// ---------- Gemini smart mode ----------
$r->add('POST', '/api/ai/connect', fn() => Gemini::connect(Auth::user(), Http::input()));
$r->add('GET', '/api/ai/models', fn() => Gemini::models(Auth::user()));
$r->add('PUT', '/api/ai', fn() => Gemini::update(Auth::user(), Http::input()));
$r->add('POST', '/api/ai/disconnect', fn() => Gemini::disconnect(Auth::user()));
$r->add('POST', '/api/ai/test', fn() => Gemini::test(Auth::user()));
$r->add('POST', '/api/ai/compose', function () {
    $u = Auth::user();
    if (empty($u['ai']['key_enc'])) {
        throw new HttpError(422, 'Add your Gemini API key in Settings first.');
    }
    return Gemini::draftApplication($u, Http::input());
});

// resume profile (the file goes to Gemini and is discarded; only the metadata is kept)
$r->add('POST', '/api/profile/resume', fn() => \App\Profile::scan(Auth::user()));
$r->add('PUT', '/api/profile', fn() => \App\Profile::update(Auth::user(), Http::input()));
$r->add('DELETE', '/api/profile', fn() => \App\Profile::delete(Auth::user()));
$r->add('POST', '/api/inbox/{id}/followup', function ($id) {
    return FollowUp::send(Auth::user(), null, Db::id($id), Http::str(Http::input(), 'body'));
});

$r->add('POST', '/api/scan', function () {
    $u = Auth::user();
    $res = InboxScanner::scan($u);
    $res['reminders'] = \App\Cron::reminders(Db::col('users')->findOne(['_id' => $u['_id']]));
    return $res + ['user' => Auth::publicUser(Db::col('users')->findOne(['_id' => $u['_id']]))];
});

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$r->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
