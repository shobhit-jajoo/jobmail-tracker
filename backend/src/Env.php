<?php
declare(strict_types=1);

namespace App;

use Dotenv\Dotenv;

/** Loads .env (if present) and exposes typed config getters. */
final class Env
{
    public static function load(string $dir): void
    {
        if (is_file($dir . '/.env')) {
            Dotenv::createImmutable($dir)->safeLoad();
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        // real process env wins over .env (on some setups Dotenv can't see it and would shadow it)
        $v = getenv($key);
        if ($v === false || $v === '') {
            $v = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }
        if ($v === false || $v === null || $v === '') {
            return $default;
        }
        return (string) $v;
    }

    public static function require(string $key): string
    {
        $v = self::get($key);
        if ($v === null) {
            throw new HttpError(500, "Server misconfigured: missing env var $key");
        }
        return $v;
    }

    /** Public URL of this API, without trailing slash. */
    /** True for an absolute http(s) URL with a host (rejects pasted file paths, missing scheme, spaces). */
    public static function isWebUrl(?string $url): bool
    {
        return is_string($url) && (bool) preg_match('#^https?://[a-z0-9.\-]+(:\d+)?(/[^\s\\\\]*)?$#i', trim($url));
    }

    /**
     * Public URL of this API (follow-up links, Telegram webhook). If APP_URL is missing or not a valid URL,
     * it is derived from the current request's host, so links keep working; /api/health reports the problem.
     */
    public static function appUrl(): string
    {
        $url = trim((string) self::get('APP_URL', ''));
        if (self::isWebUrl($url)) {
            return rtrim($url, '/');
        }
        $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? '');
        if ($host !== '' && preg_match('#^[a-z0-9.\-]+(:\d+)?$#i', $host)) {
            return (Http::isHttps() ? 'https' : 'http') . '://' . $host;
        }
        return 'http://localhost:8000';
    }

    /** Problems with the URL settings, for /api/health. */
    public static function urlWarnings(): array
    {
        $w = [];
        if (!self::isWebUrl(self::get('APP_URL'))) {
            $w[] = 'APP_URL is missing or not a valid https:// URL (follow-up links use ' . self::appUrl() . ' instead)';
        }
        $front = self::get('FRONTEND_URL');
        if (!self::isWebUrl($front)) {
            $w[] = 'FRONTEND_URL is missing or not a valid URL (dashboard links point to http://localhost:5173)';
        } elseif (Http::isHttps() && str_contains((string) $front, 'localhost')) {
            $w[] = 'FRONTEND_URL points to localhost on a live server';
        }
        return $w;
    }

    /** Public URL of the React frontend, without trailing slash. */
    public static function frontendUrl(): string
    {
        $url = trim((string) self::get('FRONTEND_URL', ''));
        return self::isWebUrl($url) ? rtrim($url, '/') : 'http://localhost:5173';
    }

    public static function debug(): bool
    {
        return self::get('APP_DEBUG', 'false') === 'true';
    }
}
