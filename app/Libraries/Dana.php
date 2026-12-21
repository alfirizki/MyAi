<?php

namespace App\Libraries;

/**
 * Integrasi DANA Payment Gateway (SNAP BI) untuk QRIS dinamis otomatis.
 *
 * Mengikuti SDK resmi DANA (github.com/dana-id/dana-php):
 * - Header X-TIMESTAMP (GMT+7), X-PARTNER-ID (Client ID), X-EXTERNAL-ID, CHANNEL-ID 95221, ORIGIN, X-SIGNATURE.
 * - X-SIGNATURE = base64( SHA256withRSA( "POST:<path>:<sha256 hex lowercase dari body JSON minified>:<timestamp>" ) )
 *   dengan kunci privat merchant. Tidak memakai access token untuk Payment Gateway.
 * - Create Order (QRIS)  : POST /payment-gateway/v1.0/debit/payment-host-to-host.htm, payOption NETWORK_PAY_PG_QRIS,
 *                          kode QR di additionalInfo.paymentCode. Sukses 2005400.
 * - Query Payment        : POST /payment-gateway/v1.0/debit/status.htm (serviceCode 54). Sukses 2005500,
 *                          latestTransactionStatus 00 = lunas, 01 = menunggu, 02 = sedang dibayar (anggap lunas),
 *                          05 = dibatalkan/kedaluwarsa, 07 = tidak ditemukan.
 * - Cancel Order         : POST /payment-gateway/v1.0/debit/cancel.htm. Sukses 2005700.
 * - Finish Notify (webhook dari DANA): POST /v1.0/debit/notify, diverifikasi dengan kunci publik DANA
 *   (string yang sama dengan format di atas). Balasan sukses {"responseCode":"2005600","responseMessage":"Successful"}.
 */
final class Dana
{
    public const PATH_CREATE = '/payment-gateway/v1.0/debit/payment-host-to-host.htm';
    public const PATH_QUERY = '/payment-gateway/v1.0/debit/status.htm';
    public const PATH_CANCEL = '/payment-gateway/v1.0/debit/cancel.htm';
    public const PATH_NOTIFY = '/v1.0/debit/notify';
    public const CHANNEL_ID = '95221';

    /** Penggantian HTTP khusus tes otomatis (lihat SafeHttp::$fake). Waktu tetap untuk tes signature. */
    public static ?string $fixedTimestamp = null;

    public static function configured(): bool
    {
        return (bool) Settings::get('billing.dana_enabled')
            && Settings::get('billing.dana_merchant_id') !== ''
            && Settings::get('billing.dana_client_id') !== ''
            && Settings::get('billing.dana_private_key') !== ''
            && Settings::get('billing.dana_store_id') !== '';
    }

    public static function baseUrl(): string
    {
        return Settings::get('billing.dana_env') === 'production' ? 'https://api.saas.dana.id' : 'https://api.sandbox.dana.id';
    }

    public static function notifyUrl(): string
    {
        return rtrim(base_url(), '/') . self::PATH_NOTIFY;
    }

    /* ------------------------------------------------------------------ kunci & signature */

    /** Rapikan kunci PEM yang ditempel tanpa baris baru / tanpa header (seperti SnapHeader::convertToPEM di SDK). */
    public static function pem(string $key, string $type): string
    {
        $key = trim(str_replace(['\\n', "\r\n", "\r"], "\n", $key));
        foreach (["{$type} KEY", "RSA {$type} KEY"] as $label) {
            $head = "-----BEGIN {$label}-----";
            $foot = "-----END {$label}-----";
            if (str_contains($key, $head) && str_contains($key, $foot)) {
                $body = preg_replace('/\s+/', '', explode($foot, explode($head, $key, 2)[1], 2)[0]);

                return $head . "\n" . chunk_split($body, 64, "\n") . $foot;
            }
        }
        $body = chunk_split((string) preg_replace('/\s+/', '', $key), 64, "\n");

        return "-----BEGIN {$type} KEY-----\n" . $body . "-----END {$type} KEY-----";
    }

