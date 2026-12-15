<?php
declare(strict_types=1);

namespace App;

/** Minimal regex router: add('GET', '/api/emails/{id}', fn($id) => ...). */
final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', rtrim($pattern, '/')) . '/?$#';
        $this->routes[] = [strtoupper($method), $regex, $handler];
    }

    public function dispatch(string $method, string $path): void
    {
        try {
            $pathAllowed = false;
            foreach ($this->routes as [$m, $regex, $handler]) {
                if (!preg_match($regex, $path, $match)) {
                    continue;
                }
                $pathAllowed = true;
                if ($m !== strtoupper($method)) {
                    continue;
                }
                $params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
                $result = $handler(...$params);
                Http::json($result ?? ['ok' => true]);
            }
            throw new HttpError($pathAllowed ? 405 : 404, $pathAllowed ? 'Method not allowed' : 'Not found');
        } catch (HttpError $e) {
            Http::json(['error' => $e->getMessage()] + $e->extra, $e->status);
        } catch (\Throwable $e) {
            error_log((string) $e);
            Http::json(['error' => Env::debug() ? $e->getMessage() : 'Internal server error'], 500);
        }
    }
}
