<?php
/**
 * E-mail through PHP mail() (cPanel exim) — no SMTP library, no Composer (ADR assumption 13).
 * transport 'log' writes to storage/logs/mail.log for local development.
 * Only called from the outbox worker, never inside a request transaction.
 */

declare(strict_types=1);

final class Mailer
{
    public static function send(string $to, string $subject, string $text): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $fromEmail = (string) Config::get('mail.from_email', 'no-reply@localhost');
        $fromName = str_replace(["\r", "\n", '"'], '', (string) Config::get('mail.from_name', 'POS'));
        if (Config::get('mail.transport', 'mail') === 'log') {
            $dir = (string) Config::get('app.log_path');
            @file_put_contents($dir . '/mail.log', '[' . Clock::now() . "] TO: $to\nSUBJECT: $subject\n$text\n-----\n", FILE_APPEND | LOCK_EX);
            return true;
        }
        $headers = [
            'From'                      => '"' . $fromName . '" <' . $fromEmail . '>',
            'Reply-To'                  => $fromEmail,
            'MIME-Version'              => '1.0',
            'Content-Type'              => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
            'X-Mailer'                  => 'SaaS-POS',
        ];
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        return @mail($to, $encodedSubject, $text, $headers, '-f' . $fromEmail);
    }
}
