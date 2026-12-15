<?php
declare(strict_types=1);

namespace App;

use MongoDB\BSON\UTCDateTime;

/**
 * Counters with lockout (collection `rate_limits`, removed by a TTL index).
 * Used against password guessing on login / change-password and against mass sign-ups.
 */
final class RateLimit
{
    /** Throws 429 while $key is locked. */
    public static function check(string $key, string $what = 'attempts'): void
    {
        $doc = Db::col('rate_limits')->findOne(['_id' => self::id($key)]);
        $until = (int) ($doc['locked_until'] ?? 0);
        if ($until > time()) {
            $min = (int) ceil(($until - time()) / 60);
            throw new HttpError(429, "Too many $what. Please try again in $min minute" . ($min === 1 ? '' : 's') . '.', ['code' => 'rate_limited']);
        }
    }

    /**
     * Counts one hit. When $max hits happen within $window seconds, $key is locked for $lock seconds.
     * Returns true when this hit caused the lock.
     */
    public static function hit(string $key, int $max, int $window, int $lock): bool
    {
        $col = Db::col('rate_limits');
        $id = self::id($key);
        $now = time();
        $doc = $col->findOne(['_id' => $id]);
        if (!$doc || (int) $doc['window_start'] + $window < $now) {
            $doc = ['count' => 0, 'window_start' => $now, 'locked_until' => 0];
        }
        $count = (int) $doc['count'] + 1;
        $locked = $count >= $max;
        $col->updateOne(['_id' => $id], ['$set' => [
            'count' => $locked ? 0 : $count,
            'window_start' => $locked ? $now : (int) $doc['window_start'],
            'locked_until' => $locked ? $now + $lock : (int) $doc['locked_until'],
            'expires_at' => new UTCDateTime(($now + max($window, $lock) + 60) * 1000),
        ]], ['upsert' => true]);
        return $locked;
    }

    public static function clear(string $key): void
    {
        Db::col('rate_limits')->deleteOne(['_id' => self::id($key)]);
    }

    /** Keys are hashed so e-mail addresses and IPs aren't stored in clear text here. */
    private static function id(string $key): string
    {
        return hash('sha256', $key);
    }
}
