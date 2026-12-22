<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Billing;
use App\Libraries\ManualPayment;
use App\Libraries\Qris;
use App\Libraries\Midtrans;
use App\Libraries\RateLimiter;
use App\Libraries\Settings;
use App\Libraries\Util;
use App\Libraries\Vouchers;
use CodeIgniter\HTTP\ResponseInterface;

/** Checkout paket (Midtrans Snap) dan pengelolaan paket/langganan oleh admin. */
class BillingApi extends BaseApi
{
    public static function price(array $plan, int $months): int
    {
        $price = (int) $plan['price_minor'] * $months;
        if ($months === 12) {
            $price = (int) round($price * (100 - min(50, (int) Settings::get('billing.yearly_discount_pct'))) / 100);
        }

        return $price;
    }

    public function checkout(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        if (! in_array($ws['role'], ['owner', 'admin'], true)) {
            throw new ApiException('Hanya owner/admin workspace yang dapat mengubah paket.', 403);
        }
        $manual = ManualPayment::configured();
        if (! $manual && ! Midtrans::configured()) {
            throw new ApiException('Pembayaran belum aktif. Admin perlu mengisi QRIS / rekening bank di Pengaturan sistem.', 503);
        }
        RateLimiter::hit('checkout', (string) $user['id']);
        $months = (int) $this->int('months', 1);
        if (! in_array($months, [1, 12], true)) {
            throw new ApiException('Periode harus 1 atau 12 bulan.', 422);
        }
        $plan = $this->db->table('plans')->where(['code' => $this->str('plan_code', 40), 'active' => 1])->get()->getRowArray();
        if (! $plan || (int) $plan['price_minor'] <= 0) {
            throw new ApiException('Paket tidak dapat dibeli.', 422);
        }
        if ($plan['currency'] !== 'IDR') {
            throw new ApiException('Pembayaran hanya mendukung IDR.', 422);
        }
        $amount = self::price($plan, $months);
        $voucher = $this->str('voucher', 40);
        if ($manual) {
            $inv = ManualPayment::createInvoice($ws, $plan, $months, $amount, $user, 'subscription', null, $voucher);
            Audit::log((int) $user['id'], 'billing.checkout_manual', 'workspace', (int) $ws['id'], ['invoice' => $inv['invoice_number'], 'plan' => $plan['code'], 'months' => $months, 'amount' => (int) $inv['amount_minor'], 'voucher' => $voucher ?: null]);

            return ['ok' => true, 'mode' => 'manual', 'order_id' => $inv['invoice_number'], 'amount' => (int) $inv['amount_minor'], 'invoice' => ManualPayment::view($inv)];
        }
        $orderId = 'CAI-' . gmdate('ymdHis') . '-' . strtoupper(Util::token(3));
        $finish = rtrim(base_url(), '/') . '/?view=workspace&checkout=' . rawurlencode($orderId);
        [$total, $snap] = Vouchers::withQuote($voucher, $ws, 'subscription', $amount, function (int $total, ?array $q) use ($orderId, $finish, $plan, $months, $ws, $user) {
            $snap = Midtrans::createTransaction($orderId, $total, $plan['name'] . ' ' . $months . ' bulan · ' . $ws['name'], $user['email'], $finish);
            $this->db->table('invoices')->insert([
                'workspace_id' => $ws['id'], 'plan_id' => $plan['id'], 'invoice_number' => $orderId, 'amount_minor' => $total, 'currency' => 'IDR',
                'voucher_id' => $q['voucher']['id'] ?? null, 'discount_minor' => $q['discount'] ?? null,
                'status' => 'open', 'gateway' => 'midtrans', 'months' => $months, 'external_id' => $snap['token'], 'checkout_url' => $snap['redirect_url'],
                'due_at' => Util::now(86400), 'created_at' => Util::now(), 'created_by' => $user['id'],
            ]);

            return [$total, $snap];
        });
        Audit::log((int) $user['id'], 'billing.checkout', 'workspace', (int) $ws['id'], ['order_id' => $orderId, 'plan' => $plan['code'], 'months' => $months, 'amount' => $total, 'voucher' => $voucher ?: null]);

        return ['ok' => true, 'order_id' => $orderId, 'amount' => $total, 'redirect_url' => $snap['redirect_url']];
    }

