<?php
declare(strict_types=1);

namespace App;

/** Builds and sends the Telegram notifications. */
final class Notifier
{
    private const CATEGORY_LABEL = [
        'interview' => '🗓 Interview',
        'offer' => '🎉 Offer',
        'assessment' => '📝 Assessment / test',
        'application_update' => '📄 Application update',
        'rejection' => '🙁 Rejection',
        'recruiter_outreach' => '🤝 Recruiter outreach',
        'auto_reply' => '🤖 Auto-reply',
        'other_job' => '💼 Job related',
        'not_job' => '🗑 Not job related',
    ];

    private static function chatId(array $user): ?int
    {
        return isset($user['telegram']['chat_id']) ? (int) $user['telegram']['chat_id'] : null;
    }

    private static function preview(string $body, int $max = 700): string
    {
        $body = trim($body);
        return mb_strlen($body) > $max ? mb_substr($body, 0, $max) . '…' : $body;
    }

    /** New recruiter mail detected. */
    /** Delivery-failure notices ("Address not found") from Gmail's mailer-daemon and similar. */
    public static function isBounce(array $mail): bool
    {
        return (bool) preg_match('/^(mailer-daemon|postmaster)@/i', (string) ($mail['from'] ?? ''));
    }

    /**
     * Re-sends notifications that failed earlier (Telegram down, rejected button URL, ...). Called after every scan.
     * At most 5 attempts per mail, only for mails from the last 3 days.
     */
    public static function retryPending(array $user): int
    {
        if (!self::chatId($user) || !Telegram::enabled()) {
            return 0;
        }
        $sent = 0;
        $pending = Db::col('replies')->find([
            'user_id' => $user['_id'], 'notified' => false, 'ignored' => ['$ne' => true],
            'notify_attempts' => ['$not' => ['$gte' => 5]],
            'created_at' => ['$gte' => new \MongoDB\BSON\UTCDateTime((time() - 3 * 86400) * 1000)],
        ], ['sort' => ['received_at' => 1], 'limit' => 10]);
        foreach ($pending as $r) {
            $email = !empty($r['email_id']) ? Db::col('emails')->findOne(['_id' => $r['email_id'], 'user_id' => $user['_id']]) : null;
            self::newReply($user, $r, $email);
            $sent += (int) (Db::col('replies')->findOne(['_id' => $r['_id']])['notified'] ?? false);
        }
        return $sent;
    }

    public static function newReply(array $user, array $reply, ?array $email): void
    {
        $chat = self::chatId($user);
        if (!$chat || !Telegram::enabled()) {
            return;
        }
        if (self::isBounce($reply)) {
            $t = "⚠️ <b>Your mail bounced</b>\n" . ($email ? 'To: <b>' . Http::e($email['to']) . '</b> · ' . Http::e($email['subject']) . "\n" : '')
                . "\n<i>" . Http::e(mb_substr($reply['snippet'] ?? '', 0, 400)) . "</i>\n\nCheck the address and send it again.";
            self::deliver($chat, $reply, $t, []);
            return;
        }
        $ai = !empty($reply['ai']['category']) ? $reply['ai'] : null;
        $isReply = $reply['type'] === 'reply';
        $when = $reply['received_at']->toDateTime()->setTimezone(new \DateTimeZone(Env::get('APP_TIMEZONE', 'Asia/Kolkata')))->format('d M Y, h:i A');

        $t = $isReply ? "📬 <b>Recruiter replied!</b>\n" : ($ai ? "🔔 <b>Recruiter mail</b> <i>(confirmed by Gemini)</i>\n" : "🔔 <b>Possible recruiter mail</b>\n");
        if ($ai) {
            $t .= '<b>' . (self::CATEGORY_LABEL[$ai['category']] ?? $ai['category']) . '</b>' . "\n";
        }
        $t .= "\n<b>From:</b> " . Http::e(trim($reply['from_name'] . ' <' . $reply['from'] . '>')) . "\n";
        if ($email) {
            if ($email['company']) {
                $t .= '<b>Company:</b> ' . Http::e($email['company']) . "\n";
            }
            if ($email['role']) {
                $t .= '<b>Role:</b> ' . Http::e($email['role']) . "\n";
            }
            $t .= '<b>Your mail:</b> ' . Http::e($email['subject']) . ' (sent ' . $email['sent_at']->toDateTime()->format('d M') . ")\n";
        }
        $t .= '<b>Subject:</b> ' . Http::e($reply['subject']) . "\n";
        $t .= '<b>Received:</b> ' . $when . "\n";

        if ($ai && $ai['summary'] !== '') {
            $t .= "\n✨ <b>Summary:</b> " . Http::e($ai['summary']) . "\n";
        } else {
            if (!empty($reply['keywords'])) {
                $t .= '<b>Keywords:</b> ' . Http::e(implode(', ', array_slice($reply['keywords'], 0, 6))) . "\n";
            }
            $t .= "\n<i>" . Http::e(mb_substr($reply['snippet'], 0, 600)) . "</i>\n";
        }

        // Draft shown in the message = exactly what the link sends (Gemini's draft or the template).
        $d = FollowUp::draft($user, $reply['email_id'] ?? null, $reply['_id'], false);
        if ($ai) {
            $t .= $ai['follow_up_needed']
                ? "\n↩️ <b>A reply is expected.</b> Suggested follow-up:\n"
                : "\nℹ️ Gemini thinks no reply is needed. Follow-up if you want:\n";
        } else {
            $t .= "\n↩️ <b>Follow-up that the button sends:</b>\n";
        }
        $t .= '<blockquote>' . Http::e(self::preview($d['body'])) . '</blockquote>';

        $buttons = [[['↩️ Send this follow-up', FollowUp::link($user, $reply['email_id'] ?? null, $reply['_id'], $d['body'])]]];
        $buttons[] = [['✏️ Edit in dashboard', Env::frontendUrl() . ($email ? '/emails/' . $email['_id'] : '/inbox?open=' . $reply['_id'])]];
        self::deliver($chat, $reply, $t, $buttons);
    }

