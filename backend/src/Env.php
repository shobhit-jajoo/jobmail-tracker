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
    public static function appUrl(): string
    {
        return rtrim(self::get('APP_URL', 'http://localhost:8000'), '/');
    }

    /** Public URL of the React frontend, without trailing slash. */
    public static function frontendUrl(): string
    {
        return rtrim(self::get('FRONTEND_URL', 'http://localhost:5173'), '/');
    }

    public static function debug(): bool
    {
        return self::get('APP_DEBUG', 'false') === 'true';
    }
}
