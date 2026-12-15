<?php
declare(strict_types=1);

namespace App;

use MongoDB\BSON\ObjectId;

/**
 * Follow-up mails. Sent from the dashboard, or from the one-time link in a Telegram message
 * (GET /api/followup/{token}: clicking it sends the mail and shows a confirmation page).
 */
final class FollowUp
{
    /**
     * Creates a single-use token and returns the public follow-up link.
     * $body = the exact text shown in the Telegram preview; the link sends that text.
     */
    public static function link(array $user, ?ObjectId $emailId, ?ObjectId $replyId, ?string $body = null): string
    {
        $token = Crypto::token(18);
        Db::col('followup_tokens')->insertOne([
            'token' => $token,
            'user_id' => $user['_id'],
            'email_id' => $emailId,
            'reply_id' => $replyId,
            'body' => $body,
            'used_at' => null,
            'created_at' => Db::now(),
        ]);
        return Env::appUrl() . '/api/followup/' . $token;
    }

    /**
     * Works out recipient, subject, threading headers and the body.
     * Body source, in order: Gemini draft already made during triage (if no hint) → a fresh Gemini
     * draft (when $allowAi and smart mode is on) → the user's template. 'source' says which.
     */
    public static function draft(array $user, ?ObjectId $emailId, ?ObjectId $replyId, bool $allowAi = true, ?string $hint = null, bool $fresh = false): array
    {
        $email = $emailId ? Db::col('emails')->findOne(['_id' => $emailId, 'user_id' => $user['_id']]) : null;
        $reply = $replyId ? Db::col('replies')->findOne(['_id' => $replyId, 'user_id' => $user['_id']]) : null;
        if (!$reply && $email && ($email['status'] ?? '') === 'replied') {
            // Recruiter already answered: follow up on their latest message.
            $reply = Db::col('replies')->findOne(['email_id' => $email['_id']], ['sort' => ['received_at' => -1]]);
        }
        if (!$email && $reply && !empty($reply['email_id'])) {
            $email = Db::col('emails')->findOne(['_id' => $reply['email_id']]);
        }
        if (!$email && !$reply) {
            throw new HttpError(404, 'Mail not found.');
        }
        $s = Settings::of($user);

        if ($reply) {
            $to = $reply['from'];
            $name = $reply['from_name'] ?: ($email['recruiter_name'] ?? '');
            $subject = $reply['subject'];
            $inReplyTo = $reply['message_id'];
            $refs = array_merge($reply['ref_ids'] ?? [], [$reply['message_id']]);
            $tpl = $s['reply_template'];
        } else {
            $to = $email['to'];
            $name = $email['recruiter_name'] ?? '';
            $subject = $email['subject'];
            $ids = array_merge([$email['message_id']], array_column($email['followups'] ?? [], 'message_id'));
            $inReplyTo = end($ids);
            $refs = $ids;
            $tpl = $s['nudge_template'];
        }
        $first = trim(explode(' ', trim(preg_replace('/["\']/', '', $name)))[0] ?? '');
        $templateBody = Settings::fill($tpl, [
            'name' => $first,
            'company' => $email['company'] ?? '',
            'role' => $email['role'] ?? '',
            'my_name' => $user['name'],
        ]);
        $body = $templateBody;
        $source = 'template';
        $aiError = null;
        $stored = $reply['ai']['followup_draft'] ?? '';
        if ($stored !== '' && !$hint && !$fresh) {
            $body = $stored;
            $source = 'gemini';
        } elseif ($allowAi && Gemini::enabled($user)) {
            try {
                $body = Gemini::draftFollowUp($user, $email, $reply, $hint);
                $source = 'gemini';
            } catch (\Throwable $e) {
                $aiError = $e->getMessage();
            }
        }
        return [
            'source' => $source,
            'ai_error' => $aiError,
            'email' => $email,
            'reply' => $reply,
            'to' => $to,
            'to_name' => $name,
            'subject' => preg_match('/^re:/i', $subject) ? $subject : 'Re: ' . $subject,
            'in_reply_to' => $inReplyTo,
            'references' => array_values(array_filter($refs)),
            'body' => $body,
        ];
    }

