<?php
declare(strict_types=1);

namespace App;

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/** Registration, login (bcrypt, lockout), password change and the current-user guard. Sessions: see Session. */
final class Auth
{
    /** Session id of the current request (set by user()). */
    public static ?string $sid = null;

    private const LOGIN_MAX_PER_IP = 5;       // failures per e-mail + IP ...
    private const LOGIN_MAX_PER_EMAIL = 20;   // ... and per e-mail from anywhere
    private const LOGIN_WINDOW = 900;         // within 15 minutes
    private const LOGIN_LOCK = 900;           // lock for 15 minutes

    public static function register(array $in): array
    {
        $ipKey = 'register|' . Http::clientIp();
        RateLimit::check($ipKey, 'sign-ups from this network');
        RateLimit::hit($ipKey, 10, 3600, 3600);

        $name = Http::str($in, 'name', 100);
        $email = strtolower(Http::str($in, 'email', 200));
        $password = (string) ($in['password'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError(422, 'Please enter your name and a valid email.');
        }
        self::checkPasswordRules($password, $email);
        if (Db::col('users')->findOne(['email' => $email])) {
            throw new HttpError(409, 'An account with this email already exists.');
        }
        $res = Db::col('users')->insertOne([
            'name' => $name,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'gmail' => null,
            'telegram' => null,
            'settings' => Settings::defaults(),
            'created_at' => Db::now(),
        ]);
        $user = Db::col('users')->findOne(['_id' => $res->getInsertedId()]);
        return Session::start($user);
    }

    public static function login(array $in): array
    {
        $email = strtolower(Http::str($in, 'email', 200));
        $password = (string) ($in['password'] ?? '');
        $ipKey = 'login|' . $email . '|' . Http::clientIp();
        $mailKey = 'login|' . $email;
        RateLimit::check($ipKey, 'failed login attempts');
        RateLimit::check($mailKey, 'failed login attempts for this account');

        $user = Db::col('users')->findOne(['email' => $email]);
        // Always run one bcrypt check, so the response time doesn't reveal whether the e-mail exists.
        $ok = password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH);
        if (!$user || !$ok) {
            $lockedIp = RateLimit::hit($ipKey, self::LOGIN_MAX_PER_IP, self::LOGIN_WINDOW, self::LOGIN_LOCK);
            $lockedMail = RateLimit::hit($mailKey, self::LOGIN_MAX_PER_EMAIL, self::LOGIN_WINDOW, self::LOGIN_LOCK);
            if ($user && ($lockedIp || $lockedMail)) {
                Notifier::security($user, "⚠️ <b>Several failed logins</b> to your JobMail account.\nLogin is paused for 15 minutes"
                    . ($lockedMail ? ' for everyone' : ' from that network') . '. IP: <code>' . Http::e(Http::clientIp()) . '</code>');
            }
            throw new HttpError(401, 'Wrong email or password.');
        }
        RateLimit::clear($ipKey);
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]]);
        }
        $res = Session::start($user);
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['last_login_at' => Db::now()]]);
        Notifier::security($user, "🔐 <b>New login</b> to JobMail Tracker\n"
            . Http::e(Session::browser((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) . ' · IP <code>' . Http::e(Http::clientIp()) . "</code>\n"
            . ($res['ended_other_sessions'] ? 'Your other session was logged out. ' : '')
            . "Not you? Change your password in Settings → Security.");
        return $res;
    }

    /** POST /api/auth/password: needs the current password; ends all other sessions. */
    public static function changePassword(array $user, array $in): array
    {
        $key = 'password|' . (string) $user['_id'];
        RateLimit::check($key, 'wrong password attempts');
        if (!password_verify((string) ($in['current_password'] ?? ''), $user['password_hash'])) {
            RateLimit::hit($key, 5, 900, 900);
            throw new HttpError(422, 'Your current password is not correct.');
        }
        $new = (string) ($in['new_password'] ?? '');
        self::checkPasswordRules($new, $user['email']);
        if (password_verify($new, $user['password_hash'])) {
            throw new HttpError(422, 'The new password must be different from the current one.');
        }
        RateLimit::clear($key);
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => [
            'password_hash' => password_hash($new, PASSWORD_DEFAULT),
            'password_changed_at' => Db::now(),
        ]]);
        $ended = Session::revokeAll($user['_id'], 'password_changed', self::$sid ? Db::id(self::$sid) : null);
        Notifier::security($user, "🔑 <b>Your JobMail password was changed.</b>\nIf this wasn't you, reset it right away.");
        return ['ok' => true, 'ended_other_sessions' => $ended];
    }

    /** At least 8 characters with a letter and a digit; bcrypt only uses the first 72 bytes. */
    private static function checkPasswordRules(string $password, string $email): void
    {
        if (strlen($password) < 8) {
            throw new HttpError(422, 'Password must be at least 8 characters.');
        }
        if (strlen($password) > 72) {
            throw new HttpError(422, 'Password must be at most 72 characters.');
        }
        if (!preg_match('/\pL/u', $password) || !preg_match('/\d/', $password)) {
            throw new HttpError(422, 'Password must contain at least one letter and one number.');
        }
        if (strcasecmp($password, $email) === 0 || stripos($password, strstr($email, '@', true) ?: "\0") !== false) {
            throw new HttpError(422, 'Password must not contain your email name.');
        }
    }

    /** bcrypt hash of a random string, used when the e-mail doesn't exist (constant-time login). */
    private const DUMMY_HASH = '$2y$10$MdQLzcDlp3qxyeiG6btlFeUYJRRVghwTpj7hITaOxvFvnj1gwf6se';

    public static function secret(): string
    {
        $s = Env::require('JWT_SECRET');
        if (strlen($s) < 32) {
            throw new HttpError(500, 'JWT_SECRET must be at least 32 characters.');
        }
        return $s;
    }

    /** Decoded access-token claims, or null (when !$required). Throws 401 when required and missing/invalid. */
    public static function claims(bool $required = true): ?object
    {
        $token = Http::bearerToken();
        if (!$token) {
            if ($required) {
                throw new HttpError(401, 'Please log in.', ['code' => 'no_token']);
            }
            return null;
        }
        try {
            $claims = JWT::decode($token, new Key(self::secret(), 'HS256'));
        } catch (ExpiredException) {
            if (!$required) {
                return null;
            }
            throw new HttpError(401, 'Access token expired.', ['code' => 'token_expired']);
        } catch (\Throwable) {
            if (!$required) {
                return null;
            }
            throw new HttpError(401, 'Invalid login token, please log in again.', ['code' => 'token_invalid']);
        }
        if (($claims->typ ?? '') !== 'access' || empty($claims->sid) || empty($claims->sub)) {
            if (!$required) {
                return null;
            }
            throw new HttpError(401, 'Please log in again.', ['code' => 'token_invalid']);
        }
        return $claims;
    }

    /**
     * The logged-in user. Checks the access token AND that its session is still active (not logged out,
     * not replaced by a login elsewhere, not idle). $touch = count this request as activity.
     */
    public static function user(bool $touch = true): array
    {
        $claims = self::claims();
        Session::validate((string) $claims->sid, (string) $claims->sub, $touch);
        self::$sid = (string) $claims->sid;
        $user = Db::col('users')->findOne(['_id' => Db::id((string) $claims->sub)]);
        if (!$user) {
            throw new HttpError(401, 'Account not found.', ['code' => 'session_ended']);
        }
        return $user;
    }

    /** User document without secrets, for the frontend. */
    public static function publicUser(array $user): array
    {
        $gmail = $user['gmail'] ?? null;
        $tg = $user['telegram'] ?? null;
        $settings = array_merge(Settings::defaults(), $user['settings'] ?? []);
        unset($settings['relay_secret']);
        return [
            'id' => (string) $user['_id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'gmail' => [
                'address' => $gmail['address'] ?? null,
                'connected' => !empty($gmail['app_password_enc']),
                'connected_at' => Db::date($gmail['connected_at'] ?? null),
            ],
            'telegram' => [
                'linked' => !empty($tg['chat_id']),
                'username' => $tg['username'] ?? null,
            ],
            'ai' => [
                'connected' => !empty($user['ai']['key_enc']),
                'enabled' => !empty($user['ai']['enabled']),
                'model' => $user['ai']['model'] ?? null,
            ],
            'settings' => $settings + ['relay_secret_set' => !empty($user['settings']['relay_secret'])],
            'profile' => Profile::out($user['profile'] ?? null),
            'last_scan_at' => Db::date($user['last_scan_at'] ?? null),
            'last_scan_error' => $user['last_scan_error'] ?? null,
        ];
    }
}
