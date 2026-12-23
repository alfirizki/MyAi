<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Klien HTTP keluar dengan proteksi SSRF (dipakai provider AI, mesin pencari, Midtrans, webhook alert):
 * https saja (http hanya bila allowPrivate), host di-resolve & wajib IP publik, IP dipin (anti DNS rebinding),
 * tanpa redirect, ukuran respons dibatasi. Durasi tiap panggilan dicatat sebagai span di metrik.
 */
final class SafeHttp
{
    public const MAX_RESPONSE = 8 * 1024 * 1024;

    public static function assertUrl(string $url, bool $allowPrivate = false): array
    {
        $parts = parse_url($url);
        if (! $parts || empty($parts['host']) || ! in_array($parts['scheme'] ?? '', $allowPrivate ? ['https', 'http'] : ['https'], true)) {
            throw new ApiException('URL harus diawali https:// dan valid.', 422);
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ApiException('URL tidak boleh memuat kredensial.', 422);
        }
        $host = $parts['host'];
        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? 'https') === 'https' ? 443 : 80));
        $ips = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? [trim($host, '[]')] : array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        if (! $ips && ($fallback = gethostbyname($host)) !== $host) {
            $ips = [$fallback];
        }
        if (! $ips) {
            throw new ApiException('Host ' . $host . ' tidak dapat di-resolve.', 502);
        }
        foreach ($ips as $ip) {
            if (! $allowPrivate && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new ApiException('Host mengarah ke alamat jaringan privat/reserved dan diblokir (SSRF protection).', 422);
            }
        }

        return [$host, $port, $ips[0]];
    }

    /**
     * @param callable(string):void|null $onChunk  bila diisi, body dialirkan ke callback (streaming) dan tidak dikembalikan
     * @return array{status:int, body:string}
     */
    /** Khusus tes otomatis (ENVIRONMENT=testing): fn(method, url, headers, body) => ['status'=>int,'body'=>string]. */
    public static ?\Closure $fake = null;

    /**
     * Dipanggil paling sering tiap HEARTBEAT_EVERY detik selama menunggu respons HTTP (mis. chat streaming
     * mengirim komentar SSE agar proxy/browser tidak memutus koneksi yang diam saat pencarian web / model berpikir).
     */
    public static ?\Closure $heartbeat = null;
    public const HEARTBEAT_EVERY = 8;
    private static float $lastBeat = 0;

    public static function beat(): void
    {
        if (self::$heartbeat !== null && microtime(true) - self::$lastBeat >= self::HEARTBEAT_EVERY) {
            self::$lastBeat = microtime(true);
            (self::$heartbeat)();
        }
    }

    public static function send(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30, bool $allowPrivate = false, ?callable $onChunk = null, string $span = 'http'): array
    {
        if (self::$fake !== null && ENVIRONMENT === 'testing') {
            return (self::$fake)($method, $url, $headers, $body) + ['headers' => []];
        }
        [$host, $port, $ip] = self::assertUrl($url, $allowPrivate);
        $received = '';
        $abort = null;
        $start = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => array_merge(array_values(array_filter($headers, static fn ($h) => stripos($h, 'Accept-Encoding:') !== 0)), ['X-Request-Id: ' . Util::correlationId()]),
            // "Accept-Encoding" diminta: biarkan curl mengirim & membuka gzip/deflate sendiri.
            CURLOPT_ENCODING       => array_filter($headers, static fn ($h) => stripos($h, 'Accept-Encoding:') === 0) ? '' : null,
            CURLOPT_RESOLVE        => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | ($allowPrivate ? CURLPROTO_HTTP : 0),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'ChatAI/1.0',
            CURLOPT_NOPROGRESS     => self::$heartbeat === null,
            CURLOPT_XFERINFOFUNCTION => static function (): int {
                self::beat();

                return 0;
            },
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$received, $onChunk, &$abort): int {
                if (strlen($received) + strlen($chunk) > self::MAX_RESPONSE) {
                    return 0;
                }
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if ($onChunk && $status > 0 && $status < 400) {
                    try {
                        $onChunk($chunk);
                    } catch (\Throwable $e) {
                        $abort = $e; // hentikan transfer; dilempar ulang setelah curl_exec

                        return 0;
                    }
                    $received .= strlen($received) < 4096 ? $chunk : '';
                } else {
                    $received .= $chunk;
                }

                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        Metrics::record($span, $abort ? 499 : ($ok === false ? 599 : $status), (microtime(true) - $start) * 1000);
        if ($abort) {
            throw $abort;
        }
        if ($ok === false) {
            throw new ApiException('Layanan ' . $host . ' tidak dapat dihubungi: ' . ($error ?: 'koneksi gagal') . '.', 502);
        }

        return ['status' => $status, 'body' => $received];
    }
}