    /**
     * Sends, and records the outcome on the reply (notified / notify_error / notify_attempts).
     * If Telegram rejects the message with buttons (e.g. a button URL it doesn't accept), it is sent again
     * as plain text with the links written out, so the user still gets it.
     */
    private static function deliver(int $chat, array $reply, string $text, array $buttons): void
    {
        $res = Telegram::send($chat, $text, $buttons);
        $buttonError = null;
        if (empty($res['ok']) && $buttons) {
            $buttonError = mb_substr((string) ($res['description'] ?? 'unknown error'), 0, 300);
            $plain = $text . "\n";
            foreach ($buttons as $row) {
                foreach ($row as [$label, $url]) {
                    $plain .= "\n" . Http::e($label) . ': ' . Http::e($url);
                }
            }
            $res = Telegram::send($chat, $plain);
        }
        $ok = !empty($res['ok']);
        $set = ['notified' => $ok, 'notify_error' => $ok ? null : mb_substr((string) ($res['description'] ?? 'unknown error'), 0, 300),
            'notify_button_error' => $buttonError]; // why the version with buttons was rejected (if it was)
        Db::col('replies')->updateOne(['_id' => $reply['_id']], ['$set' => $set, '$inc' => ['notify_attempts' => 1]]);
        if (!$ok) {
            error_log('Telegram send failed: ' . $set['notify_error']);
        }
    }

    /** No reply after N days. */
    public static function noReplyReminder(array $user, array $email, int $days): bool
    {
        $chat = self::chatId($user);
        if (!$chat || !Telegram::enabled()) {
            return false;
        }
        $d = FollowUp::draft($user, $email['_id'], null); // Gemini writes the nudge if smart mode is on
        $t = "⏰ <b>No reply yet</b> ({$days} days)\n\n"
            . '<b>To:</b> ' . Http::e(trim(($email['recruiter_name'] ?? '') . ' <' . $email['to'] . '>')) . "\n"
            . ($email['company'] ? '<b>Company:</b> ' . Http::e($email['company']) . "\n" : '')
            . ($email['role'] ? '<b>Role:</b> ' . Http::e($email['role']) . "\n" : '')
            . '<b>Subject:</b> ' . Http::e($email['subject']) . "\n\n"
            . ($d['source'] === 'gemini' ? '✨ <b>Follow-up drafted by Gemini:</b>' : '<b>Suggested follow-up:</b>') . "\n"
            . '<blockquote>' . Http::e(self::preview($d['body'])) . '</blockquote>';
        $res = Telegram::send($chat, $t, [
            [['↩️ Send this follow-up', FollowUp::link($user, $email['_id'], null, $d['body'])]],
            [['✏️ Edit in dashboard', Env::frontendUrl() . '/emails/' . $email['_id']]],
        ]);
        return !empty($res['ok']);
    }

    public static function followUpSent(array $user, string $to, string $subject): void
    {
        $chat = self::chatId($user);
        if ($chat && Telegram::enabled()) {
            Telegram::send($chat, '✅ Follow-up sent to <b>' . Http::e($to) . "</b>\n" . Http::e($subject));
        }
    }

    /** Security alert (new login, password changed, lockout). Short timeout so login never waits long; errors ignored. */
    public static function security(array $user, string $html): void
    {
        $chat = self::chatId($user);
        if (!$chat || !Telegram::enabled()) {
            return;
        }
        try {
            Telegram::send($chat, $html . "\n<i>" . (new \DateTime('now', new \DateTimeZone(Env::get('APP_TIMEZONE', 'Asia/Kolkata'))))->format('d M Y, h:i A') . '</i>', [], 4);
        } catch (\Throwable $e) {
            error_log('Security alert failed: ' . $e->getMessage());
        }
    }
}
