<?php

namespace App\Libraries;

/**
 * Alerting: evaluasi kondisi (health + metrik), kirim ke webhook & email bila berubah.
 * Dedupe: kumpulan alert yang sama tidak dikirim ulang dalam 6 jam. Pemulihan juga dikirim.
 */
final class Alerts
{
    public static function current(): array
    {
        $health = Ops::health();
        $alerts = $health['alerts'];
        $m = Metrics::summary(15);
        if ($m['requests'] >= 20 && $m['error_rate'] >= 5) {
            $alerts[] = 'Error rate API ' . $m['error_rate'] . '% dalam 15 menit terakhir (' . $m['errors_5xx'] . ' dari ' . $m['requests'] . ').';
        }
        if ($m['provider']['calls'] >= 5 && $m['provider']['errors'] / max(1, $m['provider']['calls']) >= 0.3) {
            $alerts[] = 'Provider AI gagal ' . $m['provider']['errors'] . ' dari ' . $m['provider']['calls'] . ' panggilan (15 menit).';
        }
        $last = db_connect()->table('ops_events')->where(['operation' => 'restore_test'])->orderBy('id', 'DESC')->get()->getRowArray();
        if (! $last || strtotime($last['created_at'] . ' UTC') < time() - 35 * 86400 || $last['status'] === 'failed') {
            $alerts[] = 'Uji restore backup belum berhasil dalam 35 hari terakhir.';
        }

        return array_values(array_unique($alerts));
    }

    /** Pemberitahuan satu kali ke kanal alert (mis. bukti bayar baru). Gagal kirim tidak menggagalkan permintaan. */
    public static function info(string $message): void
    {
        $app = \App\Libraries\Util::appName();
        $text = "[{$app}] " . $message;
        $hook = (string) Settings::get('alerts.webhook_url');
        if ($hook !== '') {
            try {
                SafeHttp::send('POST', $hook, ['Content-Type: application/json'], json_encode(['text' => $text, 'content' => $text], JSON_UNESCAPED_UNICODE), 5, false, null, 'http.alert_webhook');
            } catch (\Throwable $e) {
                log_message('warning', '[alert] info gagal: {e}', ['e' => $e->getMessage()]);
            }
        }
        $to = (string) Settings::get('alerts.email');
        if ($to !== '' && Mailer::configured()) {
            Mailer::send($to, '[INFO] ' . $app, $text);
        }
        if (in_array((string) Settings::get('alerts.events'), ['all', 'business'], true)) {
            self::chat($text);
        }
    }

