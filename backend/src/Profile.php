<?php
declare(strict_types=1);

namespace App;

/**
 * Resume profile ("Scan my resume"). The uploaded file goes to Gemini once and is then discarded:
 * only the extracted metadata is stored (users.profile). Gemini::profileContext() adds it to every
 * draft prompt, so follow-ups and new mails mention the user's real skills and experience.
 * Contact details (phone, email, address) are deliberately NOT extracted: drafts don't need them.
 */
final class Profile
{
    private const MAX_FILE = 5 * 1024 * 1024;
    private const LIST_FIELDS = ['skills', 'target_roles', 'certifications', 'achievements', 'languages'];

    /** POST /api/profile/resume (multipart "resume": PDF, DOCX or TXT). */
    public static function scan(array $user): array
    {
        if (empty($user['ai']['key_enc']) || empty($user['ai']['model'])) {
            throw new HttpError(422, 'Add your Gemini API key in Settings first: the resume is read by Gemini.');
        }
        $file = $_FILES['resume'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpError(422, 'Choose your resume file (PDF, DOCX or TXT).');
        }
        if ($file['size'] > self::MAX_FILE) {
            throw new HttpError(422, 'The resume must be under 5 MB.');
        }
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $path = $file['tmp_name'];
        $parts = [];
        if ($ext === 'pdf') {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if ($mime !== 'application/pdf') {
                throw new HttpError(422, 'That file is not a valid PDF.');
            }
            $parts[] = ['inline_data' => ['mime_type' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($path))]];
        } elseif ($ext === 'docx') {
            $parts[] = ['text' => "RESUME TEXT:\n" . self::docxText($path)];
        } elseif ($ext === 'txt') {
            $parts[] = ['text' => "RESUME TEXT:\n" . mb_substr((string) file_get_contents($path), 0, 30000)];
        } else {
            throw new HttpError(422, 'Use a PDF, DOCX or TXT resume.');
        }

