<?php

namespace App\Libraries;

use Config\Email;

/**
 * Pengiriman email via SMTP. Sumber konfigurasi: Pengaturan sistem (admin UI) → fallback .env (Config\Email).
 * Nonaktif bila host SMTP & email pengirim kosong.
 */
final class Mailer
{
    /** @return array{protocol:string,SMTPHost:string,SMTPPort:int,SMTPUser:string,SMTPPass:string,SMTPCrypto:string,fromEmail:string,fromName:string,source:string} */
    public static function config(): array
    {
        if (trim((string) Settings::get('mail.host')) !== '') {
            return [
                'protocol' => 'smtp', 'SMTPHost' => (string) Settings::get('mail.host'), 'SMTPPort' => (int) Settings::get('mail.port'),
                'SMTPUser' => (string) Settings::get('mail.user'), 'SMTPPass' => (string) Settings::get('mail.pass'),
                'SMTPCrypto' => (string) Settings::get('mail.crypto'), 'fromEmail' => (string) Settings::get('mail.from_email'),
                'fromName' => (string) Settings::get('mail.from_name'), 'source' => 'settings',
            ];
        }
        $cfg = config(Email::class);

        return [
            'protocol' => (string) $cfg->protocol, 'SMTPHost' => trim((string) $cfg->SMTPHost), 'SMTPPort' => (int) $cfg->SMTPPort,
            'SMTPUser' => (string) $cfg->SMTPUser, 'SMTPPass' => (string) $cfg->SMTPPass, 'SMTPCrypto' => (string) $cfg->SMTPCrypto,
            'fromEmail' => trim((string) $cfg->fromEmail), 'fromName' => (string) $cfg->fromName, 'source' => 'env',
        ];
    }

    /** Tes otomatis: bila diisi array, email ditampung di sini (tidak dikirim). */
    public static ?array $outbox = null;

    public static function configured(): bool
    {
        if (self::$outbox !== null) {
            return true;
        }
        $c = self::config();

        return ($c['protocol'] === 'smtp' && $c['SMTPHost'] !== '' && $c['fromEmail'] !== '')
            || (in_array($c['protocol'], ['sendmail', 'mail'], true) && env('chatai.mailEnabled', false));
    }

    public static function status(): array
    {
        $ok = self::configured();

        return ['status' => $ok ? 'configured' : 'not-configured', 'transport' => $ok ? self::config()['protocol'] : 'none', 'sends' => $ok];
    }

    /** @return bool|string true bila terkirim; string pesan error bila $returnError */
    public static function send(string $to, string $subject, string $text, bool $returnError = false): bool|string
    {
        if (self::$outbox !== null) {
            self::$outbox[] = ['to' => $to, 'subject' => $subject, 'text' => $text];

            return true;
        }
        if (! self::configured()) {
            return $returnError ? 'Email belum dikonfigurasi.' : false;
        }
        $c = self::config();
        $email = new \CodeIgniter\Email\Email(config(Email::class));
        $email->initialize([
            'protocol' => $c['protocol'], 'SMTPHost' => $c['SMTPHost'], 'SMTPPort' => $c['SMTPPort'], 'SMTPUser' => $c['SMTPUser'],
            'SMTPPass' => $c['SMTPPass'], 'SMTPCrypto' => $c['SMTPCrypto'], 'SMTPTimeout' => 15, 'mailType' => 'text', 'charset' => 'UTF-8', 'CRLF' => "\r\n", 'newline' => "\r\n",
        ]);
        $email->setFrom($c['fromEmail'], $c['fromName'] ?: config(\Config\ChatAI::class)->appName);
        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMessage($text);
        $ok = $email->send(false);
        if (! $ok) {
            $err = trim(preg_replace('/\s+/', ' ', strip_tags($email->printDebugger([]))) ?? '');
            log_message('error', '[mail] gagal kirim: {err}', ['err' => mb_substr($err, 0, 500)]);

            return $returnError ? ('Gagal mengirim: ' . mb_substr($err, 0, 300)) : false;
        }

        return true;
    }
}
