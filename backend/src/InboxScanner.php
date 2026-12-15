<?php
declare(strict_types=1);

namespace App;

use Carbon\Carbon;
use MongoDB\BSON\UTCDateTime;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;

/**
 * Reads the user's Gmail INBOX over IMAP (App Password) and records recruiter mails.
 *
 * A mail counts as "from a recruiter" when:
 *   1. it is a reply: its In-Reply-To/References points to a mail we sent, or the sender is
 *      someone we emailed through the app; or
 *   2. it contains one of the user's keywords (interview, hiring, ...) in subject or body.
 * Every new match is stored in `replies` and pushed to the user's Telegram.
 */
final class InboxScanner
{
    private const MAX_PER_SCAN = 40;

    public static function client(string $address, string $password): Client
    {
        $cm = new ClientManager(['options' => ['fetch_order' => 'desc', 'soft_fail' => true]]);
        return $cm->make([
            'host' => 'imap.gmail.com',
            'port' => 993,
            'encryption' => 'ssl',
            'validate_cert' => true,
            'username' => $address,
            'password' => $password,
            'protocol' => 'imap',
            'timeout' => 30,
        ]);
    }

    public static function testLogin(string $address, string $password): void
    {
        try {
            $c = self::client($address, $password);
            $c->connect();
            $c->disconnect();
        } catch (\Throwable $e) {
            throw new HttpError(422, 'Gmail login failed. Check the address and App Password (2-Step Verification must be ON to create one). Details: ' . $e->getMessage());
        }
    }

