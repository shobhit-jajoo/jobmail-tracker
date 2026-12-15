<?php
declare(strict_types=1);

namespace App;

final class Stats
{
    public static function forUser(array $user): array
    {
        $uid = $user['_id'];
        $emails = Db::col('emails');
        $sent = $emails->countDocuments(['user_id' => $uid]);
        $replied = $emails->countDocuments(['user_id' => $uid, 'status' => 'replied']);
        $fu = $emails->aggregate([
            ['$match' => ['user_id' => $uid]],
            ['$group' => ['_id' => null, 'n' => ['$sum' => ['$size' => ['$ifNull' => ['$followups', []]]]]]],
        ])->toArray();

        // mails sent per day, last 14 days (for the dashboard chart)
        $since = new \MongoDB\BSON\UTCDateTime((time() - 13 * 86400) * 1000);
        $perDay = [];
        foreach ($emails->aggregate([
            ['$match' => ['user_id' => $uid, 'sent_at' => ['$gte' => $since]]],
            ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m-%d', 'date' => '$sent_at']], 'n' => ['$sum' => 1]]],
        ]) as $row) {
            $perDay[$row['_id']] = $row['n'];
        }
        $daily = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', time() - $i * 86400);
            $daily[] = ['date' => $d, 'sent' => $perDay[$d] ?? 0];
        }

        return [
            'sent' => $sent,
            'replied' => $replied,
            'awaiting' => $sent - $replied,
            'reply_rate' => $sent ? round($replied * 100 / $sent) : 0,
            'followups' => $fu[0]['n'] ?? 0,
            'incoming' => Db::col('replies')->countDocuments(['user_id' => $uid, 'ignored' => ['$ne' => true]]),
            'filtered' => Db::col('replies')->countDocuments(['user_id' => $uid, 'ignored' => true]),
            'daily' => $daily,
        ];
    }
}
