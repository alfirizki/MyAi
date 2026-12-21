<?php

namespace App\Controllers;

use App\Libraries\Audit;
use App\Libraries\Billing;
use App\Libraries\Midtrans;
use App\Libraries\Util;
use CodeIgniter\HTTP\ResponseInterface;
use Config\ChatAI;

/**
 * Webhook pembayaran (gateway-agnostic).
 * Header wajib: X-Signature: sha256=<hex HMAC-SHA256(body, chatai.paymentWebhookSecret)>.
 * Payload: {"id":"evt_..","type":"invoice.paid|invoice.refunded|subscription.canceled|subscription.renewed",
 *           "data":{"workspace_uuid":"..","plan_code":"pro","invoice_number":"..","amount_minor":0,"currency":"IDR","period_end":"YYYY-MM-DD"}}
 * Idempoten: event_id unik per provider.
 */
class Webhook extends BaseController
{
    public function payment(string $provider = ''): ResponseInterface
    {
        $cfg = config(ChatAI::class);
        $json = fn (int $status, array $body) => $this->response->setStatusCode($status)->setJSON($body);
        if ($cfg->paymentWebhookSecret === '') {
            return $json(503, ['error' => 'Webhook pembayaran belum dikonfigurasi.']);
        }
        if (! preg_match('/^[a-z0-9_-]{2,40}$/', $provider)) {
            return $json(404, ['error' => 'Tidak ditemukan.']);
        }
        $raw = (string) $this->request->getBody();
        if (strlen($raw) > 256 * 1024) {
            return $json(413, ['error' => 'Payload terlalu besar.']);
        }
        $sig = preg_replace('/^sha256=/', '', $this->request->getHeaderLine('X-Signature'));
        if (! hash_equals(hash_hmac('sha256', $raw, $cfg->paymentWebhookSecret), (string) $sig)) {
            return $json(401, ['error' => 'Tanda tangan tidak valid.']);
        }
        $event = json_decode($raw, true);
        if (! is_array($event) || empty($event['id']) || empty($event['type']) || ! is_string($event['id'])) {
            return $json(400, ['error' => 'Payload tidak valid.']);
        }
        $db = db_connect();
        $exists = $db->table('payment_events')->where(['provider' => $provider, 'event_id' => mb_substr($event['id'], 0, 120)])->get()->getRowArray();
        if ($exists) {
            return $json(200, ['ok' => true, 'duplicate' => true, 'status' => $exists['status']]);
        }
        $db->table('payment_events')->insert([
            'provider' => $provider, 'event_id' => mb_substr($event['id'], 0, 120), 'event_type' => mb_substr((string) $event['type'], 0, 80),
            'status' => 'received', 'payload' => $raw, 'received_at' => Util::now(),
        ]);
        $eventRow = (int) $db->insertID();
        try {
            $status = $this->apply($event);
            $db->table('payment_events')->where('id', $eventRow)->update(['status' => $status]);

            return $json(200, ['ok' => true, 'status' => $status]);
        } catch (\Throwable $e) {
            $db->table('payment_events')->where('id', $eventRow)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 255)]);

            return $json(422, ['error' => $e->getMessage()]);
        }
    }

    /** HTTP notification Midtrans: POST /webhooks/midtrans (URL ini diisi di dashboard Midtrans). */
    public function midtrans(): ResponseInterface
    {
        $json = fn (int $status, array $body) => $this->response->setStatusCode($status)->setJSON($body);
        if (! Midtrans::configured()) {
            return $json(503, ['error' => 'Midtrans belum dikonfigurasi.']);
        }
        $raw = (string) $this->request->getBody();
        $n = json_decode($raw, true);
        if (! is_array($n) || empty($n['order_id'])) {
            return $json(400, ['error' => 'Payload tidak valid.']);
        }
        if (! Midtrans::validSignature($n)) {
            return $json(401, ['error' => 'Signature tidak valid.']);
        }
        $db = db_connect();
        $eventId = mb_substr($n['order_id'] . ':' . ($n['transaction_status'] ?? '') . ':' . ($n['transaction_id'] ?? ''), 0, 120);
        if ($db->table('payment_events')->where(['provider' => 'midtrans', 'event_id' => $eventId])->countAllResults()) {
            return $json(200, ['ok' => true, 'duplicate' => true]);
        }
        $db->table('payment_events')->insert(['provider' => 'midtrans', 'event_id' => $eventId, 'event_type' => 'notification.' . ($n['transaction_status'] ?? '?'),
            'status' => 'received', 'payload' => $raw, 'received_at' => Util::now()]);
        $rowId = (int) $db->insertID();
        try {
            // Konfirmasi ulang ke API Midtrans (jangan percaya payload saja).
            $status = Midtrans::status((string) $n['order_id']);
            $result = self::applyMidtrans($status, 'webhook');
            $db->table('payment_events')->where('id', $rowId)->update(['status' => $result]);

            return $json(200, ['ok' => true, 'status' => $result]);
        } catch (\Throwable $e) {
            $db->table('payment_events')->where('id', $rowId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 255)]);

            return $json(500, ['error' => 'Gagal memproses notifikasi.']);
        }
    }

    /** Terapkan status transaksi Midtrans ke invoice & langganan (idempoten). */
    public static function applyMidtrans(array $s, string $source): string
    {
        $db = db_connect();
        $inv = $db->table('invoices')->where(['invoice_number' => (string) ($s['order_id'] ?? ''), 'gateway' => 'midtrans'])->get()->getRowArray();
        if (! $inv) {
            return 'ignored';
        }
        if ((int) round((float) ($s['gross_amount'] ?? 0)) !== (int) $inv['amount_minor']) {
            throw new \RuntimeException('Jumlah pembayaran tidak cocok dengan invoice.');
        }
        $new = Midtrans::invoiceStatus($s);
        if ($new === $inv['status'] || $new === 'open') {
            return 'processed';
        }
        $db->transStart();
        if ($new === 'paid' && $inv['status'] !== 'paid') {
            $db->table('invoices')->where('id', $inv['id'])->update(['status' => 'paid', 'paid_at' => Util::now(), 'external_id' => (string) ($s['transaction_id'] ?? $inv['external_id'])]);
            $period = match ($inv['kind'] ?? 'subscription') {
                'topup'  => ['balance_micros' => \App\Libraries\Credit::applyTopup($inv, null)],
                'tokens' => ['tokens_balance' => \App\Libraries\TokenWallet::applyPurchase($inv, null)],
                default  => Billing::activate((int) $inv['workspace_id'], (int) $inv['plan_id'], (int) $inv['months']),
            };
            Audit::log(null, 'billing.paid', 'workspace', (int) $inv['workspace_id'], ['order_id' => $inv['invoice_number'], 'source' => $source] + $period);
            $paidNow = true;
        } elseif ($new === 'void' && $inv['status'] === 'open') {
            $db->table('invoices')->where('id', $inv['id'])->update(['status' => 'void']);
        } elseif ($new === 'refunded') {
            $db->table('invoices')->where('id', $inv['id'])->update(['status' => 'refunded']);
            Audit::log(null, 'billing.refunded', 'workspace', (int) $inv['workspace_id'], ['order_id' => $inv['invoice_number'], 'source' => $source]);
        }
        $db->transComplete();
        if (! empty($paidNow) && $db->transStatus()) {
            \App\Libraries\Tax::afterPaid($inv);
        }

        return 'processed';
    }

    private function apply(array $event): string
    {
        $db = db_connect();
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $ws = $db->table('workspaces')->where('uuid', strtolower((string) ($data['workspace_uuid'] ?? '')))->get()->getRowArray();
        if (! $ws) {
            throw new \RuntimeException('Workspace tidak ditemukan.');
        }
        $periodEnd = isset($data['period_end']) && preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $data['period_end'])
            ? substr((string) $data['period_end'], 0, 10) . ' 23:59:59' : Util::now(31 * 86400);
        $db->transStart();
        switch ($event['type']) {
            case 'invoice.paid':
            case 'subscription.renewed':
                $plan = $db->table('plans')->where('code', (string) ($data['plan_code'] ?? ''))->get()->getRowArray();
                if (! $plan) {
                    throw new \RuntimeException('Paket tidak dikenal.');
                }
                Billing::activate((int) $ws['id'], (int) $plan['id'], 1, $periodEnd);
                if (! empty($data['invoice_number'])) {
                    $this->upsertInvoice((int) $ws['id'], $data, 'paid');
                }
                break;
            case 'invoice.refunded':
                $this->upsertInvoice((int) $ws['id'], $data, 'refunded');
                break;
            case 'invoice.payment_failed':
                $db->table('subscriptions')->where('workspace_id', $ws['id'])->update(['status' => 'grace', 'grace_ends_at' => Util::now(7 * 86400), 'updated_at' => Util::now()]);
                break;
            case 'subscription.canceled':
                $db->table('subscriptions')->where('workspace_id', $ws['id'])->update(['status' => 'canceled', 'canceled_at' => Util::now(), 'updated_at' => Util::now()]);
                break;
            default:
                $db->transComplete();

                return 'ignored';
        }
        $db->transComplete();
        Audit::log(null, 'billing.' . $event['type'], 'workspace', (int) $ws['id'], ['event_id' => $event['id'], 'plan_code' => $data['plan_code'] ?? null]);

        return 'processed';
    }

    private function upsertInvoice(int $workspaceId, array $data, string $status): void
    {
        $db = db_connect();
        $number = mb_substr((string) $data['invoice_number'], 0, 40);
        $row = ['workspace_id' => $workspaceId, 'invoice_number' => $number, 'amount_minor' => max(0, (int) ($data['amount_minor'] ?? 0)),
            'currency' => strtoupper(substr((string) ($data['currency'] ?? 'IDR'), 0, 3)), 'status' => $status,
            'paid_at' => $status === 'paid' ? Util::now() : null];
        if ($db->table('invoices')->where('invoice_number', $number)->countAllResults()) {
            unset($row['paid_at']);
            $db->table('invoices')->where('invoice_number', $number)->update($row);
        } else {
            $db->table('invoices')->insert($row + ['created_at' => Util::now()]);
        }
    }
}