    public static function send(array $user, ?ObjectId $emailId, ?ObjectId $replyId, ?string $body = null, string $via = 'web'): array
    {
        $given = $body !== null && trim($body) !== '';
        // with a given body, skip Gemini: we only need recipient / subject / thread headers
        $d = self::draft($user, $emailId, $replyId, !$given);
        if ($given) {
            $d['body'] = $body;
        }
        $messageId = MailService::send($user, $d);
        $entry = [
            'message_id' => $messageId,
            'to' => $d['to'],
            'subject' => $d['subject'],
            'body' => $d['body'],
            'via' => $via,
            'sent_at' => Db::now(),
        ];
        if ($d['email']) {
            $set = ['last_followup_at' => Db::now()];
            if (($d['email']['status'] ?? '') !== 'replied') {
                $set['status'] = 'followed_up';
            }
            Db::col('emails')->updateOne(['_id' => $d['email']['_id']], ['$push' => ['followups' => $entry], '$set' => $set]);
        }
        if ($d['reply']) {
            Db::col('replies')->updateOne(['_id' => $d['reply']['_id']], ['$set' => ['followed_up_at' => Db::now()], '$push' => ['followups' => $entry]]);
        }
        return ['to' => $d['to'], 'subject' => $d['subject'], 'message_id' => $messageId];
    }

    /** Public link handler: sends the follow-up and renders a small HTML page. */
    public static function handleLink(string $token): never
    {
        $tok = Db::col('followup_tokens')->findOne(['token' => $token]);
        if (!$tok) {
            Http::html(self::page('Link not valid', 'This follow-up link does not exist.', false), 404);
        }
        if ($tok['used_at']) {
            Http::html(self::page('Already sent', 'A follow-up was already sent from this link on ' . $tok['used_at']->toDateTime()->format('d M Y, H:i') . ' UTC.', true));
        }
        // claim the token first so a double tap cannot send twice
        $claim = Db::col('followup_tokens')->updateOne(['_id' => $tok['_id'], 'used_at' => null], ['$set' => ['used_at' => Db::now()]]);
        if ($claim->getModifiedCount() !== 1) {
            Http::html(self::page('Already sent', 'A follow-up was already sent from this link.', true));
        }
        $user = Db::col('users')->findOne(['_id' => $tok['user_id']]);
        try {
            $r = self::send($user, $tok['email_id'], $tok['reply_id'], $tok['body'] ?? null, 'telegram');
        } catch (\Throwable $e) {
            Db::col('followup_tokens')->updateOne(['_id' => $tok['_id']], ['$set' => ['used_at' => null]]);
            Http::html(self::page('Could not send', $e->getMessage(), false), 500);
        }
        Notifier::followUpSent($user, $r['to'], $r['subject']);
        Http::html(self::page('Follow-up sent ✓', 'Your follow-up mail "' . $r['subject'] . '" was sent to ' . $r['to'] . '.', true));
    }

    private static function page(string $title, string $msg, bool $ok): string
    {
        $color = $ok ? '#15803d' : '#b91c1c';
        $dash = Http::e(Env::frontendUrl());
        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
            . Http::e($title) . '</title></head><body style="margin:0;font-family:system-ui,Segoe UI,Arial,sans-serif;background:#f4f1ea;display:grid;place-items:center;min-height:100vh">'
            . '<div style="background:#fff;border:1px solid #e5e0d5;border-radius:14px;padding:32px;max-width:420px;margin:16px;text-align:center">'
            . '<div style="font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:#6b6457">JobMail Tracker</div>'
            . '<h1 style="color:' . $color . ';font-size:24px;margin:12px 0">' . Http::e($title) . '</h1>'
            . '<p style="color:#333;line-height:1.5">' . Http::e($msg) . '</p>'
            . '<a href="' . $dash . '" style="display:inline-block;margin-top:12px;color:#fff;background:#1f2a44;padding:10px 18px;border-radius:8px;text-decoration:none">Open dashboard</a>'
            . '</div></body></html>';
    }
}