    /** Top up saldo API (mode bayar per token). Pembayaran manual QRIS/transfer atau Midtrans. */
    public function topup(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        if (! in_array($ws['role'], ['owner', 'admin'], true)) {
            throw new ApiException('Hanya owner/admin workspace yang dapat mengisi saldo.', 403);
        }
        if (\App\Libraries\Credit::mode() !== 'credit') {
            throw new ApiException('Penagihan API memakai kuota paket; top up saldo tidak diperlukan.', 409);
        }
        $manual = ManualPayment::configured();
        if (! $manual && ! Midtrans::configured()) {
            throw new ApiException('Pembayaran belum aktif. Admin perlu mengisi QRIS / rekening bank di Pengaturan sistem.', 503);
        }
        RateLimiter::hit('checkout', (string) $user['id']);
        $amount = (int) $this->int('amount', 0);
        $min = max(1000, (int) Settings::get('api.topup_min'));
        $max = max($min, (int) Settings::get('api.topup_max'));
        if ($amount < $min || $amount > $max) {
            throw new ApiException('Nominal top up harus Rp ' . number_format($min, 0, ',', '.') . ' – Rp ' . number_format($max, 0, ',', '.') . '.', 422);
        }
        if ($manual) {
            $inv = ManualPayment::createTopup($ws, $amount, $user);
            Audit::log((int) $user['id'], 'billing.topup_manual', 'workspace', (int) $ws['id'], ['invoice' => $inv['invoice_number'], 'amount' => (int) $inv['amount_minor']]);

            return ['ok' => true, 'mode' => 'manual', 'order_id' => $inv['invoice_number'], 'amount' => (int) $inv['amount_minor'], 'invoice' => ManualPayment::view($inv)];
        }
        $orderId = 'TOP-' . gmdate('ymdHis') . '-' . strtoupper(Util::token(3));
        $finish = rtrim(base_url(), '/') . '/?view=api&checkout=' . rawurlencode($orderId);
        $snap = Midtrans::createTransaction($orderId, $amount, 'Top up saldo API · ' . $ws['name'], $user['email'], $finish);
        $this->db->table('invoices')->insert([
            'workspace_id' => $ws['id'], 'plan_id' => null, 'kind' => 'topup', 'credit_micros' => $amount * \App\Libraries\Credit::MICRO, 'invoice_number' => $orderId,
            'amount_minor' => $amount, 'currency' => 'IDR', 'status' => 'open', 'gateway' => 'midtrans', 'months' => 0, 'external_id' => $snap['token'],
            'checkout_url' => $snap['redirect_url'], 'due_at' => Util::now(86400), 'created_at' => Util::now(), 'created_by' => $user['id'],
        ]);
        Audit::log((int) $user['id'], 'billing.topup', 'workspace', (int) $ws['id'], ['order_id' => $orderId, 'amount' => $amount]);

        return ['ok' => true, 'order_id' => $orderId, 'amount' => $amount, 'redirect_url' => $snap['redirect_url']];
    }

    /** Status invoice untuk halaman kembali dari checkout (dicek ulang ke Midtrans bila masih open). */
    public function invoiceStatus(): array
    {
        $user = $this->user();
        $inv = $this->db->table('invoices i')->select('i.*')->join('workspace_members m', 'm.workspace_id = i.workspace_id')
            ->where(['i.invoice_number' => $this->str('order_id', 60), 'm.user_id' => $user['id']])->get()->getRowArray();
        if (! $inv) {
            throw new ApiException('Invoice tidak ditemukan.', 404);
        }
        if ($inv['status'] === 'open' && $inv['gateway'] === 'midtrans' && Midtrans::configured()) {
            try {
                $s = Midtrans::status($inv['invoice_number']);
                \App\Controllers\Webhook::applyMidtrans($s, 'poll');
                $inv = $this->db->table('invoices')->where('id', $inv['id'])->get()->getRowArray();
            } catch (\Throwable $e) {
                log_message('warning', '[midtrans] cek status gagal: {e}', ['e' => $e->getMessage()]);
            }
        }
        $inv = \App\Libraries\DanaPayment::sync($inv);

        return ['invoice' => ['invoice_number' => $inv['invoice_number'], 'status' => $inv['status'], 'amount_minor' => (int) $inv['amount_minor'], 'currency' => $inv['currency'], 'paid_at' => $inv['paid_at']]];
    }

