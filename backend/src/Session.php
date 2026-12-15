<?php
declare(strict_types=1);

namespace App;

use Firebase\JWT\JWT;
use MongoDB\BSON\UTCDateTime;

/**
 * Login sessions (collection `sessions`).
 *
 * - Short-lived **access token** (JWT, ACCESS_TOKEN_MINUTES, default 15) sent as "Authorization: Bearer".
 *   The frontend keeps it in memory only. It carries `sid`, and every request checks that session in MongoDB,
 *   so a revoked session stops working immediately, not when the JWT expires.
 * - Long-lived **refresh token** (random, stored only as a SHA-256 hash) in an HttpOnly, SameSite=Strict cookie
 *   limited to /api/auth. JavaScript cannot read it. It is rotated on every refresh. If an old one is replayed
 *   after the grace period, the session is ended (token theft).
 * - **One active session per user**: logging in ends the user's other sessions (reason signed_in_elsewhere).
 * - **Idle timeout** (SESSION_IDLE_MINUTES, default 30) and **max lifetime** (SESSION_MAX_DAYS, default 7).
 */
final class Session
{
    public const COOKIE = 'jobmail_refresh';
    private const COOKIE_PATH = '/api/auth';
    /** Two tabs may refresh at the same moment with the same cookie. A just-rotated token is accepted this long. */
    private const REUSE_GRACE = 30;
    /** last_seen_at is written at most this often (seconds), to keep writes low. */
    private const TOUCH_EVERY = 60;

    public const MESSAGES = [
        'signed_in_elsewhere' => 'You were logged out because your account was signed in on another device or browser.',
        'idle' => 'You were logged out after a period of inactivity.',
        'logout' => 'You have been logged out.',
        'password_changed' => 'Your password was changed. Please log in again.',
        'token_reuse' => 'Your session was ended for safety because an old login token was reused. Please log in again.',
        'expired' => 'Your session has expired. Please log in again.',
        'ended' => 'Your session has ended. Please log in again.',
    ];

    public static function accessMinutes(): int
    {
        return max(1, (int) Env::get('ACCESS_TOKEN_MINUTES', '15'));
    }

    public static function idleMinutes(): int
    {
        return max(1, (int) Env::get('SESSION_IDLE_MINUTES', '30'));
    }

    public static function maxDays(): int
    {
        return max(1, (int) Env::get('SESSION_MAX_DAYS', '7'));
    }

