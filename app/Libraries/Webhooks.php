<?php

namespace App\Libraries;

/**
 * Webhook keluar untuk pengguna API.
 * - Setiap peristiwa dicatat di webhook_deliveries lalu dikirim oleh cron (chatai:reconcile, tiap menit)
 *   dengan percobaan ulang bertahap (1, 5, 30 menit, 2, 6 jam; maks. 6 kali).
 * - Permintaan: POST JSON {id, type, created, data} dengan header
 *     X-Webhook-Id, X-Webhook-Event, X-Webhook-Timestamp, X-Webhook-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<body>")>
 * - URL wajib HTTPS publik (SafeHttp memblokir IP privat/loopback, tanpa redirect).
 * - 20 kegagalan beruntun → webhook dinonaktifkan otomatis dan pemilik diberi notifikasi.
 */
final class Webhooks
{
    public const EVENTS = [
        'invoice.paid'         => 'Pembayaran invoice lunas',
        'subscription.updated' => 'Paket langganan aktif/diperpanjang',
        'credit.low'           => 'Saldo API hampir habis',
        'api_key.created'      => 'Kunci API dibuat',
        'api_key.revoked'      => 'Kunci API dicabut',
        'ping'                 => 'Uji koneksi',
    ];
    private const BACKOFF = [60, 300, 1800, 7200, 21600];
    private const MAX_ATTEMPTS = 6;
    private const DISABLE_AFTER = 20;
    private const KEEP_DAYS = 30;

