<?php
declare(strict_types=1);

namespace App;

/** Telegram Bot API client + update (webhook) handling. */
final class Telegram
{
    public static function enabled(): bool
    {
        return Env::get('TELEGRAM_BOT_TOKEN') !== null;
    }

    public static function api(string $method, array $params = [], int $timeout = 20): array
    {
        $token = Env::require('TELEGRAM_BOT_TOKEN');
        $base = rtrim(Env::get('TELEGRAM_API_BASE', 'https://api.telegram.org'), '/'); // overridable for tests
        $ch = curl_init("$base/bot$token/$method");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($params),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $data = is_string($body) ? json_decode($body, true) : null;
        return is_array($data) ? $data : ['ok' => false, 'description' => 'No response from Telegram'];
    }

    /**
     * Sends an HTML message. $buttons: rows of [text, url].
     * Telegram rejects localhost URLs in buttons, so those links are appended to the text instead.
     */
    public static function send(string|int $chatId, string $html, array $buttons = [], int $timeout = 20): array
    {
        $rows = [];
        foreach ($buttons as $row) {
            $r = [];
            foreach ($row as [$text, $url]) {
                if (preg_match('#^https?://(localhost|127\.|0\.0\.0\.0|192\.168\.|10\.)#', $url)) {
                    $html .= "\n\n" . Http::e($text) . ': ' . Http::e($url);
                } else {
                    $r[] = ['text' => $text, 'url' => $url];
                }
            }
            if ($r) {
                $rows[] = $r;
            }
        }
        $params = [
            'chat_id' => $chatId,
            'text' => mb_substr($html, 0, 4000),
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($rows) {
            $params['reply_markup'] = ['inline_keyboard' => $rows];
        }
        return self::api('sendMessage', $params, $timeout);
    }

    public static function botUsername(): string
    {
        $u = Env::get('TELEGRAM_BOT_USERNAME');
        if ($u) {
            return ltrim($u, '@');
        }
        $me = self::api('getMe');
        return $me['result']['username'] ?? '';
    }

    /** The bot's command menu (the "/" button in Telegram). */
    public const COMMANDS = [
        ['command' => 'pending', 'description' => 'Mails waiting for a reply (with follow-up links)'],
        ['command' => 'stats', 'description' => 'Your numbers'],
        ['command' => 'help', 'description' => 'What this bot does'],
    ];

    /** Sets the command menu once per server (temp-file flag); also works locally without a webhook. */
    public static function ensureCommands(bool $force = false): array
    {
        $flag = sys_get_temp_dir() . '/jobmail_tg_commands_v1';
        if (!$force && is_file($flag)) {
            return ['ok' => true, 'cached' => true];
        }
        $res = self::api('setMyCommands', ['commands' => self::COMMANDS], 10);
        if (!empty($res['ok'])) {
            @file_put_contents($flag, '1');
        }
        return $res;
    }

    /** Creates a one-time code and returns the t.me deep link the user clicks to link their chat. */
    public static function createLink(array $user): array
    {
        if (!self::enabled()) {
            throw new HttpError(500, 'TELEGRAM_BOT_TOKEN is not configured on the server.');
        }
        $code = Crypto::token(12);
        // New accounts have telegram: null, and MongoDB can't $set "telegram.link_code" inside null.
        // So write the whole sub-document, keeping any existing fields.
        $tg = is_array($user['telegram'] ?? null) ? $user['telegram'] : [];
        $tg['link_code'] = $code;
        $tg['link_expires'] = time() + 1800;
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['telegram' => $tg]]);
        self::ensureCommands();
        $bot = self::botUsername();
        return ['url' => "https://t.me/$bot?start=$code", 'bot' => $bot, 'code' => $code];
    }

    /**
     * Local dev without a webhook: pull pending updates and handle them. $wait > 0 = long poll (bin/telegram-poll.php).
     * Returns false when a webhook is set (then Telegram pushes updates and polling is not allowed).
     */
    public static function poll(int $wait = 0): bool
    {
        if (!self::enabled()) {
            return false;
        }
        $info = self::api('getWebhookInfo');
        if (!empty($info['result']['url'])) {
            return false; // webhook mode: Telegram pushes updates to us
        }
        $offsetFile = sys_get_temp_dir() . '/jobmail_tg_offset';
        $offset = (int) @file_get_contents($offsetFile);
        $res = self::api('getUpdates', ['offset' => $offset, 'timeout' => $wait, 'allowed_updates' => ['message']], $wait + 15);
        foreach ($res['result'] ?? [] as $update) {
            $offset = max($offset, $update['update_id'] + 1);
            try {
                self::handleUpdate($update);
            } catch (\Throwable $e) {
                error_log('Telegram update failed: ' . $e->getMessage());
            }
            @file_put_contents($offsetFile, (string) $offset); // after each one, so a crash never replays old commands
        }
        return true;
    }

    public static function handleUpdate(array $update): void
    {
        $msg = $update['message'] ?? null;
        if (!$msg || !isset($msg['text'])) {
            return;
        }
        $chatId = $msg['chat']['id'];
        $text = trim($msg['text']);
        $user = Db::col('users')->findOne(['telegram.chat_id' => $chatId]);

        if (preg_match('#^/start(?:\s+(\S+))?#', $text, $m)) {
            if (!empty($m[1])) {
                $target = Db::col('users')->findOne(['telegram.link_code' => $m[1]]);
                if (!$target || ($target['telegram']['link_expires'] ?? 0) < time()) {
                    self::send($chatId, '⚠️ This link has expired. Open <b>Settings → Telegram</b> on the website and click <b>Connect Telegram</b> again.');
                    return;
                }
                // a chat can belong to one account only
                Db::col('users')->updateMany(['telegram.chat_id' => $chatId, '_id' => ['$ne' => $target['_id']]], ['$set' => ['telegram' => null]]);
                Db::col('users')->updateOne(['_id' => $target['_id']], ['$set' => ['telegram' => [
                    'chat_id' => $chatId,
                    'username' => $msg['from']['username'] ?? ($msg['from']['first_name'] ?? ''),
                    'linked_at' => Db::now(),
                ]]]);
                self::send($chatId, "✅ <b>Connected!</b>\nHi " . Http::e($target['name']) . ", you will get a message here whenever a recruiter writes to you, with a one-tap <b>follow-up</b> link.\n\nCommands:\n/pending – mails still waiting for a reply\n/stats – your numbers\n/help – help");
                return;
            }
            self::send($chatId, "👋 Hi! I'm the <b>JobMail Tracker</b> bot.\nTo connect, log in on the website, open <b>Settings → Telegram</b> and click <b>Connect Telegram</b>.");
            return;
        }

        if (!$user) {
            self::send($chatId, 'This chat is not connected yet. Use <b>Connect Telegram</b> in the website settings.');
            return;
        }

        if (str_starts_with($text, '/stats')) {
            $s = Stats::forUser($user);
            self::send($chatId, "📊 <b>Your stats</b>\nSent: <b>{$s['sent']}</b>\nReplied: <b>{$s['replied']}</b>\nAwaiting reply: <b>{$s['awaiting']}</b>\nFollow-ups sent: <b>{$s['followups']}</b>\nRecruiter mails tracked: <b>{$s['incoming']}</b>");
            return;
        }

        if (str_starts_with($text, '/pending')) {
            $cursor = Db::col('emails')->find(
                ['user_id' => $user['_id'], 'status' => ['$ne' => 'replied']],
                ['sort' => ['sent_at' => -1], 'limit' => 8]
            );
            $lines = [];
            $buttons = [];
            foreach ($cursor as $e) {
                $days = (int) floor((time() - $e['sent_at']->toDateTime()->getTimestamp()) / 86400);
                $lines[] = '• <b>' . Http::e($e['company'] ?: $e['to']) . '</b> – ' . Http::e($e['role'] ?: $e['subject']) . " ({$days}d ago)";
                $buttons[] = [['↩️ Follow up: ' . mb_substr($e['company'] ?: $e['to'], 0, 25), FollowUp::link($user, $e['_id'], null)]];
            }
            self::send($chatId, $lines ? "⏳ <b>Waiting for a reply</b>\n" . implode("\n", $lines) : '🎉 Nothing pending – every mail got a reply!', $buttons);
            return;
        }

        self::send($chatId, "Commands:\n/pending – mails still waiting for a reply (with follow-up links)\n/stats – your numbers\n\nNew recruiter mails are sent here automatically.");
    }
}