    /**
     * Kirim teks ke Telegram dan/atau WhatsApp (Fonnte) bila diatur.
     * @return array{channels:list<string>, errors:list<string>}
     */
    public static function chat(string $text): array
    {
        $channels = [];
        $errors = [];
        $text = mb_substr($text, 0, 3500);
        $bot = (string) Settings::get('alerts.telegram_bot_token');
        $chat = trim((string) Settings::get('alerts.telegram_chat_id'));
        if ($bot !== '' && $chat !== '') {
            try {
                $res = SafeHttp::send('POST', 'https://api.telegram.org/bot' . $bot . '/sendMessage', ['Content-Type: application/json'],
                    json_encode(['chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => true], JSON_UNESCAPED_UNICODE), 10, false, null, 'http.alert_telegram');
                $res['status'] < 400 ? $channels[] = 'telegram' : $errors[] = 'telegram HTTP ' . $res['status'] . ': ' . self::apiError($res['body'] ?? '');
            } catch (\Throwable $e) {
                $errors[] = 'telegram: ' . str_replace($bot, '***', $e->getMessage());
            }
        }
        $wa = (string) Settings::get('alerts.whatsapp_token');
        $target = preg_replace('/[^0-9,+]/', '', (string) Settings::get('alerts.whatsapp_target'));
        if ($wa !== '' && $target !== '') {
            try {
                $res = SafeHttp::send('POST', 'https://api.fonnte.com/send', ['Authorization: ' . $wa, 'Content-Type: application/x-www-form-urlencoded'],
                    http_build_query(['target' => $target, 'message' => $text, 'countryCode' => '62']), 15, false, null, 'http.alert_whatsapp');
                $body = json_decode((string) ($res['body'] ?? ''), true);
                $ok = $res['status'] < 400 && (! is_array($body) || ($body['status'] ?? true) !== false);
                $ok ? $channels[] = 'whatsapp' : $errors[] = 'whatsapp: ' . (is_array($body) ? (string) ($body['reason'] ?? $body['detail'] ?? 'gagal') : 'HTTP ' . $res['status']);
            } catch (\Throwable $e) {
                $errors[] = 'whatsapp: ' . $e->getMessage();
            }
        }

        return ['channels' => $channels, 'errors' => $errors];
    }

    private static function apiError(string $body): string
    {
        $j = json_decode($body, true);

        return is_array($j) ? (string) ($j['description'] ?? $j['message'] ?? '') : mb_substr($body, 0, 120);
    }

    /** @return array{sent:bool, alerts:list<string>, channels:list<string>, reason:string} */
    public static function notify(bool $force = false): array
    {
        $alerts = self::current();
        sort($alerts);
        $sig = hash('sha256', implode("\n", $alerts));
        $db = db_connect();
        $prev = $db->table('ops_events')->where('operation', 'alert')->orderBy('id', 'DESC')->get()->getRowArray();
        $prevSig = $prev ? (json_decode($prev['details_json'], true)['sig'] ?? '') : hash('sha256', '');
        $fresh = $prev && strtotime($prev['created_at'] . ' UTC') > time() - 6 * 3600;
        if (! $force && $sig === $prevSig && ($fresh || ! $alerts)) {
            return ['sent' => false, 'alerts' => $alerts, 'channels' => [], 'reason' => 'tidak ada perubahan'];
        }
        $app = \App\Libraries\Util::appName();
        $host = parse_url(base_url(), PHP_URL_HOST);
        $text = $alerts
            ? "[{$app} · {$host}] " . count($alerts) . " alert:\n- " . implode("\n- ", $alerts)
            : "[{$app} · {$host}] Semua kondisi normal kembali.";
        $channels = [];
        $errors = [];
        $hook = (string) Settings::get('alerts.webhook_url');
        if ($hook !== '') {
            try {
                $res = SafeHttp::send('POST', $hook, ['Content-Type: application/json'], json_encode(['text' => $text, 'content' => $text, 'alerts' => $alerts], JSON_UNESCAPED_UNICODE), 15, false, null, 'http.alert_webhook');
                $res['status'] < 400 ? $channels[] = 'webhook' : $errors[] = 'webhook HTTP ' . $res['status'];
            } catch (\Throwable $e) {
                $errors[] = 'webhook: ' . $e->getMessage();
            }
        }
        $to = (string) Settings::get('alerts.email');
        if ($to !== '' && Mailer::configured()) {
            $r = Mailer::send($to, ($alerts ? '[ALERT] ' : '[PULIH] ') . $app, $text, true);
            $r === true ? $channels[] = 'email' : $errors[] = (string) $r;
        }
        if (in_array((string) Settings::get('alerts.events'), ['all', 'ops'], true)) {
            $c = self::chat($text);
            $channels = array_merge($channels, $c['channels']);
            $errors = array_merge($errors, $c['errors']);
        }
        Ops::event('alert', $errors && ! $channels ? 'failed' : 'succeeded', null, ['sig' => $sig, 'alerts' => $alerts, 'channels' => $channels, 'errors' => $errors]);

        return ['sent' => (bool) $channels, 'alerts' => $alerts, 'channels' => $channels, 'reason' => $channels ? 'terkirim' : ($errors ? implode('; ', $errors) : 'belum ada kanal alert (atur webhook, email, Telegram, atau WhatsApp di Pengaturan sistem)')];
    }
}