    /** Invoice milik workspace yang dapat diakses pengguna (owner/admin). */
    private function ownInvoice(string $number): array
    {
        $user = $this->user();
        $inv = $this->db->table('invoices i')->select('i.*')->join('workspace_members m', 'm.workspace_id = i.workspace_id')
            ->where(['i.invoice_number' => $number, 'm.user_id' => $user['id']])->whereIn('m.role', ['owner', 'admin'])->get()->getRowArray();
        if (! $inv) {
            throw new ApiException('Invoice tidak ditemukan.', 404);
        }

        return $inv;
    }

    public function invoiceDetail(): array
    {
        return ['invoice' => ManualPayment::view(\App\Libraries\DanaPayment::sync($this->ownInvoice($this->str('invoice_number', 60))))];
    }

    /**
     * Gambar QRIS untuk invoice manual yang belum dibayar: QRIS DANA otomatis (order API) bila aktif,
     * selain itu QRIS statis dengan nominal terisi (verifikasi lewat bukti bayar).
     */
    public function invoiceQris(): ResponseInterface
    {
        $inv = $this->ownInvoice($this->str('invoice_number', 60));
        if ($inv['gateway'] !== 'manual' || $inv['status'] !== 'open') {
            throw new ApiException('QRIS tidak tersedia untuk invoice ini.', 404);
        }
        if (\App\Libraries\DanaPayment::eligible($inv)) {
            RateLimiter::limit('dana_qr', (string) $inv['id'], 30, 600);
            $qr = \App\Libraries\DanaPayment::qr($inv);
            if ($qr === null) {
                throw new ApiException('Invoice ini sudah lunas.', 409);
            }
            $png = Qris::png($qr);
        } else {
            $static = ManualPayment::qrisPayload();
            if (! $static) {
                throw new ApiException('QRIS tidak tersedia untuk invoice ini.', 404);
            }
            $png = Qris::png(Qris::withAmount($static, (int) $inv['amount_minor']));
        }

        return service('response')->setHeader('Content-Type', 'image/png')->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Content-Disposition', 'inline; filename="qris-' . $inv['invoice_number'] . '.png"')->setBody($png);
    }

    /** Kwitansi PDF untuk invoice lunas milik workspace (owner/admin). */
    public function receipt(): ResponseInterface
    {
        return self::pdfResponse($this->ownInvoice($this->str('invoice_number', 60)));
    }

    /** Kwitansi PDF untuk admin sistem (invoice mana pun). */
    public function adminReceipt(): ResponseInterface
    {
        $this->user();
        $inv = $this->db->table('invoices')->where('invoice_number', $this->str('invoice_number', 60))->get()->getRowArray();
        if (! $inv) {
            throw new ApiException('Invoice tidak ditemukan.', 404);
        }

        return self::pdfResponse($inv);
    }

    private static function pdfResponse(array $inv): ResponseInterface
    {
        $pdf = \App\Libraries\Receipts::pdf($inv);

        return service('response')->setHeader('Content-Type', 'application/pdf')->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Content-Disposition', 'attachment; filename="kwitansi-' . $inv['invoice_number'] . '.pdf"')->setBody($pdf);
    }

