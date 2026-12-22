<?php

namespace App\Libraries;

/**
 * Salinan backup di luar server: bucket S3-compatible (Cloudflare R2, AWS S3, Backblaze B2, MinIO, Wasabi)
 * atau dokumen ke chat Telegram (bot alert, maks. 50 MB). Kegagalan dicatat & dikabarkan, tidak menggagalkan backup lokal.
 */
final class BackupRemote
{
    public const TELEGRAM_MAX = 49 * 1024 * 1024;

    public static function mode(): string
    {
        return (string) Settings::get('backup.remote');
    }

    /** Unggah satu backup lokal (file .sql.gz + .json). @return array{ok:bool, target:string, detail:string} */
    public static function push(string $id): array
    {
        $mode = self::mode();
        if ($mode === 'none' || $mode === '') {
            return ['ok' => false, 'target' => 'none', 'detail' => 'Salinan luar server tidak diaktifkan.'];
        }
        $dir = Backup::dir();
        $file = $dir . '/' . basename($id) . '.sql.gz';
        $meta = $dir . '/' . basename($id) . '.json';
        try {
            if (! is_file($file)) {
                throw new \RuntimeException('File backup ' . $id . ' tidak ditemukan.');
            }
            $detail = $mode === 's3' ? self::toS3($file, $meta) : self::toTelegram($file, $id);
            Ops::event('backup_remote', 'succeeded', $id, ['target' => $mode, 'detail' => $detail]);

            return ['ok' => true, 'target' => $mode, 'detail' => $detail];
        } catch (\Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 400);
            Ops::event('backup_remote', 'failed', $id, ['target' => $mode, 'error' => $msg]);
            try {
                Alerts::info('Salinan backup ' . $id . ' ke ' . strtoupper($mode) . ' gagal: ' . $msg);
            } catch (\Throwable) {
            }

            return ['ok' => false, 'target' => $mode, 'detail' => $msg];
        }
    }

    /** Uji koneksi dengan file kecil. */
    public static function test(): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'bk');
        file_put_contents($tmp, 'Uji salinan backup ' . Util::appName() . ' ' . gmdate('c') . "\n");
        try {
            $mode = self::mode();
            if ($mode === 's3') {
                return ['ok' => true, 'detail' => self::toS3($tmp, null, 'uji-koneksi.txt')];
            }
            if ($mode === 'telegram') {
                return ['ok' => true, 'detail' => self::toTelegram($tmp, 'uji-koneksi', 'uji-koneksi.txt')];
            }

            return ['ok' => false, 'detail' => 'Pilih tujuan salinan (S3 atau Telegram) lalu simpan terlebih dahulu.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => mb_substr($e->getMessage(), 0, 400)];
        } finally {
            @unlink($tmp);
        }
    }

    /* ------------------------------------------------------------------ S3 */

    private static function toS3(string $file, ?string $metaFile, ?string $name = null): string
    {
        $cfg = self::s3Config();
        $prefix = trim((string) Settings::get('backup.s3_prefix'), '/');
        $key = ($prefix !== '' ? $prefix . '/' : '') . ($name ?? basename($file));
        self::s3Put($cfg, $key, $file, 'application/gzip');
        if ($metaFile && is_file($metaFile)) {
            self::s3Put($cfg, ($prefix !== '' ? $prefix . '/' : '') . basename($metaFile), $metaFile, 'application/json');
        }

        return 's3://' . $cfg['bucket'] . '/' . $key;
    }

    private static function s3Config(): array
    {
        $endpoint = rtrim(trim((string) Settings::get('backup.s3_endpoint')), '/');
        $cfg = [
            'endpoint' => $endpoint, 'region' => trim((string) Settings::get('backup.s3_region')) ?: 'auto',
            'bucket' => trim((string) Settings::get('backup.s3_bucket')), 'key' => trim((string) Settings::get('backup.s3_access_key')),
            'secret' => (string) Settings::get('backup.s3_secret_key'),
        ];
        if (! preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $endpoint)) {
            throw new \RuntimeException('Endpoint S3 harus https://host tanpa path.');
        }
        if (! preg_match('/^[a-z0-9][a-z0-9.-]{1,62}$/', $cfg['bucket'])) {
            throw new \RuntimeException('Nama bucket S3 tidak valid.');
        }
        if ($cfg['key'] === '' || $cfg['secret'] === '') {
            throw new \RuntimeException('Access key dan secret key S3 wajib diisi.');
        }

        return $cfg;
    }

    private static function s3Put(array $cfg, string $key, string $file, string $type): void
    {
        $host = (string) parse_url($cfg['endpoint'], PHP_URL_HOST);
        $port = parse_url($cfg['endpoint'], PHP_URL_PORT);
        $hostHeader = $host . ($port ? ':' . $port : '');
        $path = '/' . $cfg['bucket'] . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $hash = hash_file('sha256', $file);
        $amzDate = gmdate('Ymd\THis\Z');
        $headers = ['content-type' => $type, 'host' => $hostHeader, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $amzDate];
        $auth = self::sigV4('PUT', $path, '', $headers, $hash, $cfg['key'], $cfg['secret'], $cfg['region'], 's3', $amzDate);
        SafeHttp::assertUrl($cfg['endpoint'] . $path, false);
        $fh = fopen($file, 'rb');
        $ch = curl_init($cfg['endpoint'] . $path);
        $list = ['Authorization: ' . $auth];
        foreach ($headers as $k => $v) {
            if ($k !== 'host') {
                $list[] = $k . ': ' . $v;
            }
        }
        curl_setopt_array($ch, [
            CURLOPT_PUT => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => filesize($file), CURLOPT_HTTPHEADER => $list,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 600, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        if ($status < 200 || $status >= 300) {
            $code = preg_match('#<Code>([^<]+)</Code>#', $body, $m) ? $m[1] : '';
            throw new \RuntimeException('Unggah S3 gagal (HTTP ' . $status . ($code ? ' ' . $code : '') . ($err ? ', ' . $err : '') . ').');
        }
    }

    /**
     * Tanda tangan AWS Signature Version 4. $headers: nama huruf kecil => nilai (termasuk host & x-amz-date).
     * @return string nilai header Authorization
     */
    public static function sigV4(string $method, string $path, string $query, array $headers, string $payloadHash, string $accessKey, string $secret, string $region, string $service, string $amzDate): string
    {
        ksort($headers);
        $canonHeaders = '';
        foreach ($headers as $k => $v) {
            $canonHeaders .= strtolower($k) . ':' . trim((string) $v) . "\n";
        }
        $signed = implode(';', array_map('strtolower', array_keys($headers)));
        $canonical = implode("\n", [$method, $path, $query, $canonHeaders, $signed, $payloadHash]);
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . $region . '/' . $service . '/aws4_request';
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);
        $k = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', $service, $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);

        return 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . hash_hmac('sha256', $toSign, $k);
    }

    /* ------------------------------------------------------------------ Telegram */

    private static function toTelegram(string $file, string $id, ?string $name = null): string
    {
        $bot = (string) Settings::get('alerts.telegram_bot_token');
        $chat = trim((string) Settings::get('alerts.telegram_chat_id'));
        if ($bot === '' || $chat === '') {
            throw new \RuntimeException('Isi token bot & chat ID Telegram di bagian Alert terlebih dahulu.');
        }
        if (filesize($file) > self::TELEGRAM_MAX) {
            throw new \RuntimeException('Backup lebih dari 49 MB; Telegram bot tidak bisa menerimanya. Pakai S3/R2.');
        }
        $ch = curl_init('https://api.telegram.org/bot' . $bot . '/sendDocument');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_POSTFIELDS => ['chat_id' => $chat, 'caption' => 'Backup ' . Util::appName() . ' · ' . $id,
                'document' => new \CURLFile($file, 'application/octet-stream', $name ?? basename($file))],
        ]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $j = json_decode($body, true);
        if ($status >= 300 || ! is_array($j) || empty($j['ok'])) {
            throw new \RuntimeException('Kirim ke Telegram gagal (HTTP ' . $status . ($err ? ', ' . str_replace($bot, '***', $err) : '') . (is_array($j) && isset($j['description']) ? ': ' . $j['description'] : '') . ').');
        }

        return 'telegram chat ' . $chat;
    }
}
