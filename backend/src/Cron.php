<?php
declare(strict_types=1);

namespace App;

/**
 * Background job, triggered every few minutes by an external scheduler (e.g. cron-job.org)
 * calling GET /api/cron?key=CRON_KEY. Scans every connected inbox and sends
 * "no reply after N days" reminders.
 */
final class Cron
{
    public static function run(): array
    {
        $key = Env::require('CRON_KEY');
        if (!hash_equals($key, (string) ($_GET['key'] ?? ''))) {
            throw new HttpError(403, 'Bad cron key');
        }
        set_time_limit(280);
        $started = time();
        Telegram::poll();

        $report = ['users' => 0, 'new_mails' => 0, 'reminders' => 0, 'errors' => []];
        $users = Db::col('users')->find(['gmail.app_password_enc' => ['$exists' => true]], ['sort' => ['last_scan_at' => 1]]);
        foreach ($users as $user) {
            if (time() - $started > 240) {
                break; // stay under the request timeout; the rest are scanned next run
            }
            $report['users']++;
            try {
                $r = InboxScanner::scan($user);
                $report['new_mails'] += $r['new'];
                if (!empty($r['error'])) {
                    $report['errors'][] = $user['email'] . ': ' . $r['error'];
                }
                $report['reminders'] += self::reminders($user);
            } catch (\Throwable $e) {
                $report['errors'][] = $user['email'] . ': ' . $e->getMessage();
            }
        }
        return $report;
    }

    public static function reminders(array $user): int
    {
        if (empty($user['telegram']['chat_id'])) {
            return 0;
        }
        $days = (int) Settings::of($user)['followup_days'];
        $before = new \MongoDB\BSON\UTCDateTime((time() - $days * 86400) * 1000);
        $n = 0;
        $cursor = Db::col('emails')->find([
            'user_id' => $user['_id'],
            'status' => ['$in' => ['sent', 'followed_up']],
            'reminder_sent' => ['$ne' => true],
            'sent_at' => ['$lte' => $before],
        ], ['limit' => 10]);
        foreach ($cursor as $email) {
            if (Notifier::noReplyReminder($user, $email, $days)) {
                Db::col('emails')->updateOne(['_id' => $email['_id']], ['$set' => ['reminder_sent' => true]]);
                $n++;
            }
        }
        return $n;
    }
}