    /** Unggah bukti bayar (multipart: invoice_number, method, note, proof). */
    public function proofUpload(): array
    {
        $user = $this->user();
        RateLimiter::hit('upload', (string) $user['id']);
        $number = (string) $this->request->getPost('invoice_number');
        $inv = $this->ownInvoice(mb_substr($number, 0, 60));
        if ($inv['gateway'] !== 'manual' || $inv['status'] !== 'open') {
            throw new ApiException('Invoice ini tidak menerima bukti bayar.', 409);
        }
        $method = (string) $this->request->getPost('method');
        if (! in_array($method, ['qris', 'transfer'], true)) {
            throw new ApiException('Pilih metode pembayaran: QRIS atau transfer.', 422);
        }
        $note = mb_substr(trim((string) $this->request->getPost('note')), 0, 255);
        $file = $this->request->getFile('proof');
        if (! $file) {
            throw new ApiException('Lampirkan bukti bayar.', 422);
        }
        $proof = ManualPayment::storeProof($file);
        ManualPayment::deleteProof($inv['proof_stored']);
        $this->db->table('invoices')->where('id', $inv['id'])->update([
            'proof_stored' => $proof['stored'], 'proof_mime' => $proof['mime'], 'proof_uploaded_at' => Util::now(),
            'pay_method' => $method, 'payer_note' => $note ?: null, 'review_note' => null,
        ]);
        Audit::log((int) $user['id'], 'billing.proof_upload', 'workspace', (int) $inv['workspace_id'], ['invoice' => $inv['invoice_number'], 'method' => $method]);
        \App\Libraries\Alerts::info('Bukti bayar baru: ' . $inv['invoice_number'] . ' (Rp ' . number_format((int) $inv['amount_minor'], 0, ',', '.') . ', ' . $method . ') menunggu verifikasi.');

        return ['ok' => true, 'invoice' => ManualPayment::view($this->db->table('invoices')->where('id', $inv['id'])->get()->getRowArray())];
    }

    public function invoiceCancel(): array
    {
        $user = $this->user();
        $inv = $this->ownInvoice($this->str('invoice_number', 60));
        if ($inv['status'] !== 'open' || $inv['proof_uploaded_at'] !== null) {
            throw new ApiException('Invoice tidak dapat dibatalkan (sudah dibayar atau sedang diverifikasi).', 409);
        }
        $inv = \App\Libraries\DanaPayment::sync($inv, true);
        if ($inv['status'] !== 'open') {
            throw new ApiException('Invoice sudah dibayar dan tidak dapat dibatalkan.', 409);
        }
        $this->db->table('invoices')->where(['id' => $inv['id'], 'status' => 'open'])->update(['status' => 'void', 'dana_qr' => null]);
        \App\Libraries\DanaPayment::cancelFor($inv);
        Audit::log((int) $user['id'], 'billing.invoice_cancel', 'workspace', (int) $inv['workspace_id'], ['invoice' => $inv['invoice_number']]);

        return ['ok' => true];
    }

    /* ---------- admin: verifikasi pembayaran manual */

    private function adminInvoice(): array
    {
        $inv = $this->db->table('invoices')->where(['id' => (int) $this->int('id', 0), 'gateway' => 'manual'])->get()->getRowArray();
        if (! $inv) {
            throw new ApiException('Invoice tidak ditemukan.', 404);
        }

        return $inv;
    }

    public function paymentList(): array
    {
        $this->user();
        $filter = $this->str('filter', 20) ?: 'review';
        $b = $this->db->table('invoices i')->select('i.id, i.invoice_number, i.kind, i.credit_micros, i.tokens, tp.name AS pack, i.amount_minor, i.unique_code, i.currency, i.status, i.months, i.due_at, i.paid_at, i.created_at,
                i.proof_uploaded_at, i.proof_mime, i.pay_method, i.payer_note, i.review_note, i.reviewed_at, i.gateway, i.refunded_at, i.refund_minor, i.refund_note, i.tax_minor, w.name AS workspace, p.name AS plan, u.email AS customer, i.discount_minor, v.code AS voucher')
            ->join('vouchers v', 'v.id = i.voucher_id', 'left')
            ->join('workspaces w', 'w.id = i.workspace_id')->join('plans p', 'p.id = i.plan_id', 'left')->join('users u', 'u.id = i.created_by', 'left')
            ->join('token_packs tp', 'tp.id = i.token_pack_id', 'left');
        // Antrian review/terbuka hanya invoice manual; daftar lunas & refund mencakup semua gateway (untuk refund).
        match ($filter) {
            'review' => $b->where('i.gateway', 'manual')->where('i.status', 'open')->where('i.proof_uploaded_at IS NOT NULL'),
            'open' => $b->where('i.gateway', 'manual')->where('i.status', 'open')->where('i.proof_uploaded_at IS NULL'),
            'paid' => $b->where('i.status', 'paid'),
            'refunded' => $b->where('i.status', 'refunded'),
            default => $b->where('i.gateway', 'manual'),
        };
        $rows = $b->orderBy('i.proof_uploaded_at IS NULL', 'ASC', false)->orderBy('i.id', 'DESC')->limit(100)->get()->getResultArray();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['amount_minor'] = (int) $r['amount_minor'];
            $r['unique_code'] = (int) $r['unique_code'];
            $r['tokens'] = $r['tokens'] === null ? null : (int) $r['tokens'];
            $r['refund_minor'] = $r['refund_minor'] === null ? null : (int) $r['refund_minor'];
        }
        $count = $this->db->table('invoices')->where(['gateway' => 'manual', 'status' => 'open'])->where('proof_uploaded_at IS NOT NULL')->countAllResults();

        return ['invoices' => $rows, 'awaiting_review' => $count, 'configured' => ManualPayment::configured()];
    }

