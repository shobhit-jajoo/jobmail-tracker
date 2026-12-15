<?php
declare(strict_types=1);

/*
 * Local development only: answers Telegram messages (/pending, /stats, /help, /start linking) without a webhook.
 *   cd backend && php bin/telegram-poll.php
 * Production uses the webhook instead (GET /api/telegram/register-webhook?key=CRON_KEY); this script stops if one is set.
 */

use App\Env;
use App\Telegram;

require __DIR__ . '/../vendor/autoload.php';
Env::load(dirname(__DIR__));
date_default_timezone_set('UTC');

if (!Telegram::enabled()) {
    fwrite(STDERR, "TELEGRAM_BOT_TOKEN is not set in backend/.env\n");
    exit(1);
}
Telegram::ensureCommands(true);
echo 'Listening for messages to @' . Telegram::botUsername() . " (Ctrl+C to stop)\n";
while (true) {
    try {
        if (!Telegram::poll(25)) {
            fwrite(STDERR, "A webhook is set, so Telegram delivers updates there. Nothing to poll; exiting.\n");
            exit(0);
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, date('H:i:s') . ' ' . $e->getMessage() . "\n");
        sleep(5);
    }
}
