<?php
declare(strict_types=1);

namespace App;

/** Small helpers for request parsing and responses. */
final class Http
{
    public static function cors(): void
    {
        $allowed = array_map('trim', explode(',', Env::get('CORS_ORIGINS', Env::frontendUrl())));
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && in_array($origin, $allowed, true)) {
            header("Access-Control-Allow-Origin: $origin");
            header('Access-Control-Allow-Credentials: true'); // refresh cookie (explicitly listed origins only)
            header('Vary: Origin');
        } elseif ($origin !== '' && in_array('*', $allowed, true)) {
            header("Access-Control-Allow-Origin: $origin"); // never with credentials
            header('Vary: Origin');
        }
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Max-Age: 86400');
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    /** Security headers for every response. */
    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Cross-Origin-Resource-Policy: same-site');
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    /**
     * CSRF guard for the cookie-based endpoints (refresh, logout): a custom header can't be sent by a plain
     * cross-site form, and cross-origin fetches with it need a CORS preflight that only our origins pass.
     */
    public static function requireAjax(): void
    {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'jobmail') {
            throw new HttpError(403, 'Missing X-Requested-With header.');
        }
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /** Client IP: first X-Forwarded-For entry (set by Render / Vercel), else the socket address. */
    public static function clientIp(): string
    {
        $xff = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        $ip = filter_var($xff, FILTER_VALIDATE_IP) ? $xff : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return $ip !== '' ? $ip : 'unknown';
    }

    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function html(string $html, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        echo $html;
        exit;
    }

    /** Request body: JSON or form fields. */
    public static function input(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $type = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($type, 'application/json')) {
            $data = json_decode(file_get_contents('php://input') ?: '', true);
            $cache = is_array($data) ? $data : [];
        } else {
            $cache = $_POST;
        }
        return $cache;
    }

    public static function str(array $in, string $key, int $max = 20000): string
    {
        $v = $in[$key] ?? '';
        if (!is_scalar($v)) {
            return '';
        }
        return mb_substr(trim((string) $v), 0, $max);
    }

    public static function bearerToken(): ?string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($h === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strtolower($k) === 'authorization') {
                    $h = $v;
                }
            }
        }
        return preg_match('/^Bearer\s+(.+)$/i', $h, $m) ? $m[1] : null;
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