    public function paymentProof(): ResponseInterface
    {
        $this->user();
        $inv = $this->adminInvoice();
        $path = ManualPayment::proofDir() . '/' . basename((string) $inv['proof_stored']);
        if (! $inv['proof_stored'] || ! is_file($path)) {
            throw new ApiException('Bukti bayar tidak tersedia.', 404);
        }

        return service('response')->setHeader('Content-Type', $inv['proof_mime'] === 'application/pdf' ? 'application/pdf' : 'image/jpeg')
            ->setHeader('Cache-Control', 'private, no-store')->setHeader('Content-Disposition', 'inline')->setBody((string) file_get_contents($path));
    }

    public function paymentConfirm(): array
    {
        $admin = $this->user();
        $inv = $this->adminInvoice();
        if ($inv['status'] !== 'open') {
            throw new ApiException('Invoice sudah diproses.', 409);
        }
        $period = ManualPayment::confirm($inv, $admin, mb_substr(trim($this->str('note', 255)), 0, 255));

        return ['ok' => true, 'current_period_end' => $period['current_period_end'] ?? null, 'balance_micros' => $period['balance_micros'] ?? null, 'tokens_balance' => $period['tokens_balance'] ?? null];
    }

    /** Refund invoice lunas (semua gateway). Uang dikembalikan manual oleh admin; sistem menarik manfaat yang dibeli. */
    public function invoiceRefund(): array
    {
        $admin = $this->user();
        $inv = $this->db->table('invoices')->where('id', (int) $this->int('id', 0))->get()->getRowArray();
        if (! $inv) {
            throw new ApiException('Invoice tidak ditemukan.', 404);
        }
        $amount = (int) $this->int('amount', (int) $inv['amount_minor']);

        return ['ok' => true, 'effects' => \App\Libraries\Refunds::refund($inv, $admin, $amount, $this->str('note', 255), $this->bool('reverse') ?? true)];
    }

    public function paymentReject(): array
    {
        $admin = $this->user();
        $inv = $this->adminInvoice();
        $reason = trim($this->str('reason', 255));
        if ($inv['status'] !== 'open' || ! $inv['proof_uploaded_at']) {
            throw new ApiException('Tidak ada bukti bayar yang menunggu verifikasi.', 409);
        }
        if (mb_strlen($reason) < 5) {
            throw new ApiException('Tuliskan alasan penolakan (min. 5 karakter).', 422);
        }
        ManualPayment::reject($inv, $admin, $reason);

        return ['ok' => true];
    }

    /** Baca QRIS dari gambar QR yang diunggah admin (tidak menyimpan gambar). */
    public function qrisDecode(): array
    {
        $this->user();
        $file = $this->request->getFile('image');
        if (! $file || ! $file->isValid() || $file->getSize() > 5 * 1024 * 1024) {
            throw new ApiException('Unggah gambar QR (maks. 5 MB).', 422);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getTempName()) ?: '';
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new ApiException('Format gambar harus PNG/JPG/WEBP.', 422);
        }
        $payload = Qris::decodeImage($file->getTempName());
        $info = Qris::validate($payload);
        if ($info['has_amount']) {
            throw new ApiException('Ini QR transaksi (sudah berisi nominal). Unggah QRIS statis merchant Anda.', 422);
        }

