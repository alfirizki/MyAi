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

    /**
     * Rentang bulan kalender WIB (GMT+7) dari "YYYY-MM", dikembalikan sebagai waktu UTC [awal, akhir) untuk query.
     * Mis. "2027-01" → ["2027-01", "2026-12-31 17:00:00", "2027-01-31 17:00:00"].
     */
    public static function monthRange(?string $month = null, ?int $now = null): array
    {
        $tz = new \DateTimeZone(Period::TZ);
        $month = $month && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : self::localMonth($now);
        $start = new \DateTimeImmutable($month . '-01 00:00:00', $tz);

        return [$month, Period::utc($start), Period::utc($start->modify('+1 month'))];
    }

    /**
     * Naikkan memory_limit untuk proses berat (ekstraksi lampiran, pembuatan dokumen, verifikasi, backup) bila batas
     * saat ini lebih kecil. Banyak instalasi (mis. Termux) memakai bawaan 128 MB. Atur lewat `chatai.heavyMemoryLimit`.
     */
    public static function raiseMemory(): void
    {
        $target = (string) env('chatai.heavyMemoryLimit', '512M');
        $bytes = static function (string $v): int {
            $v = trim($v);
            if ($v === '' || $v === '-1') {
                return -1;
            }
            $n = (int) $v;

            return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
        };
        $current = $bytes((string) ini_get('memory_limit'));
        $want = $bytes($target);
        if ($current !== -1 && ($want === -1 || $want > $current)) {
            @ini_set('memory_limit', $target);
        }
    }

    /** Bulan berjalan menurut WIB ("YYYY-MM"). */
    public static function localMonth(?int $now = null): string
    {
        return (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone(Period::TZ))->format('Y-m');
    }

    public static function normalizeEmail(mixed $email): string
    {
        return strtolower(trim((string) $email));
    }

    public static function validEmail(string $email): bool
    {
        return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Rentang IP Cloudflare (https://www.cloudflare.com/ips/). */
    public const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Jaringan lokal/privat: cloudflared, Nginx, atau load balancer di mesin/jaringan yang sama. */
    private const PRIVATE_RANGES = ['127.0.0.0/8', '::1/128', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7', '100.64.0.0/10'];

    /**
     * IP asli pengunjung. Header proxy (CF-Connecting-IP / X-Forwarded-For) hanya dipercaya bila koneksi datang
     * dari proxy tepercaya (jaringan lokal seperti cloudflared, rentang Cloudflare, atau daftar admin),
     * sehingga pengunjung tidak bisa memalsukan IP dengan mengirim header sendiri.
     */
    public static function clientIp(): string
    {
        return self::ipInfo()['ip'];
    }

    /** @return array{ip:string, remote:string, via:string, cf:string, xff:string, mode:string} */
    public static function ipInfo(): array
    {
        $server = service('request')->getServer(['REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_RAY', 'HTTP_CF_IPCOUNTRY', 'HTTP_TRUE_CLIENT_IP', 'HTTP_FORWARDED', 'HTTP_X_FORWARDED_PROTO', 'HTTP_CDN_LOOP']);
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        $cf = trim((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));
        $xff = trim((string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''));
        $mode = 'auto';
        try {
            $mode = (string) Settings::get('security.proxy_mode');
        } catch (\Throwable) {
            // tabel belum ada
        }
        $out = ['ip' => filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '0.0.0.0', 'remote' => $remote, 'via' => 'remote', 'cf' => $cf, 'xff' => $xff, 'mode' => $mode,
            'trusted' => self::trustedProxy($remote, $mode === 'none' ? 'auto' : $mode), 'private' => self::trustedProxy($remote, 'forwarded') && ! self::ipInRangeList($remote, self::listTrusted()),
            'cloudflare_edge' => self::ipInRangeList($remote, self::CLOUDFLARE_RANGES)];
        if ($mode === 'none' || ! self::trustedProxy($remote, $mode)) {
            return $out;
        }
        if (in_array($mode, ['auto', 'cloudflare'], true) && filter_var($cf, FILTER_VALIDATE_IP)) {
            return ['ip' => $cf, 'via' => 'cf-connecting-ip'] + $out;
        }
        if (in_array($mode, ['auto', 'forwarded'], true) && $xff !== '') {
            // Ambil dari kanan: lewati hop yang merupakan proxy tepercaya; entri paling kiri bisa dipalsukan klien.
            $hops = array_reverse(array_map('trim', explode(',', $xff)));
            foreach ($hops as $hop) {
                if (! filter_var($hop, FILTER_VALIDATE_IP)) {
                    break;
                }
                if (! self::trustedProxy($hop, $mode)) {
                    return ['ip' => $hop, 'via' => 'x-forwarded-for'] + $out;
                }
                $out['ip'] = $hop;
                $out['via'] = 'x-forwarded-for';
            }
        }

        return $out;
    }

    /**
     * Header proxy yang diterima server pada request ini, untuk diagnosis admin (bukan untuk menentukan IP).
     * @return array<string, string>
     */
    public static function proxyHeaders(): array
    {
        $map = ['HTTP_CF_CONNECTING_IP' => 'CF-Connecting-IP', 'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For', 'HTTP_X_REAL_IP' => 'X-Real-IP',
            'HTTP_TRUE_CLIENT_IP' => 'True-Client-IP', 'HTTP_FORWARDED' => 'Forwarded', 'HTTP_CF_RAY' => 'CF-Ray', 'HTTP_CF_IPCOUNTRY' => 'CF-IPCountry',
            'HTTP_X_FORWARDED_PROTO' => 'X-Forwarded-Proto', 'HTTP_CDN_LOOP' => 'CDN-Loop'];
        $server = service('request')->getServer(array_keys($map));
        $out = [];
        foreach ($map as $k => $label) {
            $v = trim((string) ($server[$k] ?? ''));
            $out[$label] = mb_substr($v, 0, 200);
        }

        return $out;
    }

    private static function listTrusted(): array
    {
        try {
            return preg_split('/[\s,]+/', (string) Settings::get('security.trusted_proxies'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    private static function ipInRangeList(string $ip, array $ranges): bool
    {
        foreach ($ranges as $r) {
            if (self::ipInRange($ip, $r)) {
                return true;
            }
        }

        return false;
    }

    private static function trustedProxy(string $ip, string $mode): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $ranges = self::PRIVATE_RANGES;
        if ($mode !== 'forwarded') {
            $ranges = array_merge($ranges, self::CLOUDFLARE_RANGES);
        }
        try {
            $ranges = array_merge($ranges, preg_split('/[\s,]+/', (string) Settings::get('security.trusted_proxies'), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        } catch (\Throwable) {
        }
        foreach ($ranges as $range) {
            if (self::ipInRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /** IP termasuk CIDR (IPv4/IPv6) atau sama persis dengan IP. */
    public static function ipInRange(string $ip, string $range): bool
    {
        [$net, $bits] = array_pad(explode('/', trim($range), 2), 2, null);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton((string) $net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $max = strlen($ipBin) * 8;
        $bits = $bits === null || $bits === '' ? $max : (int) $bits;
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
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