    /** Starts a session after login/register: sets the refresh cookie, ends the user's other sessions. */
    public static function start(array $user): array
    {
        $refresh = Crypto::token(32);
        $expires = time() + self::maxDays() * 86400;
        $sid = Db::col('sessions')->insertOne([
            'user_id' => $user['_id'],
            'refresh_hash' => self::hash($refresh),
            'prev_hash' => null,
            'rotated_at' => 0,
            'created_at' => Db::now(),
            'last_seen_at' => Db::now(),
            'expires_at' => new UTCDateTime($expires * 1000),
            'ip' => Http::clientIp(),
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300),
            'revoked_at' => null,
            'revoked_reason' => null,
        ])->getInsertedId();
        $ended = self::revokeAll($user['_id'], 'signed_in_elsewhere', $sid);
        self::setCookie($refresh, $expires);
        return self::grant($user, $sid) + ['ended_other_sessions' => $ended];
    }

    /** POST /api/auth/refresh: new access token (and a rotated refresh cookie) from the cookie. */
    public static function refresh(): array
    {
        Http::requireAjax();
        $token = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($token === '') {
            throw new HttpError(401, 'Please log in.', ['code' => 'no_session']);
        }
        $hash = self::hash($token);
        $col = Db::col('sessions');
        $s = $col->findOne(['refresh_hash' => $hash]);

        if (!$s) {
            $old = $col->findOne(['prev_hash' => $hash]);
            if ($old && !$old['revoked_at'] && time() - (int) $old['rotated_at'] <= self::REUSE_GRACE) {
                // Another tab rotated it a moment ago; the browser already holds the new cookie.
                self::check($old);
                return self::grant(self::userOf($old), $old['_id']);
            }
            if ($old && !$old['revoked_at']) {
                self::revoke($old['_id'], 'token_reuse');
                Notifier::security(self::userOf($old), "⚠️ <b>Session ended for safety</b>\nAn old login token for your JobMail account was used again. "
                    . "If this wasn't you, change your password.");
            }
            self::clearCookie();
            $reason = $old ? ($old['revoked_reason'] ?? 'token_reuse') : 'ended';
            throw self::error($reason);
        }

        try {
            self::check($s);
        } catch (HttpError $e) {
            self::clearCookie();
            throw $e;
        }

        $new = Crypto::token(32);
        $res = $col->updateOne(
            ['_id' => $s['_id'], 'refresh_hash' => $hash],
            ['$set' => ['refresh_hash' => self::hash($new), 'prev_hash' => $hash, 'rotated_at' => time()]]
        );
        if ($res->getModifiedCount() === 1) {
            self::setCookie($new, self::ts($s['expires_at']));
        }
        return self::grant(self::userOf($s), $s['_id']);
    }

    /**
     * Validates the session behind an access token. Throws 401 with a code the frontend shows to the user.
     * $touch: count this request as user activity (the heartbeat only does when the user was active).
     */
    public static function validate(string $sid, string $userId, bool $touch): array
    {
        $s = Db::col('sessions')->findOne(['_id' => Db::id($sid), 'user_id' => Db::id($userId)]);
        if (!$s) {
            throw self::error('ended');
        }
        self::check($s);
        if ($touch && time() - self::ts($s['last_seen_at']) >= self::TOUCH_EVERY) {
            Db::col('sessions')->updateOne(['_id' => $s['_id']], ['$set' => ['last_seen_at' => Db::now()]]);
        }
        return $s;
    }

    /** POST /api/auth/logout: ends the session from the cookie and/or the access token. */
    public static function logout(): array
    {
        Http::requireAjax();
        $token = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($token !== '') {
            Db::col('sessions')->updateOne(
                ['refresh_hash' => self::hash($token), 'revoked_at' => null],
                ['$set' => ['revoked_at' => Db::now(), 'revoked_reason' => 'logout']]
            );
        }
        $claims = Auth::claims(false);
        if ($claims && !empty($claims->sid)) {
            Db::col('sessions')->updateOne(
                ['_id' => Db::id((string) $claims->sid), 'revoked_at' => null],
                ['$set' => ['revoked_at' => Db::now(), 'revoked_reason' => 'logout']]
            );
        }
        self::clearCookie();
        return ['ok' => true];
    }

    /** Ends every active session of a user except $keep. Returns how many were ended. */
    public static function revokeAll(mixed $userId, string $reason, mixed $keep = null): int
    {
        $filter = ['user_id' => $userId, 'revoked_at' => null];
        if ($keep !== null) {
            $filter['_id'] = ['$ne' => $keep];
        }
        return Db::col('sessions')->updateMany($filter, ['$set' => ['revoked_at' => Db::now(), 'revoked_reason' => $reason]])
            ->getModifiedCount();
    }

    /** Recent sessions of a user for the Security card (newest first, no secrets). */
    public static function recent(array $user, string $currentSid): array
    {
        $out = [];
        foreach (Db::col('sessions')->find(['user_id' => $user['_id']], ['sort' => ['created_at' => -1], 'limit' => 8]) as $s) {
            $active = !$s['revoked_at'] && self::ts($s['expires_at']) > time()
                && time() - self::ts($s['last_seen_at']) <= self::idleMinutes() * 60;
            $out[] = [
                'id' => (string) $s['_id'],
                'current' => (string) $s['_id'] === $currentSid,
                'active' => $active,
                'created_at' => Db::date($s['created_at']),
                'last_seen_at' => Db::date($s['last_seen_at']),
                'ended_at' => Db::date($s['revoked_at']),
                'ended_reason' => $s['revoked_reason'],
                'ip' => $s['ip'],
                'browser' => self::browser((string) $s['user_agent']),
            ];
        }
        return $out;
    }

    /** "Chrome on Windows" from a user agent string. */
    public static function browser(string $ua): string
    {
        $b = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            $ua === '' => 'Unknown browser',
            default => 'Other browser',
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => '',
        };
        return $os ? "$b on $os" : $b;
    }

    // ---------- internals ----------

    private static function grant(array $user, mixed $sid): array
    {
        $now = time();
        $exp = $now + self::accessMinutes() * 60;
        $token = JWT::encode([
            'sub' => (string) $user['_id'],
            'sid' => (string) $sid,
            'typ' => 'access',
            'iat' => $now,
            'exp' => $exp,
        ], Auth::secret(), 'HS256');
        return [
            'token' => $token,
            'expires_in' => $exp - $now,
            'idle_minutes' => self::idleMinutes(),
            'user' => Auth::publicUser($user),
        ];
    }

    /** Throws if the session was revoked, expired or idle for too long (and records why). */
    private static function check(array $s): void
    {
        if ($s['revoked_at']) {
            throw self::error((string) ($s['revoked_reason'] ?? 'ended'));
        }
        if (self::ts($s['expires_at']) <= time()) {
            self::revoke($s['_id'], 'expired');
            throw self::error('expired');
        }
        if (time() - self::ts($s['last_seen_at']) > self::idleMinutes() * 60) {
            self::revoke($s['_id'], 'idle');
            throw self::error('idle');
        }
    }

    private static function revoke(mixed $sid, string $reason): void
    {
        Db::col('sessions')->updateOne(['_id' => $sid, 'revoked_at' => null], ['$set' => ['revoked_at' => Db::now(), 'revoked_reason' => $reason]]);
    }

    private static function userOf(array $s): array
    {
        $u = Db::col('users')->findOne(['_id' => $s['user_id']]);
        if (!$u) {
            throw self::error('ended');
        }
        return $u;
    }

    public static function error(string $reason): HttpError
    {
        $reason = isset(self::MESSAGES[$reason]) ? $reason : 'ended';
        return new HttpError(401, self::MESSAGES[$reason], ['code' => 'session_' . $reason]);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function ts(mixed $d): int
    {
        return $d instanceof UTCDateTime ? $d->toDateTime()->getTimestamp() : 0;
    }

    private static function setCookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => self::COOKIE_PATH,
            'secure' => Http::isHttps(),
            'httponly' => true,
            'samesite' => self::sameSite(),
        ]);
    }

    private static function clearCookie(): void
    {
        setcookie(self::COOKIE, '', [
            'expires' => time() - 3600,
            'path' => self::COOKIE_PATH,
            'secure' => Http::isHttps(),
            'httponly' => true,
            'samesite' => self::sameSite(),
        ]);
    }

    /** Strict by default (frontend and API on the same site, e.g. via the Vercel /api rewrite). */
    private static function sameSite(): string
    {
        $v = ucfirst(strtolower((string) Env::get('COOKIE_SAMESITE', 'Strict')));
        return in_array($v, ['Strict', 'Lax', 'None'], true) ? $v : 'Strict';
    }
}
