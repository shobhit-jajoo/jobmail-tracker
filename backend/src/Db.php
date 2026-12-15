<?php
declare(strict_types=1);

namespace App;

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Collection;

/**
 * MongoDB access.
 * Collections: users, emails (outgoing mails), replies (tracked incoming mails), followup_tokens,
 * sessions (logins / refresh tokens), rate_limits (login lockout).
 */
final class Db
{
    private static ?Client $client = null;

    public static function col(string $name): Collection
    {
        if (self::$client === null) {
            self::$client = new Client(Env::require('MONGODB_URI'), [], [
                'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            ]);
            self::ensureIndexes();
        }
        return self::$client->selectDatabase(Env::get('MONGODB_DB', 'jobmail'))->selectCollection($name);
    }

    /** Creates indexes once per container (guarded by a temp-file flag). */
    private static function ensureIndexes(): void
    {
        $flag = sys_get_temp_dir() . '/jobmail_indexes_v2';
        if (is_file($flag)) {
            return;
        }
        $db = self::$client->selectDatabase(Env::get('MONGODB_DB', 'jobmail'));
        $db->selectCollection('users')->createIndex(['email' => 1], ['unique' => true]);
        $db->selectCollection('users')->createIndex(['telegram.link_code' => 1], ['sparse' => true]);
        $db->selectCollection('emails')->createIndex(['user_id' => 1, 'sent_at' => -1]);
        $db->selectCollection('emails')->createIndex(['user_id' => 1, 'to' => 1]);
        $db->selectCollection('emails')->createIndex(['message_id' => 1]);
        $db->selectCollection('replies')->createIndex(['user_id' => 1, 'message_id' => 1], ['unique' => true]);
        $db->selectCollection('replies')->createIndex(['user_id' => 1, 'received_at' => -1]);
        $db->selectCollection('followup_tokens')->createIndex(['token' => 1], ['unique' => true]);
        $db->selectCollection('sessions')->createIndex(['refresh_hash' => 1], ['unique' => true]);
        $db->selectCollection('sessions')->createIndex(['prev_hash' => 1], ['sparse' => true]);
        $db->selectCollection('sessions')->createIndex(['user_id' => 1, 'created_at' => -1]);
        $db->selectCollection('sessions')->createIndex(['expires_at' => 1], ['expireAfterSeconds' => 0]);
        $db->selectCollection('rate_limits')->createIndex(['expires_at' => 1], ['expireAfterSeconds' => 0]);
        @file_put_contents($flag, '1');
    }

    public static function id(string $id): ObjectId
    {
        try {
            return new ObjectId($id);
        } catch (\Throwable) {
            throw new HttpError(404, 'Not found');
        }
    }

    public static function now(): UTCDateTime
    {
        return new UTCDateTime();
    }

    public static function date(mixed $v): ?string
    {
        if ($v instanceof UTCDateTime) {
            return $v->toDateTime()->format(DATE_ATOM);
        }
        return null;
    }

    /** Converts a document to JSON-friendly array (ObjectId -> string, dates -> ISO). */
    public static function out(array $doc): array
    {
        $res = [];
        foreach ($doc as $k => $v) {
            if ($k === '_id') {
                $k = 'id';
            }
            if ($v instanceof ObjectId) {
                $v = (string) $v;
            } elseif ($v instanceof UTCDateTime) {
                $v = self::date($v);
            } elseif (is_array($v)) {
                $v = self::out($v);
            }
            $res[$k] = $v;
        }
        return $res;
    }
}
