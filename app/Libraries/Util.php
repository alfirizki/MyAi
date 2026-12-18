<?php

namespace App\Libraries;

/** Utilitas kecil yang dipakai lintas layanan. */
final class Util
{
    private static ?string $correlationId = null;

    /** Waktu UTC format DATETIME MariaDB. */
    public static function now(int $offsetSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
    }

    public static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);

        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20));
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
    }

    public static function token(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** ID korelasi per request (dari header X-Request-Id yang valid, atau acak). */
    public static function correlationId(): string
    {
        if (self::$correlationId === null) {
            $incoming = service('request')->getHeaderLine('X-Request-Id');
            self::$correlationId = preg_match('/^[a-f0-9]{32}$/', $incoming) ? $incoming : bin2hex(random_bytes(16));
        }

        return self::$correlationId;
    }

    /** Rentang bulan UTC [awal, akhir) dari "YYYY-MM". */
    public static function monthRange(?string $month = null): array
    {
        $month = $month && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : gmdate('Y-m');
        $start = $month . '-01 00:00:00';
        $end = gmdate('Y-m-d H:i:s', strtotime($start . ' UTC +1 month'));

        return [$month, $start, $end];
    }

    public static function normalizeEmail(mixed $email): string
    {
        return strtolower(trim((string) $email));
    }

    public static function validEmail(string $email): bool
    {
        return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function clientIp(): string
    {
        return (string) service('request')->getIPAddress();
    }

    public static function userAgent(): string
    {
        return mb_substr((string) service('request')->getUserAgent()->getAgentString(), 0, 255);
    }

    /** Judul ringkas dari teks bebas. */
    public static function title(string $text, int $max = 60): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, $max);
    }

    /** Nama aplikasi: Pengaturan sistem → Aplikasi, atau Config\ChatAI::$appName bila kosong. */
    public static function appName(): string
    {
        $name = trim((string) Settings::get('app.name'));

        return $name !== '' ? $name : config(\Config\ChatAI::class)->appName;
    }
}