    public static function timestamp(): string
    {
        return self::$fixedTimestamp ?? (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d\TH:i:sP');
    }

    /** "<METHOD>:<path>:<sha256 lowercase hex body minified>:<timestamp>" */
    public static function stringToSign(string $method, string $path, string $body, string $timestamp): string
    {
        return strtoupper($method) . ':' . $path . ':' . strtolower(hash('sha256', self::minify($body))) . ':' . $timestamp;
    }

    public static function sign(string $method, string $path, string $body, string $timestamp, ?string $privateKey = null): string
    {
        $key = openssl_pkey_get_private(self::pem($privateKey ?? (string) Settings::get('billing.dana_private_key'), 'PRIVATE'));
        if ($key === false) {
            throw new ApiException('Kunci privat DANA tidak valid. Buat ulang pasangan kunci di Pengaturan sistem → DANA.', 500);
        }
        $sig = '';
        if (! openssl_sign(self::stringToSign($method, $path, $body, $timestamp), $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new ApiException('Gagal membuat signature DANA.', 500);
        }

        return base64_encode($sig);
    }

    /** Verifikasi X-SIGNATURE dari DANA (webhook) dengan kunci publik DANA. */
    public static function verify(string $method, string $path, string $body, string $timestamp, string $signature, ?string $publicKey = null): bool
    {
        $pub = openssl_pkey_get_public(self::pem($publicKey ?? (string) Settings::get('billing.dana_public_key'), 'PUBLIC'));
        $raw = base64_decode($signature, true);
        if ($pub === false || $raw === false || $timestamp === '') {
            return false;
        }
        // DANA menandatangani body minified; coba juga body apa adanya (sama seperti WebhookParser SDK).
        foreach (array_unique([self::minify($body), $body]) as $form) {
            $str = strtoupper($method) . ':' . $path . ':' . strtolower(hash('sha256', $form)) . ':' . $timestamp;
            if (openssl_verify($str, $raw, $pub, OPENSSL_ALGO_SHA256) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function minify(string $json): string
    {
        $decoded = json_decode($json);
        if ($json === '' || json_last_error() !== JSON_ERROR_NONE) {
            return $json;
        }

        return (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Pasangan kunci RSA 2048 baru untuk merchant: [privat PEM, publik PEM]. Kunci publik diunggah ke dashboard DANA. */
    public static function generateKeyPair(): array
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($res === false) {
            throw new ApiException('OpenSSL gagal membuat kunci.', 500);
        }
        openssl_pkey_export($res, $private);

        return [$private, openssl_pkey_get_details($res)['key']];
    }

    /* ------------------------------------------------------------------ API */

    public static function money(int $amountMinor): array
    {
        return ['value' => number_format($amountMinor, 2, '.', ''), 'currency' => 'IDR'];
    }

    private static function jakarta(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Jakarta'))->format('Y-m-d\TH:i:sP');
    }

    /** Kirim request bertanda tangan ke DANA. */
    public static function call(string $path, array $body): array
    {
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ts = self::timestamp();
        $origin = rtrim(base_url(), '/');
        $headers = [
            'Content-Type: application/json',
            'X-TIMESTAMP: ' . $ts,
            'X-PARTNER-ID: ' . Settings::get('billing.dana_client_id'),
            'X-EXTERNAL-ID: ' . substr(str_replace('-', '', Util::uuid4()), 0, 32),
            'CHANNEL-ID: ' . self::CHANNEL_ID,
            'ORIGIN: ' . $origin,
            'X-SIGNATURE: ' . self::sign('POST', $path, $json, $ts),
        ];
        $res = SafeHttp::send('POST', self::baseUrl() . $path, $headers, $json, 20, false, null, 'http.dana');
        $data = json_decode($res['body'], true);
        if (! is_array($data)) {
            throw new ApiException('DANA tidak merespons dengan benar (HTTP ' . $res['status'] . ').', 502);
        }

        return $data;
    }

    private static function fail(string $what, array $res): ApiException
    {
        return new ApiException('DANA ' . $what . ' gagal: ' . mb_substr((string) ($res['responseMessage'] ?? 'tanpa pesan'), 0, 160)
            . ' (' . ($res['responseCode'] ?? '?') . ')', 502, ['dana_code' => $res['responseCode'] ?? null]);
    }

    /**
     * Buat order QRIS untuk invoice. Mengembalikan kode QR (string EMV), referenceNo DANA, dan batas waktu (UTC).
     * $partnerRef maks. 25 karakter (aturan QRIS DANA).
     */
    public static function createQris(array $inv, string $partnerRef, string $title): array
    {
        $minutes = max(5, min(1440, (int) Settings::get('billing.dana_qr_minutes')));
        $until = min(strtotime($inv['due_at'] . ' UTC') ?: time() + 3600, time() + $minutes * 60);
        $untilUtc = gmdate('Y-m-d H:i:s', $until);
        $amount = self::money((int) $inv['amount_minor']);
        $base = rtrim(base_url(), '/');
        $res = self::call(self::PATH_CREATE, [
            'partnerReferenceNo' => $partnerRef,
            'merchantId'         => (string) Settings::get('billing.dana_merchant_id'),
            'externalStoreId'    => (string) Settings::get('billing.dana_store_id'),
            'amount'             => $amount,
            'validUpTo'          => self::jakarta($untilUtc),
            'urlParams'          => [
                ['url' => $base . '/?view=toko', 'type' => 'PAY_RETURN', 'isDeeplink' => 'N'],
                ['url' => self::notifyUrl(), 'type' => 'NOTIFICATION', 'isDeeplink' => 'N'],
            ],
            'payOptionDetails'   => [['payMethod' => 'NETWORK_PAY', 'payOption' => 'NETWORK_PAY_PG_QRIS', 'transAmount' => $amount]],
            'additionalInfo'     => [
                'mcc'     => (string) Settings::get('billing.dana_mcc'),
                'envInfo' => ['sourcePlatform' => 'IPG', 'terminalType' => 'SYSTEM'],
                'order'   => ['orderTitle' => mb_substr($title, 0, 64), 'scenario' => 'API'],
            ],
        ]);
        $qr = (string) ($res['additionalInfo']['paymentCode'] ?? '');
        if (($res['responseCode'] ?? '') !== '2005400' || $qr === '') {
            throw self::fail('membuat QRIS', $res);
        }

        return ['qr' => $qr, 'reference_no' => (string) ($res['referenceNo'] ?? ''), 'valid_until' => $untilUtc];
    }

    /** Cek status order. Mengembalikan 'paid' | 'pending' | 'closed' | 'not_found' beserta data mentah. */
    public static function query(string $partnerRef, ?string $referenceNo = null): array
    {
        $body = ['originalPartnerReferenceNo' => $partnerRef, 'serviceCode' => '54', 'merchantId' => (string) Settings::get('billing.dana_merchant_id')];
        if ($referenceNo) {
            $body['originalReferenceNo'] = $referenceNo;
        }
        $res = self::call(self::PATH_QUERY, $body);
        if (($res['responseCode'] ?? '') !== '2005500') {
            throw self::fail('cek status', $res);
        }

        return ['state' => self::state((string) ($res['latestTransactionStatus'] ?? '')), 'raw' => $res];
    }

    public static function cancel(string $partnerRef, ?string $referenceNo = null): bool
    {
        $body = ['originalPartnerReferenceNo' => $partnerRef, 'merchantId' => (string) Settings::get('billing.dana_merchant_id'), 'reason' => 'Invoice dibatalkan'];
        if ($referenceNo) {
            $body['originalReferenceNo'] = $referenceNo;
        }

        return (self::call(self::PATH_CANCEL, $body)['responseCode'] ?? '') === '2005700';
    }

    /** 00 lunas, 02 sedang dibayar tetapi pembayaran sukses (SDK: "Mark Payment as Success"). */
    public static function state(string $code): string
    {
        return match ($code) {
            '00', '02' => 'paid',
            '01' => 'pending',
            '05' => 'closed',
            '07' => 'not_found',
            default => 'pending',
        };
    }
}