        $data = Gemini::extractResume($user, $parts);
        $profile = self::clean($data) + [
            'notes' => (string) ($user['profile']['notes'] ?? ''),
            'source_file' => preg_replace('/[^\w.\- ]+/', '_', basename((string) $file['name'])),
            'scanned_at' => Db::now(),
            'model' => $user['ai']['model'],
        ];
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['profile' => $profile]]);
        return ['user' => Auth::publicUser(Db::col('users')->findOne(['_id' => $user['_id']]))];
    }

    /** PUT /api/profile: the user corrects the extracted data (or adds notes for Gemini). */
    public static function update(array $user, array $in): array
    {
        if (empty($user['profile'])) {
            throw new HttpError(422, 'Scan your resume first.');
        }
        $p = $user['profile'];
        foreach (['headline', 'summary', 'location', 'notes'] as $k) {
            if (array_key_exists($k, $in)) {
                $p[$k] = Http::str($in, $k, $k === 'notes' ? 1500 : 800);
            }
        }
        if (array_key_exists('years_experience', $in)) {
            $p['years_experience'] = max(0, min(60, (float) $in['years_experience']));
        }
        foreach (self::LIST_FIELDS as $k) {
            if (array_key_exists($k, $in)) {
                $p[$k] = self::list($in[$k], 40, 120);
            }
        }
        $p['edited_at'] = Db::now();
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['profile' => $p]]);
        return ['user' => Auth::publicUser(Db::col('users')->findOne(['_id' => $user['_id']]))];
    }

    public static function delete(array $user): array
    {
        Db::col('users')->updateOne(['_id' => $user['_id']], ['$set' => ['profile' => null]]);
        return ['user' => Auth::publicUser(Db::col('users')->findOne(['_id' => $user['_id']]))];
    }

    /** For the frontend. */
    public static function out(?array $p): ?array
    {
        if (!$p) {
            return null;
        }
        $p['scanned_at'] = Db::date($p['scanned_at'] ?? null);
        $p['edited_at'] = Db::date($p['edited_at'] ?? null);
        return $p;
    }

    // ---------- helpers ----------

    /** Validates/limits what Gemini returned, so the stored profile has a fixed shape. */
    private static function clean(array $d): array
    {
        $s = fn($v, int $max = 300) => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $arr = fn($v) => is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
        $out = [
            'full_name' => $s($d['full_name'] ?? '', 120),
            'headline' => $s($d['headline'] ?? '', 200),
            'location' => $s($d['location'] ?? '', 120),
            'summary' => $s($d['summary'] ?? '', 800),
            'years_experience' => max(0, min(60, (float) ($d['years_experience'] ?? 0))),
            'links' => [],
            'experience' => [],
            'projects' => [],
            'education' => [],
        ];
        foreach (self::LIST_FIELDS as $k) {
            $out[$k] = self::list($d[$k] ?? [], $k === 'skills' ? 50 : 15, 150);
        }
        foreach (array_slice(is_array($d['links'] ?? null) ? $d['links'] : [], 0, 8) as $l) {
            $url = $s(is_array($l) ? ($l['url'] ?? '') : $l, 300);
            if ($url !== '') {
                $out['links'][] = ['label' => $s(is_array($l) ? ($l['label'] ?? '') : '', 40) ?: 'link', 'url' => $url];
            }
        }
        foreach (array_slice($arr($d['experience'] ?? null), 0, 10) as $e) {
            $out['experience'][] = [
                'organization' => $s($e['organization'] ?? ($e['company'] ?? ''), 150),
                'role' => $s($e['role'] ?? ($e['title'] ?? ''), 150),
                'period' => $s($e['period'] ?? '', 60),
                'highlights' => self::list($e['highlights'] ?? [], 5, 300),
            ];
        }
        foreach (array_slice($arr($d['projects'] ?? null), 0, 10) as $e) {
            $metrics = [];
            foreach (array_slice($arr($e['metrics'] ?? null), 0, 6) as $m) {
                if ($s($m['value'] ?? '') !== '') {
                    $metrics[] = ['value' => $s($m['value'], 60), 'context' => $s($m['context'] ?? '', 200)];
                }
            }
            $out['projects'][] = [
                'name' => $s($e['name'] ?? '', 150),
                'summary' => $s($e['summary'] ?? ($e['description'] ?? ''), 500),
                'stack' => self::list($e['stack'] ?? [], 12, 60),
                'metrics' => $metrics,
                'links' => self::list($e['links'] ?? [], 3, 300),
                'relevance' => $s($e['relevance'] ?? ($e['backend_relevance'] ?? ''), 300),
            ];
        }
        foreach (array_slice(is_array($d['education'] ?? null) ? $d['education'] : [], 0, 5) as $e) {
            $out['education'][] = is_array($e)
                ? ['degree' => $s($e['degree'] ?? '', 150), 'institution' => $s($e['institution'] ?? '', 150), 'score' => $s($e['score'] ?? '', 60), 'period' => $s($e['period'] ?? ($e['year'] ?? ''), 60)]
                : ['degree' => $s($e, 250), 'institution' => '', 'score' => '', 'period' => ''];
        }
        if ($out['full_name'] === '' && !$out['skills'] && !$out['experience'] && !$out['projects']) {
            throw new HttpError(422, "Gemini couldn't read a resume from this file. Is it the right document?");
        }
        return $out;
    }

    /** Array or comma/newline separated string → unique trimmed list. */
    private static function list(mixed $v, int $maxItems, int $maxLen): array
    {
        if (is_string($v)) {
            $v = preg_split('/[,\n]+/', $v);
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            $item = mb_substr(trim(is_scalar($item) ? (string) $item : ''), 0, $maxLen);
            if ($item !== '' && !in_array(mb_strtolower($item), array_map('mb_strtolower', $out), true)) {
                $out[] = $item;
            }
        }
        return array_slice($out, 0, $maxItems);
    }

    /** Plain text of a .docx (word/document.xml), paragraphs on separate lines. */
    private static function docxText(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new HttpError(422, 'That file is not a valid DOCX.');
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === '') {
            throw new HttpError(422, 'That file is not a valid DOCX.');
        }
        $xml = preg_replace(['#</w:p>#', '#<w:tab/>#', '#<w:br/>#'], ["\n", "\t", "\n"], $xml);
        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        return mb_substr(trim(preg_replace("/\n{3,}/", "\n\n", $text)), 0, 30000);
    }
}
