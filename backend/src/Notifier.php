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
    public static function newReply(array $user, array $reply, ?array $email): void
    {
        $chat = self::chatId($user);
        if (!$chat || !Telegram::enabled()) {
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
        $res = Telegram::send($chat, $t, $buttons);
        if (!empty($res['ok'])) {
            Db::col('replies')->updateOne(['_id' => $reply['_id']], ['$set' => ['notified' => true]]);
        } else {
            error_log('Telegram send failed: ' . ($res['description'] ?? ''));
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
