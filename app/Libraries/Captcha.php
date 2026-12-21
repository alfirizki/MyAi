<?php

namespace App\Libraries;

/**
 * Perlindungan bot untuk daftar, masuk, dan lupa kata sandi.
 * - Cloudflare Turnstile (gratis) bila Site key & Secret diisi di Pengaturan sistem → Keamanan.
 * - Honeypot bawaan: kolom tersembunyi "website" yang hanya diisi bot.
 * - Blokir domain email sekali pakai untuk pendaftaran.
 */
final class Captcha
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const DISPOSABLE = ['mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'sharklasers.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org',
        'yopmail.com', 'throwawaymail.com', 'getnada.com', 'dispostable.com', 'trashmail.com', 'maildrop.cc', 'mailnesia.com', 'mintemail.com', 'fakeinbox.com',
        'emailondeck.com', 'moakt.com', 'tempail.com', 'mohmal.com', 'burnermail.io', 'spamgourmet.com', 'mailcatch.com', 'tempr.email', 'discard.email'];

    public static function configured(): bool
    {
        return trim((string) Settings::get('security.turnstile_site_key')) !== '' && (string) Settings::get('security.turnstile_secret') !== '';
    }

    public static function siteKey(): ?string
    {
        return self::configured() ? trim((string) Settings::get('security.turnstile_site_key')) : null;
    }

    /**
     * @param array $input  payload permintaan (captcha = token Turnstile, website = honeypot)
     * @throws ApiException 422 bila verifikasi gagal
     */
    public static function check(array $input, string $action): void
    {
        if (trim((string) ($input['website'] ?? '')) !== '') {
            log_message('notice', '[captcha] honeypot terisi pada {a} dari {ip}', ['a' => $action, 'ip' => Util::clientIp()]);
            throw new ApiException('Permintaan ditolak. Muat ulang halaman lalu coba lagi.', 422, ['captcha' => true]);
        }
        if (! self::configured()) {
            return;
        }
        $token = (string) ($input['captcha'] ?? '');
        if ($token === '' || strlen($token) > 4096) {
            throw new ApiException('Selesaikan verifikasi anti-robot terlebih dahulu.', 422, ['captcha' => true]);
        }
        try {
            $res = SafeHttp::send('POST', self::VERIFY_URL, ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['secret' => (string) Settings::get('security.turnstile_secret'), 'response' => $token, 'remoteip' => Util::clientIp()]), 10, false, null, 'http.turnstile');
            $data = json_decode($res['body'], true);
        } catch (\Throwable $e) {
            // Cloudflare tidak dapat dihubungi: jangan kunci semua pengguna, catat dan izinkan (rate limit tetap berlaku).
            log_message('warning', '[captcha] verifikasi Turnstile gagal dihubungi: {e}', ['e' => $e->getMessage()]);

            return;
        }
        if (empty($data['success'])) {
            throw new ApiException('Verifikasi anti-robot gagal atau kedaluwarsa. Coba lagi.', 422, ['captcha' => true]);
        }
    }

    /** Domain email sekali pakai (bawaan + daftar admin). */
    public static function disposable(string $email): bool
    {
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        $extra = array_filter(array_map(static fn ($d) => strtolower(trim($d)), preg_split('/[\s,]+/', (string) Settings::get('security.blocked_email_domains'))));

        return $domain !== '' && in_array($domain, array_merge(self::DISPOSABLE, $extra), true);
    }
}