    public static function newSecret(): string
    {
        return 'whsec_' . Util::token(24);
    }

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** Validasi URL tujuan. */
    public static function assertUrl(string $url): string
    {
        $url = trim($url);
        if (mb_strlen($url) > 500 || ! preg_match('#^https://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ApiException('URL webhook wajib HTTPS yang valid (maks. 500 karakter).', 422, ['field' => 'url']);
        }
        if (parse_url($url, PHP_URL_USER) !== null) {
            throw new ApiException('URL webhook tidak boleh memuat kredensial.', 422, ['field' => 'url']);
        }
        try {
            SafeHttp::assertUrl($url);
        } catch (ApiException $e) {
            throw new ApiException('URL webhook ditolak: ' . $e->getMessage(), 422, ['field' => 'url']);
        }

        return $url;
    }

    /**
     * Antrekan peristiwa untuk semua webhook aktif workspace yang berlangganan event tersebut.
     * @return int jumlah antrean dibuat
     */
    public static function dispatch(int $workspaceId, string $event, array $data): int
    {
        if (! isset(self::EVENTS[$event]) || $workspaceId <= 0) {
            return 0;
        }
        try {
            $db = db_connect();
            $hooks = $db->table('webhooks')->where(['workspace_id' => $workspaceId, 'active' => 1])->get()->getResultArray();
            $n = 0;
            foreach ($hooks as $h) {
                if (! in_array($event, explode(',', $h['events']), true)) {
                    continue;
                }
                self::enqueue($h, $event, $data);
                $n++;
            }

            return $n;
        } catch (\Throwable $e) {
            log_message('warning', '[webhook] antre gagal {e}', ['e' => $e->getMessage()]);

            return 0;
        }
    }

    public static function enqueue(array $hook, string $event, array $data): int
    {
        $id = Util::uuid4();
        $payload = json_encode(['id' => $id, 'type' => $event, 'created' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db = db_connect();
        $db->table('webhook_deliveries')->insert(['webhook_id' => $hook['id'], 'event_id' => $id, 'event' => $event, 'payload' => $payload,
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => 0, 'created_at' => Util::now()]);

        return (int) $db->insertID();
    }

    /** Kirim satu antrean sekarang. @return array{ok:bool, status:?int, error:?string, ms:int} */
    public static function deliver(int $deliveryId): array
    {
        $db = db_connect();
        $d = $db->table('webhook_deliveries')->where('id', $deliveryId)->get()->getRowArray();
        $h = $d ? $db->table('webhooks')->where('id', $d['webhook_id'])->get()->getRowArray() : null;
        if (! $d || ! $h) {
            return ['ok' => false, 'status' => null, 'error' => 'Tidak ditemukan.', 'ms' => 0];
        }
        $secret = (string) Secrets::decrypt($h['secret_enc']);
        $ts = time();
        $start = microtime(true);
        $code = null;
        $body = '';
        $error = null;
        try {
            $res = SafeHttp::send('POST', $h['url'], [
                'Content-Type: application/json', 'User-Agent: ' . Util::appName() . '-Webhook/1.0',
                'X-Webhook-Id: ' . $d['event_id'], 'X-Webhook-Event: ' . $d['event'], 'X-Webhook-Timestamp: ' . $ts,
                'X-Webhook-Signature: ' . self::sign($secret, $ts, $d['payload']),
            ], $d['payload'], 15, false, null, 'webhook');
            $code = (int) $res['status'];
            $body = (string) $res['body'];
            if ($code < 200 || $code >= 300) {
                $error = 'HTTP ' . $code;
            }
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 250);
        }
        $ms = (int) round((microtime(true) - $start) * 1000);
        $ok = $error === null;
        $attempts = (int) $d['attempts'] + 1;
        $status = $ok ? 'success' : ($attempts >= self::MAX_ATTEMPTS ? 'failed' : 'retry');
        $db->table('webhook_deliveries')->where('id', $d['id'])->update([
            'status' => $status, 'attempts' => $attempts, 'response_code' => $code, 'response_body' => mb_substr(self::clean($body ?: (string) $error), 0, 500),
            'duration_ms' => $ms, 'next_attempt_at' => $ok ? 0 : time() + (self::BACKOFF[$attempts - 1] ?? 21600), 'delivered_at' => $ok ? Util::now() : null,
        ]);
        $failures = $ok ? 0 : (int) $h['failures'] + 1;
        $upd = ['failures' => $failures, 'last_status' => $code, 'last_error' => $ok ? null : $error, 'last_delivery_at' => Util::now()];
        if ($failures >= self::DISABLE_AFTER && (int) $h['active'] === 1) {
            $upd += ['active' => 0, 'disabled_reason' => 'Dinonaktifkan otomatis setelah ' . $failures . ' kegagalan beruntun (' . $error . ').'];
            Notify::user((int) $h['user_id'], 'webhook_disabled', 'Webhook dinonaktifkan', 'Webhook ke ' . parse_url($h['url'], PHP_URL_HOST)
                . ' gagal ' . $failures . ' kali berturut-turut sehingga dinonaktifkan. Perbaiki endpoint lalu aktifkan lagi di menu API.', '/?view=api');
        }
        $db->table('webhooks')->where('id', $h['id'])->update($upd);

        return ['ok' => $ok, 'status' => $code, 'error' => $error, 'ms' => $ms];
    }

    /** Proses antrean yang jatuh tempo (cron). @return array{sent:int, failed:int} */
    public static function processQueue(int $max = 50, int $budgetSeconds = 40): array
    {
        $db = db_connect();
        $out = ['sent' => 0, 'failed' => 0];
        $start = time();
        $rows = $db->table('webhook_deliveries d')->select('d.id')->join('webhooks w', 'w.id = d.webhook_id')
            ->whereIn('d.status', ['pending', 'retry'])->where('d.next_attempt_at <=', time())->where('w.active', 1)
            ->orderBy('d.id')->limit($max)->get()->getResultArray();
        foreach ($rows as $r) {
            if (time() - $start > $budgetSeconds) {
                break;
            }
            // Klaim atomik agar dua proses cron tidak mengirim ganda.
            $db->table('webhook_deliveries')->where('id', $r['id'])->whereIn('status', ['pending', 'retry'])->update(['status' => 'sending']);
            if ($db->affectedRows() !== 1) {
                continue;
            }
            self::deliver((int) $r['id'])['ok'] ? $out['sent']++ : $out['failed']++;
        }
        // Pengiriman yang macet (proses mati di tengah jalan) dikembalikan ke antrean.
        $db->table('webhook_deliveries')->where('status', 'sending')->where('next_attempt_at <', time() - 600)->update(['status' => 'retry']);
        $db->table('webhook_deliveries')->where('created_at <', Util::now(-self::KEEP_DAYS * 86400))->delete();

        return $out;
    }

    /** Saldo API rendah: kirim credit.low paling banyak sekali per 24 jam per workspace. */
    public static function creditLow(int $workspaceId, int $balanceMicros): void
    {
        $threshold = (int) Settings::get('api.low_balance_rp') * Credit::MICRO;
        if ($balanceMicros > $threshold) {
            return;
        }
        $cache = cache();
        $key = 'whk_low_' . $workspaceId;
        if ($cache->get($key)) {
            return;
        }
        $cache->save($key, 1, 86400);
        self::dispatch($workspaceId, 'credit.low', ['workspace_id' => $workspaceId, 'balance' => Credit::format($balanceMicros), 'balance_micros' => $balanceMicros]);
    }

    public static function view(array $h): array
    {
        return ['id' => (int) $h['id'], 'url' => $h['url'], 'events' => array_values(array_filter(explode(',', $h['events']))), 'description' => $h['description'],
            'active' => (int) $h['active'] === 1, 'failures' => (int) $h['failures'], 'last_status' => $h['last_status'] === null ? null : (int) $h['last_status'],
            'last_error' => $h['last_error'], 'last_delivery_at' => $h['last_delivery_at'], 'disabled_reason' => $h['disabled_reason'], 'created_at' => $h['created_at']];
    }

    private static function clean(string $s): string
    {
        return (string) preg_replace('/[^\P{C}\n\t]/u', '', mb_convert_encoding($s, 'UTF-8', 'UTF-8'));
    }
}
