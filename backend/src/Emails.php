<?php
declare(strict_types=1);

namespace App;

/** Outgoing recruiter mails and tracked incoming mails (REST handlers). */
final class Emails
{
    private const MAX_ATTACHMENT = 5 * 1024 * 1024;
    private const ALLOWED_EXT = ['pdf', 'doc', 'docx', 'png', 'jpg', 'jpeg', 'txt'];

    public static function create(array $user): array
    {
        $in = Http::input();
        $to = strtolower(Http::str($in, 'to', 200));
        $subject = Http::str($in, 'subject', 300);
        $body = Http::str($in, 'body', 20000);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError(422, 'Enter a valid recruiter email address.');
        }
        if ($subject === '' || $body === '') {
            throw new HttpError(422, 'Subject and message are required.');
        }

        $attachments = [];
        $attachmentName = null;
        $file = $_FILES['attachment'] ?? null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > self::MAX_ATTACHMENT) {
                throw new HttpError(422, 'Attachment must be a file under 5 MB.');
            }
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, self::ALLOWED_EXT, true)) {
                throw new HttpError(422, 'Attachment must be PDF, DOC, DOCX, PNG, JPG or TXT.');
            }
            $attachmentName = preg_replace('/[^\w.\- ]+/', '_', basename($file['name']));
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
            $attachments[] = [$attachmentName, $file['tmp_name'], $mime];
        }

        $recruiter = Http::str($in, 'recruiter_name', 120);
        $messageId = MailService::send($user, [
            'to' => $to,
            'to_name' => $recruiter,
            'subject' => $subject,
            'body' => $body,
            'attachments' => $attachments,
        ]);

        $doc = [
            'user_id' => $user['_id'],
            'to' => $to,
            'recruiter_name' => $recruiter,
            'company' => Http::str($in, 'company', 120),
            'role' => Http::str($in, 'role', 120),
            'subject' => $subject,
            'body' => $body,
            'attachment_name' => $attachmentName,
            'message_id' => $messageId,
            'status' => 'sent',
            'reply_count' => 0,
            'followups' => [],
            'reminder_sent' => false,
            'sent_at' => Db::now(),
        ];
        $res = Db::col('emails')->insertOne($doc);
        $doc['_id'] = $res->getInsertedId();
        return ['email' => self::outEmail($doc)];
    }

    public static function list(array $user): array
    {
        $filter = ['user_id' => $user['_id']];
        $status = $_GET['status'] ?? '';
        if (in_array($status, ['sent', 'replied', 'followed_up'], true)) {
            $filter['status'] = $status;
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q !== '') {
            $rx = new \MongoDB\BSON\Regex(preg_quote($q), 'i');
            $filter['$or'] = [['to' => $rx], ['company' => $rx], ['role' => $rx], ['subject' => $rx], ['recruiter_name' => $rx]];
        }
        $items = [];
        foreach (Db::col('emails')->find($filter, ['sort' => ['sent_at' => -1], 'limit' => 200, 'projection' => ['body' => 0]]) as $e) {
            $items[] = self::outEmail($e);
        }
        return ['emails' => $items];
    }

    public static function get(array $user, string $id): array
    {
        $email = Db::col('emails')->findOne(['_id' => Db::id($id), 'user_id' => $user['_id']]);
        if (!$email) {
            throw new HttpError(404, 'Mail not found.');
        }
        $replies = [];
        foreach (Db::col('replies')->find(['email_id' => $email['_id']], ['sort' => ['received_at' => 1]]) as $r) {
            $replies[] = Db::out($r);
        }
        return ['email' => self::outEmail($email), 'replies' => $replies];
    }

    public static function delete(array $user, string $id): array
    {
        $oid = Db::id($id);
        $res = Db::col('emails')->deleteOne(['_id' => $oid, 'user_id' => $user['_id']]);
        if ($res->getDeletedCount() === 0) {
            throw new HttpError(404, 'Mail not found.');
        }
        Db::col('replies')->updateMany(['email_id' => $oid], ['$set' => ['email_id' => null]]);
        return ['ok' => true];
    }

    public static function inbox(array $user): array
    {
        $items = [];
        $emailIds = [];
        $filter = ['user_id' => $user['_id'], 'ignored' => ($_GET['filtered'] ?? '') === '1' ? true : ['$ne' => true]];
        $cursor = Db::col('replies')->find($filter, ['sort' => ['received_at' => -1], 'limit' => 200, 'projection' => ['body' => 0]]);
        foreach ($cursor as $r) {
            $items[] = $r;
            if ($r['email_id']) {
                $emailIds[] = $r['email_id'];
            }
        }
        $emails = [];
        foreach (Db::col('emails')->find(['_id' => ['$in' => $emailIds]], ['projection' => ['company' => 1, 'role' => 1, 'subject' => 1]]) as $e) {
            $emails[(string) $e['_id']] = ['company' => $e['company'], 'role' => $e['role'], 'subject' => $e['subject']];
        }
        return ['replies' => array_map(function ($r) use ($emails) {
            $o = Db::out($r);
            $o['email'] = $r['email_id'] ? ($emails[(string) $r['email_id']] ?? null) : null;
            return $o;
        }, $items)];
    }

    public static function reply(array $user, string $id): array
    {
        $r = Db::col('replies')->findOne(['_id' => Db::id($id), 'user_id' => $user['_id']]);
        if (!$r) {
            throw new HttpError(404, 'Mail not found.');
        }
        return ['reply' => Db::out($r)];
    }

    /** "Not spam": a mail Gemini filtered out is moved back to the recruiter inbox. */
    public static function restore(array $user, string $id): array
    {
        $res = Db::col('replies')->updateOne(['_id' => Db::id($id), 'user_id' => $user['_id']], ['$set' => ['ignored' => false, 'restored_at' => Db::now()]]);
        if ($res->getMatchedCount() === 0) {
            throw new HttpError(404, 'Mail not found.');
        }
        return ['ok' => true];
    }

    public static function outEmail(array $e): array
    {
        $o = Db::out($e);
        $o['followup_count'] = count($e['followups'] ?? []);
        return $o;
    }
}