        return ['payload' => $payload] + $info;
    }

    public function planSave(): array
    {
        $admin = $this->user();
        $code = $this->str('code', 40);
        $plan = $this->db->table('plans')->where('code', $code)->get()->getRowArray();
        if (! $plan) {
            throw new ApiException('Paket tidak ditemukan.', 404);
        }
        $data = [];
        if (array_key_exists('name', $this->input)) {
            $data['name'] = Util::title($this->str('name', 80), 80) ?: $plan['name'];
        }
        if (array_key_exists('description', $this->input)) {
            $data['description'] = mb_substr(trim($this->str('description', 255)), 0, 255);
        }
        if (array_key_exists('price_minor', $this->input)) {
            $price = (int) $this->int('price_minor', 0);
            if ($price < 0 || $price > 1_000_000_000) {
                throw new ApiException('Harga tidak valid.', 422);
            }
            $data['price_minor'] = $price;
            $data['billing_interval'] = $price > 0 ? 'month' : 'none';
        }
        if (($active = $this->bool('active')) !== null) {
            if (! $active && $code === 'free') {
                throw new ApiException('Paket free tidak dapat dinonaktifkan (dipakai sebagai fallback).', 409);
            }
            $data['active'] = $active ? 1 : 0;
        }
        $this->db->transStart();
        if ($data) {
            $this->db->table('plans')->where('id', $plan['id'])->update($data);
        }
        foreach ((array) ($this->input['features'] ?? []) as $f) {
            $key = (string) ($f['feature_key'] ?? '');
            if (! preg_match('/^[a-z_]{2,60}$/', $key)) {
                continue;
            }
            $row = ['enabled' => ! empty($f['enabled']) ? 1 : 0, 'quota_limit' => isset($f['quota_limit']) && $f['quota_limit'] !== '' && $f['quota_limit'] !== null ? max(0, (int) $f['quota_limit']) : null];
            if ($this->db->table('plan_features')->where(['plan_id' => $plan['id'], 'feature_key' => $key])->countAllResults()) {
                $this->db->table('plan_features')->where(['plan_id' => $plan['id'], 'feature_key' => $key])->update($row);
            } else {
                $this->db->table('plan_features')->insert($row + ['plan_id' => $plan['id'], 'feature_key' => $key, 'quota_period' => in_array($key, ['members', 'storage_mb', 'file_retention_days', 'projects', 'webhooks'], true) ? 'total' : 'month']);
            }
        }
        $this->db->transComplete();
        Audit::log((int) $admin['id'], 'plan_save', 'plan', (int) $plan['id'], ['code' => $code, 'changes' => $data, 'features' => count((array) ($this->input['features'] ?? []))]);

        return ['ok' => true];
    }

    /** Admin menetapkan paket workspace secara manual (mis. transfer bank / kontrak). */
    public function subscriptionSet(): array
    {
        $admin = $this->user();
        $ws = $this->db->table('workspaces')->where('uuid', strtolower($this->str('workspace_uuid', 40)))->get()->getRowArray();
        $plan = $this->db->table('plans')->where('code', $this->str('plan_code', 40))->get()->getRowArray();
        if (! $ws || ! $plan) {
            throw new ApiException('Workspace atau paket tidak ditemukan.', 404);
        }
        $months = (int) $this->int('months', 0);
        $status = $this->str('status', 20) ?: 'active';
        if (! in_array($status, ['active', 'trialing', 'canceled'], true)) {
            throw new ApiException('Status tidak valid.', 422);
        }
        if ($status === 'canceled') {
            $this->db->table('subscriptions')->where('workspace_id', $ws['id'])->update(['status' => 'canceled', 'canceled_at' => Util::now(), 'updated_at' => Util::now()]);
        } else {
            Billing::activate((int) $ws['id'], (int) $plan['id'], max(1, $months), $months > 0 ? null : null);
            if ($months === 0) {
                $this->db->table('subscriptions')->where('workspace_id', $ws['id'])->update(['current_period_end' => null]); // tanpa batas waktu
            }
            if ($status === 'trialing') {
                $this->db->table('subscriptions')->where('workspace_id', $ws['id'])->update(['status' => 'trialing', 'trial_ends_at' => Util::now(max(1, $months) * 30 * 86400)]);
            }
        }
        Audit::log((int) $admin['id'], 'subscription_set', 'workspace', (int) $ws['id'], ['plan' => $plan['code'], 'status' => $status, 'months' => $months]);

        return ['ok' => true];
    }
}
