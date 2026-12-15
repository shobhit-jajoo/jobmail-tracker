<?php
declare(strict_types=1);

namespace App;

/** Per-user settings: Gmail connection, follow-up templates, keywords, mail transport. */
final class Settings
{
    // Matched at word start ("recruit" also hits "recruiter"). With Gemini on, every hit is double-checked,
    // so broad buzzwords like "offer" / "congratulations" are safe to keep.
    public const DEFAULT_KEYWORDS = [
        'interview', 'hiring', 'recruit', 'job opportunity', 'opening', 'position',
        'your application', 'shortlisted', 'selected', 'next steps', 'offer', 'congratulations',
        'assessment', 'hr round', 'resume', 'candidate', 'onboarding',
    ];

    public static function defaults(): array
    {
        return [
            'followup_days' => 3,
            'nudge_template' => "Hi {name},\n\nI hope you are doing well. I wanted to follow up on my previous email regarding the {role} position at {company}. I am still very interested in this opportunity and would love to hear about any next steps.\n\nThank you for your time.\n\nBest regards,\n{my_name}",
            'reply_template' => "Hi {name},\n\nThank you for getting back to me regarding the {role} position at {company}. I really appreciate it and I am looking forward to the next steps. Please let me know if you need any additional information from my side.\n\nBest regards,\n{my_name}",
            'keywords' => self::DEFAULT_KEYWORDS,
            'transport' => 'smtp',
            'relay_url' => '',
        ];
    }

    public static function of(array $user): array
    {
        return array_merge(self::defaults(), $user['settings'] ?? []);
    }

    public static function update(array $user, array $in): array
    {
        $s = self::of($user);
        if (isset($in['followup_days'])) {
            $s['followup_days'] = max(1, min(30, (int) $in['followup_days']));
        }
        foreach (['nudge_template', 'reply_template'] as $k) {
            if (isset($in[$k]) && trim((string) $in[$k]) !== '') {
                $s[$k] = Http::str($in, $k, 5000);
            }
        }
        if (isset($in['keywords'])) {
            $list = is_array($in['keywords']) ? $in['keywords'] : explode(',', (string) $in['keywords']);
            $s['keywords'] = array_values(array_unique(array_filter(array_map(
                fn($k) => mb_strtolower(trim((string) $k)), $list
            ))));
        }
        if (isset($in['transport'])) {
            $s['transport'] = $in['transport'] === 'relay' ? 'relay' : 'smtp';
        }
        if (isset($in['relay_url'])) {
            $url = Http::str($in, 'relay_url', 500);
            if ($url !== '' && !preg_match('#^https://script\.google\.com/#', $url)) {
                throw new HttpError(422, 'Relay URL must be a Google Apps Script web app URL (https://script.google.com/...).');
            }
            $s['relay_url'] = $url;
        }
        if (isset($in['relay_secret']) && trim((string) $in['relay_secret']) !== '') {
            $s['relay_secret'] = Http::str($in, 'relay_secret', 200);
        }
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['settings' => $s]]);
        return Auth::publicUser(Db::col('users')->findOne(['_id' => $user['_id']]));
    }

    /** Validates the Gmail address + app password with a real IMAP login, then stores it encrypted. */
    public static function connectGmail(array $user, array $in): array
    {
        $address = strtolower(Http::str($in, 'address', 200));
        $pass = preg_replace('/\s+/', '', (string) ($in['app_password'] ?? ''));
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError(422, 'Enter a valid Gmail address.');
        }
        if (strlen($pass) !== 16) {
            throw new HttpError(422, 'A Gmail App Password has 16 letters (e.g. "abcd efgh ijkl mnop").');
        }
        InboxScanner::testLogin($address, $pass);
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => [
            'gmail' => [
                'address' => $address,
                'app_password_enc' => Crypto::encrypt($pass),
                'connected_at' => Db::now(),
            ],
            'last_scan_error' => null,
        ]]);
        return Auth::publicUser(Db::col('users')->findOne(['_id' => $user['_id']]));
    }

    public static function disconnectGmail(array $user): array
    {
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['gmail' => null]]);
        return Auth::publicUser(Db::col('users')->findOne(['_id' => $user['_id']]));
    }

    /** Fills {name} {company} {role} {my_name} placeholders. */
    public static function fill(string $tpl, array $vars): string
    {
        $defaults = ['name' => 'there', 'company' => 'your company', 'role' => 'open', 'my_name' => ''];
        foreach ($defaults as $k => $d) {
            $val = trim((string) ($vars[$k] ?? ''));
            $tpl = str_replace('{' . $k . '}', $val !== '' ? $val : $d, $tpl);
        }
        return $tpl;
    }
}
