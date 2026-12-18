<?php

namespace App\Libraries;

/**
 * Integrasi Midtrans Snap (checkout) + HTTP notification.
 * Keamanan notifikasi: signature_key = SHA512(order_id + status_code + gross_amount + server_key) DAN status
 * dikonfirmasi ulang ke API status Midtrans sebelum langganan diaktifkan.
 */
final class Midtrans
{
    public static function configured(): bool
    {
        return Settings::get('billing.gateway') === 'midtrans' && Settings::get('billing.midtrans_server_key') !== '';
    }

    private static function production(): bool
    {
        return (bool) Settings::get('billing.midtrans_production');
    }

    private static function auth(): array
    {
        return ['Authorization: Basic ' . base64_encode(Settings::get('billing.midtrans_server_key') . ':'), 'Accept: application/json', 'Content-Type: application/json'];
    }

    /** @return array{token:string, redirect_url:string} */
    public static function createTransaction(string $orderId, int $amount, string $itemName, string $email, string $finishUrl): array
    {
        $url = self::production() ? 'https://app.midtrans.com/snap/v1/transactions' : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
        $res = SafeHttp::send('POST', $url, self::auth(), json_encode([
            'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $amount],
            'item_details' => [['id' => mb_substr($orderId, 0, 50), 'price' => $amount, 'quantity' => 1, 'name' => mb_substr($itemName, 0, 50)]],
            'customer_details' => ['email' => $email],
            'callbacks' => ['finish' => $finishUrl],
            'expiry' => ['unit' => 'hours', 'duration' => 24],
        ], JSON_UNESCAPED_SLASHES), 30, false, null, 'http.midtrans_snap');
        $json = json_decode($res['body'], true);
        if ($res['status'] >= 400 || empty($json['redirect_url'])) {
            $msg = is_array($json) ? implode('; ', (array) ($json['error_messages'] ?? [])) : '';
            throw new ApiException('Midtrans menolak transaksi (HTTP ' . $res['status'] . ')' . ($msg ? ': ' . mb_substr($msg, 0, 200) : '.'), 502);
        }

        return ['token' => (string) ($json['token'] ?? ''), 'redirect_url' => (string) $json['redirect_url']];
    }

    public static function validSignature(array $n): bool
    {
        $expected = hash('sha512', ($n['order_id'] ?? '') . ($n['status_code'] ?? '') . ($n['gross_amount'] ?? '') . Settings::get('billing.midtrans_server_key'));

        return is_string($n['signature_key'] ?? null) && hash_equals($expected, $n['signature_key']);
    }

    /** Konfirmasi ulang status ke API Midtrans. */
    public static function status(string $orderId): array
    {
        $base = self::production() ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
        $res = SafeHttp::send('GET', $base . '/v2/' . rawurlencode($orderId) . '/status', self::auth(), null, 20, false, null, 'http.midtrans_status');
        $json = json_decode($res['body'], true);
        if (! is_array($json)) {
            throw new ApiException('Status Midtrans tidak dapat dibaca.', 502);
        }

        return $json;
    }

    /** Petakan status Midtrans → status invoice internal. */
    public static function invoiceStatus(array $s): string
    {
        $ts = $s['transaction_status'] ?? '';
        $fraud = $s['fraud_status'] ?? 'accept';

        return match (true) {
            $ts === 'settlement', $ts === 'capture' && $fraud === 'accept' => 'paid',
            in_array($ts, ['deny', 'cancel', 'expire', 'failure'], true) => 'void',
            in_array($ts, ['refund', 'partial_refund'], true) => 'refunded',
            default => 'open',
        };
    }
}