    /** Scans one user's inbox. Returns ['checked' => int, 'new' => int]. */
    public static function scan(array $user): array
    {
        $gmail = $user['gmail'] ?? null;
        $pass = Crypto::decrypt($gmail['app_password_enc'] ?? null);
        if (!$gmail || !$pass) {
            return ['checked' => 0, 'new' => 0, 'skipped' => 'Gmail not connected'];
        }
        // Notifications that failed earlier (Telegram hiccup, rejected button) get another try first.
        $retried = Notifier::retryPending($user);

        try {
            $client = self::client($gmail['address'], $pass);
            $client->connect();
            $folder = $client->getFolderByPath('INBOX');
            $query = $folder->query()->leaveUnread()->setFetchOrder('desc')->limit(self::MAX_PER_SCAN);

            $lastUid = (int) ($gmail['last_uid'] ?? 0);
            // Search by date, never by UID range: webklex quotes non-numeric values, so whereUid('n:*') becomes
            // `UID "n:*"`, which Gmail rejects with "BAD Could not parse command". IMAP SINCE has day precision, so
            // we look back one day before the last scan; the loop below skips every uid <= last_uid.
            $lastOk = $gmail['last_ok_scan_at'] ?? ($user['last_scan_at'] ?? null); // only successful scans move this
            if ($lastUid > 0 && $lastOk instanceof UTCDateTime) {
                $from = Carbon::instance($lastOk->toDateTime())->subDay();
            } else {
                // First scan: look back 2 days before Gmail was connected.
                $from = ($gmail['connected_at'] ?? null) instanceof UTCDateTime
                    ? Carbon::instance($gmail['connected_at']->toDateTime())->subDays(2)
                    : Carbon::now()->subDays(2);
            }
            $query->whereSince($from);
            $messages = $query->get();
        } catch (\Throwable $e) {
            Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => [
                'last_scan_at' => Db::now(),
                'last_scan_error' => 'IMAP error: ' . $e->getMessage(),
            ]]);
            return ['checked' => 0, 'new' => 0, 'error' => $e->getMessage()];
        }

        $sentTo = self::sentAddresses($user);
        $keywords = Settings::of($user)['keywords'];
        $own = strtolower($gmail['address']);
        $maxUid = $lastUid;
        $new = 0;
        $filtered = 0;
        $checked = 0;

        foreach ($messages as $m) {
            $uid = (int) $m->getSequenceId();
            if ($uid <= $lastUid) {
                continue; // already seen in an earlier scan
            }
            $maxUid = max($maxUid, $uid);
            $checked++;
            try {
                $data = self::extract($m);
            } catch (\Throwable $e) {
                error_log('Could not parse mail uid ' . $uid . ': ' . $e->getMessage());
                continue;
            }
            if ($data['from'] === '' || $data['from'] === $own) {
                continue;
            }
            $match = self::classify($user, $data, $sentTo, $keywords);
            if ($match === null) {
                continue;
            }
            if (Db::col('replies')->countDocuments(['user_id' => $user['_id'], 'message_id' => $data['message_id']], ['limit' => 1])) {
                continue; // already processed (don't pay for a second Gemini call)
            }
            $match = self::aiCheck($user, $data, $match);
            if (self::store($user, $data, $match)) {
                $match['ignored'] ? $filtered++ : $new++;
            }
        }

        try {
            $client->disconnect();
        } catch (\Throwable) {
        }

        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => [
            'gmail.last_uid' => $maxUid,
            'gmail.last_ok_scan_at' => Db::now(),
            'last_scan_at' => Db::now(),
            'last_scan_error' => null,
        ]]);
        return ['checked' => $checked, 'new' => $new, 'filtered' => $filtered, 'renotified' => $retried];
    }

    /**
     * Smart mode: asks Gemini to confirm the match. Keyword matches that Gemini says are not
     * recruiter mail are kept but marked `ignored` (no Telegram). Replies to the user's own mails
     * are always notified; Gemini only adds category/summary/draft. Without Gemini (or on error)
     * everything behaves as before.
     */
    public static function aiCheck(array $user, array $data, array $match): array
    {
        $match['ai'] = null;
        $match['ignored'] = false;
        if (!Gemini::enabled($user)) {
            return $match;
        }
        try {
            $email = $match['email_id'] ? Db::col('emails')->findOne(['_id' => $match['email_id']]) : null;
            $ai = Gemini::triage($user, $data, $email, $match['keywords']);
            $match['ai'] = $ai;
            if ($match['type'] === 'keyword' && (!$ai['is_recruiter'] || $ai['category'] === 'not_job')) {
                $match['ignored'] = true;
            }
        } catch (\Throwable $e) {
            $match['ai'] = ['error' => mb_substr($e->getMessage(), 0, 300), 'at' => Db::now()];
        }
        return $match;
    }

    private static function extract($m): array
    {
        $fromAttr = $m->getFrom();
        $addr = $fromAttr ? $fromAttr->first() : null;
        $date = $m->getDate()?->first();
        $text = $m->hasTextBody() ? $m->getTextBody() : strip_tags(html_entity_decode($m->getHTMLBody() ?? ''));
        $text = trim(preg_replace("/\r\n?/", "\n", $text));
        // the library strips the <> from these ids; put them back so they match what we stored
        $ids = [];
        foreach (['references', 'in_reply_to'] as $h) {
            $attr = $m->get($h);
            foreach ($attr ? $attr->toArray() : [] as $v) {
                foreach (preg_split('/[\s,]+/', (string) $v) as $id) {
                    if (($id = self::angle(trim($id, '<> '))) !== '') {
                        $ids[] = $id;
                    }
                }
            }
        }

        return [
            'message_id' => self::angle((string) $m->getMessageId()) ?: ('<uid-' . $m->getSequenceId() . '@local>'),
            'from' => strtolower($addr->mail ?? ''),
            'from_name' => self::decode((string) ($addr->personal ?? '')),
            'subject' => self::decode((string) $m->getSubject()) ?: '(no subject)',
            'body' => mb_substr($text, 0, 20000),
            'received_at' => $date instanceof \DateTimeInterface ? new UTCDateTime($date) : Db::now(),
            'ref_ids' => array_values(array_unique($ids)),
        ];
    }

    private static function angle(string $id): string
    {
        $id = trim($id);
        if ($id === '') {
            return '';
        }
        return str_starts_with($id, '<') ? $id : "<$id>";
    }

    private static function decode(string $s): string
    {
        return str_contains($s, '=?') ? (iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $s) : $s;
    }

    /** address => email _id (most recent mail sent to that address). */
    private static function sentAddresses(array $user): array
    {
        $map = [];
        $cursor = Db::col('emails')->find(['user_id' => $user['_id']], [
            'projection' => ['to' => 1, 'sent_at' => 1], 'sort' => ['sent_at' => 1],
        ]);
        foreach ($cursor as $e) {
            $map[strtolower($e['to'])] = $e['_id'];
        }
        return $map;
    }

    /** Returns ['type' => 'reply'|'keyword', 'email_id' => ?ObjectId, 'keywords' => []] or null. */
    public static function classify(array $user, array $data, array $sentTo, array $keywords): ?array
    {
        // 1) Thread reply to one of our mails?
        if ($data['ref_ids']) {
            $email = Db::col('emails')->findOne([
                'user_id' => $user['_id'],
                '$or' => [
                    ['message_id' => ['$in' => $data['ref_ids']]],
                    ['followups.message_id' => ['$in' => $data['ref_ids']]],
                ],
            ]);
            if ($email) {
                return ['type' => 'reply', 'email_id' => $email['_id'], 'keywords' => self::hits($data, $keywords)];
            }
        }
        // 2) From someone we emailed?
        if (isset($sentTo[$data['from']])) {
            return ['type' => 'reply', 'email_id' => $sentTo[$data['from']], 'keywords' => self::hits($data, $keywords)];
        }
        // 3) Keywords (skip automated no-reply senders)
        if (preg_match('/(no-?reply|mailer-daemon|notifications?@|newsletter)/i', $data['from'])) {
            return null;
        }
        $hits = self::hits($data, $keywords);
        return $hits ? ['type' => 'keyword', 'email_id' => null, 'keywords' => $hits] : null;
    }

    private static function hits(array $data, array $keywords): array
    {
        $hay = mb_strtolower($data['subject'] . "\n" . mb_substr($data['body'], 0, 5000));
        $hits = [];
        foreach ($keywords as $k) {
            // word-start match: "recruit" also hits "recruiter", "offer" hits "offered"
            if ($k !== '' && preg_match('/\b' . preg_quote($k, '/') . '/u', $hay)) {
                $hits[] = $k;
            }
        }
        return $hits;
    }

    /** Saves a matched mail, updates the outgoing mail's status and notifies Telegram. */
    private static function store(array $user, array $data, array $match): bool
    {
        $doc = [
            'user_id' => $user['_id'],
            'email_id' => $match['email_id'],
            'type' => $match['type'],
            'keywords' => $match['keywords'],
            'message_id' => $data['message_id'],
            'ref_ids' => $data['ref_ids'],
            'from' => $data['from'],
            'from_name' => $data['from_name'],
            'subject' => $data['subject'],
            'body' => $data['body'],
            'snippet' => mb_substr(preg_replace('/\s+/', ' ', $data['body']), 0, 300),
            'received_at' => $data['received_at'],
            'created_at' => Db::now(),
            'notified' => false,
            'ai' => $match['ai'] ?? null,
            'ignored' => $match['ignored'] ?? false, // true = Gemini said "not recruiter mail": kept, but no Telegram
        ];
        try {
            $res = Db::col('replies')->insertOne($doc);
        } catch (\MongoDB\Driver\Exception\BulkWriteException) {
            return false; // duplicate message_id: already stored
        }
        $doc['_id'] = $res->getInsertedId();
        if ($doc['ignored']) {
            return true;
        }

        $email = null;
        if ($match['email_id'] && Notifier::isBounce($data)) {
            $email = Db::col('emails')->findOne(['_id' => $match['email_id']]); // a bounce is not a reply: keep the status
        } elseif ($match['email_id']) {
            Db::col('emails')->updateOne(['_id' => $match['email_id']], [
                '$set' => ['status' => 'replied', 'last_reply_at' => $data['received_at']],
                '$inc' => ['reply_count' => 1],
            ]);
            $email = Db::col('emails')->findOne(['_id' => $match['email_id']]);
        }
        Notifier::newReply($user, $doc, $email);
        return true;
    }
}
