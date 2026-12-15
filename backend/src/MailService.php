<?php
declare(strict_types=1);

namespace App;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends mail from the user's own Gmail account.
 *
 * Two transports, same MIME message:
 *  - smtp : smtp.gmail.com with the Gmail App Password: port 465 (implicit TLS) first, then 587 (STARTTLS) if 465
 *           can't connect. Some networks block one of them (e.g. many campus/ISP networks block 587).
 *  - relay: the MIME message is POSTed over HTTPS to the user's Google Apps Script relay
 *           (relay/Code.gs), which sends it with the Gmail API. Needed on Render's free tier,
 *           which blocks outbound SMTP ports.
 */
final class MailService
{
    /**
     * @param array $opt to, to_name, subject, body (plain text), attachments [[name, path, mime]],
     *                   in_reply_to (Message-ID), references (string[])
     * @return string The Message-ID of the sent mail (with angle brackets).
     */
    public static function send(array $user, array $opt): string
    {
        $gmail = $user['gmail'] ?? null;
        $pass = Crypto::decrypt($gmail['app_password_enc'] ?? null);
        if (!$gmail || !$pass) {
            throw new HttpError(422, 'Connect your Gmail account in Settings first.');
        }
        $settings = Settings::of($user);
        $useRelay = $settings['transport'] === 'relay' || Env::get('MAIL_TRANSPORT') === 'relay';

        $mail = new PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'quoted-printable';
        try {
            $mail->setFrom($gmail['address'], $user['name']);
            $mail->addAddress($opt['to'], $opt['to_name'] ?? '');
            $mail->Subject = $opt['subject'];
            $mail->isHTML(true);
            $mail->Body = self::toHtml($opt['body']);
            $mail->AltBody = $opt['body'];
            $domain = substr(strrchr($gmail['address'], '@'), 1) ?: 'gmail.com';
            $messageId = '<' . bin2hex(random_bytes(12)) . '.jobmail@' . $domain . '>';
            $mail->MessageID = $messageId;
            if (!empty($opt['in_reply_to'])) {
                $mail->addCustomHeader('In-Reply-To', $opt['in_reply_to']);
                $refs = array_filter(array_unique($opt['references'] ?? [$opt['in_reply_to']]));
                $mail->addCustomHeader('References', implode(' ', $refs));
            }
            foreach ($opt['attachments'] ?? [] as [$name, $path, $mime]) {
                $mail->addAttachment($path, $name, PHPMailer::ENCODING_BASE64, $mime);
            }

            if ($useRelay) {
                $mail->preSend();
                return self::sendViaRelay($settings, $mail->getSentMIMEMessage(), $opt['in_reply_to'] ?? null) ?: $messageId;
            }

            $mail->isSMTP();
            $mail->Host = 'smtp.gmail.com';
            $mail->SMTPAuth = true;
            $mail->Username = $gmail['address'];
            $mail->Password = $pass;
            $mail->Timeout = 12;
        } catch (MailerException $e) {
            throw new HttpError(502, 'Could not build the mail: ' . ($mail->ErrorInfo ?: $e->getMessage()));
        }

        // Try each port; move on only when the connection itself fails (a wrong password fails the same on every port).
        $tried = [];
        foreach (self::smtpPorts() as $port) {
            $mail->Port = $port;
            $mail->SMTPSecure = $port === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            try {
                $mail->send();
                return $messageId;
            } catch (MailerException $e) {
                $msg = $mail->ErrorInfo ?: $e->getMessage();
                $mail->smtpClose();
                if (!preg_match('/connect|timed out|10060|stream_socket_client/i', $msg)) {
                    throw new HttpError(502, 'Could not send mail: ' . $msg);
                }
                $tried[] = $port;
            }
        }
        throw new HttpError(502, 'Could not reach Gmail\'s mail server (tried port ' . implode(' and ', $tried) . '). This network or server '
            . 'blocks outgoing mail ports. Use another network, or switch "How mail is sent" to "Apps Script relay" in Settings '
            . '(needed on Render\'s free tier).');
    }

    /** SMTP ports to try, in order. SMTP_PORTS env overrides (e.g. "587,465"). */
    private static function smtpPorts(): array
    {
        $ports = array_values(array_filter(array_map('intval', explode(',', (string) Env::get('SMTP_PORTS', '465,587'))),
            fn($p) => in_array($p, [465, 587], true)));
        return $ports ?: [465, 587];
    }

    /** Sends a raw MIME message through the Apps Script relay; returns the final Message-ID. */
    private static function sendViaRelay(array $settings, string $mime, ?string $inReplyTo): ?string
    {
        if (empty($settings['relay_url']) || empty($settings['relay_secret'])) {
            throw new HttpError(422, 'Set the Apps Script relay URL and secret in Settings (or switch the transport to SMTP).');
        }
        $res = self::relayCall($settings, [
            'action' => 'send',
            'raw' => rtrim(strtr(base64_encode($mime), '+/', '-_'), '='),
            'inReplyTo' => $inReplyTo,
        ]);
        return $res['messageId'] ?? null;
    }

    public static function relayCall(array $settings, array $payload): array
    {
        $ch = curl_init($settings['relay_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload + ['secret' => $settings['relay_secret']]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true, // Apps Script answers with a 302 to googleusercontent.com
            CURLOPT_TIMEOUT => 40,
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        $data = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($data)) {
            throw new HttpError(502, 'Relay did not answer correctly' . ($err ? ": $err" : '. Check the web app is deployed with access "Anyone".'));
        }
        if (empty($data['ok'])) {
            throw new HttpError(502, 'Relay error: ' . ($data['error'] ?? 'unknown'));
        }
        return $data;
    }

    public static function toHtml(string $text): string
    {
        $html = nl2br(Http::e($text));
        $html = preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', $html);
        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#222">' . $html . '</div>';
    }
}
