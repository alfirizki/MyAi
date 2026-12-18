<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Credit;
use App\Libraries\Entitlements;
use App\Libraries\ManualPayment;
use App\Libraries\Midtrans;
use App\Libraries\RateLimiter;
use App\Libraries\TokenWallet;
use App\Libraries\Util;

/** Toko: member membeli paket langganan & paket token; admin mengelola katalog paket token dan saldo token. */
class StoreApi extends BaseApi
{
    /** Ringkasan toko untuk workspace aktif. */
    public function overview(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $wsId = (int) $ws['id'];
        $canBuy = in_array($ws['role'], ['owner', 'admin'], true);
        $sub = Entitlements::subscription($wsId);
        $active = $sub && ! in_array($sub['status'], ['canceled', 'expired'], true);
        $orders = [];
        if ($canBuy) {
            $orders = $this->db->table('invoices i')->select("i.invoice_number, i.kind, i.tokens, i.amount_minor, i.currency, i.status, i.gateway, i.months, i.due_at, i.paid_at, i.created_at, i.proof_uploaded_at, i.review_note, IF(i.status = 'open', i.checkout_url, NULL) AS checkout_url, p.name AS plan, tp.name AS pack", false)
                ->join('plans p', 'p.id = i.plan_id', 'left')->join('token_packs tp', 'tp.id = i.token_pack_id', 'left')
                ->where('i.workspace_id', $wsId)->orderBy('i.id', 'DESC')->limit(20)->get()->getResultArray();
            foreach ($orders as &$o) {
                $o['amount_minor'] = (int) $o['amount_minor'];
                $o['tokens'] = $o['tokens'] === null ? null : (int) $o['tokens'];
            }
        }

        return WorkspaceApi::gateway() + [
            'workspace' => ['uuid' => $ws['uuid'], 'name' => $ws['name'], 'role' => $ws['role'], 'can_buy' => $canBuy],
            'subscription' => $sub ? ['plan_code' => $active ? $sub['plan_code'] : 'free', 'plan_name' => $active ? $sub['plan_name'] : 'Free', 'status' => $sub['status'], 'current_period_end' => $sub['current_period_end']] : null,
            'plan_tokens' => TokenWallet::plan($wsId),
            'wallet' => ['balance' => TokenWallet::balance($wsId), 'next_expiry' => TokenWallet::nextExpiry($wsId), 'history' => $canBuy ? TokenWallet::history($wsId, 15) : []],
            'packs' => TokenWallet::packs(),
            'plans' => WorkspaceApi::plans(),
            'api_credit' => Credit::mode() === 'credit' ? ['balance_micros' => Credit::balance($wsId)] : null,
            'orders' => $orders,
        ];
    }

    /** Beli paket token: invoice QRIS/transfer (manual) atau Midtrans. */
    public function buyTokens(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        if (! in_array($ws['role'], ['owner', 'admin'], true)) {
            throw new ApiException('Hanya owner/admin workspace yang dapat membeli paket token.', 403);
        }
        $manual = ManualPayment::configured();
        if (! $manual && ! Midtrans::configured()) {
            throw new ApiException('Pembayaran belum aktif. Admin perlu mengisi QRIS / rekening bank di Pengaturan sistem.', 503);
        }
        RateLimiter::hit('checkout', (string) $user['id']);
        $pack = $this->db->table('token_packs')->where(['code' => $this->str('pack_code', 40), 'active' => 1])->get()->getRowArray();
        if (! $pack || (int) $pack['price_minor'] <= 0 || (int) $pack['tokens'] <= 0) {
            throw new ApiException('Paket token tidak tersedia.', 422);
        }
        if ($pack['currency'] !== 'IDR') {
            throw new ApiException('Pembayaran hanya mendukung IDR.', 422);
        }
        if ($manual) {
            $inv = ManualPayment::createTokenOrder($ws, $pack, $user);
            Audit::log((int) $user['id'], 'store.buy_tokens', 'workspace', (int) $ws['id'], ['invoice' => $inv['invoice_number'], 'pack' => $pack['code'], 'amount' => (int) $inv['amount_minor']]);

            return ['ok' => true, 'mode' => 'manual', 'order_id' => $inv['invoice_number'], 'amount' => (int) $inv['amount_minor'], 'invoice' => ManualPayment::view($inv)];
        }
        $orderId = 'TOK-' . gmdate('ymdHis') . '-' . strtoupper(Util::token(3));
        $finish = rtrim(base_url(), '/') . '/?view=toko&checkout=' . rawurlencode($orderId);
        $snap = Midtrans::createTransaction($orderId, (int) $pack['price_minor'], $pack['name'] . ' · ' . number_format((int) $pack['tokens'], 0, ',', '.') . ' token', $user['email'], $finish);
        $this->db->table('invoices')->insert([
            'workspace_id' => $ws['id'], 'plan_id' => null, 'kind' => 'tokens', 'token_pack_id' => $pack['id'], 'tokens' => (int) $pack['tokens'], 'invoice_number' => $orderId,
            'amount_minor' => (int) $pack['price_minor'], 'currency' => 'IDR', 'status' => 'open', 'gateway' => 'midtrans', 'months' => 0, 'external_id' => $snap['token'],
            'checkout_url' => $snap['redirect_url'], 'due_at' => Util::now(86400), 'created_at' => Util::now(), 'created_by' => $user['id'],
        ]);
        Audit::log((int) $user['id'], 'store.buy_tokens', 'workspace', (int) $ws['id'], ['order_id' => $orderId, 'pack' => $pack['code'], 'amount' => (int) $pack['price_minor']]);

        return ['ok' => true, 'order_id' => $orderId, 'amount' => (int) $pack['price_minor'], 'redirect_url' => $snap['redirect_url']];
    }

    /* ------------------------------------------------------------------ admin */

    public function adminOverview(): array
    {
        $this->user();
        [, $start, $end] = Util::monthRange();
        $sales = $this->db->table('invoices')->select('kind, COUNT(*) AS n, COALESCE(SUM(amount_minor),0) AS amount')
            ->where('status', 'paid')->where('paid_at >=', $start)->where('paid_at <', $end)->groupBy('kind')->get()->getResultArray();
        $byKind = ['subscription' => ['count' => 0, 'amount' => 0], 'tokens' => ['count' => 0, 'amount' => 0], 'topup' => ['count' => 0, 'amount' => 0]];
        foreach ($sales as $s) {
            $byKind[$s['kind']] = ['count' => (int) $s['n'], 'amount' => (int) $s['amount']];
        }
        $packs = TokenWallet::packs(true);
        $sold = array_column($this->db->table('invoices')->select('token_pack_id, COUNT(*) AS n, COALESCE(SUM(amount_minor),0) AS amount')
            ->where(['kind' => 'tokens', 'status' => 'paid'])->groupBy('token_pack_id')->get()->getResultArray(), null, 'token_pack_id');
        foreach ($packs as &$p) {
            $p['sold'] = (int) ($sold[$p['id']]['n'] ?? 0);
            $p['revenue'] = (int) ($sold[$p['id']]['amount'] ?? 0);
        }
        $now = Util::now();
        $wallets = $this->db->query("SELECT w.uuid, w.name, u.email AS owner,
                COALESCE(SUM(CASE WHEN g.tokens_left > 0 AND (g.expires_at IS NULL OR g.expires_at > ?) THEN g.tokens_left END),0) AS balance,
                MIN(CASE WHEN g.tokens_left > 0 AND g.expires_at > ? THEN g.expires_at END) AS next_expiry,
                COALESCE(SUM(CASE WHEN g.tokens > 0 THEN g.tokens END),0) AS total
            FROM workspaces w
            LEFT JOIN token_grants g ON g.workspace_id = w.id
            LEFT JOIN workspace_members m ON m.workspace_id = w.id AND m.role = 'owner'
            LEFT JOIN users u ON u.id = m.user_id
            GROUP BY w.id, w.uuid, w.name, u.email
            ORDER BY balance DESC, w.name LIMIT 200", [$now, $now])->getResultArray();
        foreach ($wallets as &$w) {
            $w['balance'] = (int) $w['balance'];
            $w['total'] = (int) $w['total'];
        }
        $recent = $this->db->table('invoices i')->select('i.invoice_number, i.kind, i.tokens, i.amount_minor, i.currency, i.paid_at, i.gateway, w.name AS workspace, p.name AS plan, tp.name AS pack')
            ->join('workspaces w', 'w.id = i.workspace_id')->join('plans p', 'p.id = i.plan_id', 'left')->join('token_packs tp', 'tp.id = i.token_pack_id', 'left')
            ->where('i.status', 'paid')->orderBy('i.paid_at', 'DESC')->limit(15)->get()->getResultArray();
        foreach ($recent as &$r) {
            $r['amount_minor'] = (int) $r['amount_minor'];
            $r['tokens'] = $r['tokens'] === null ? null : (int) $r['tokens'];
        }
        $awaiting = $this->db->table('invoices')->where(['gateway' => 'manual', 'status' => 'open'])->where('proof_uploaded_at IS NOT NULL')->countAllResults();

        return ['month' => gmdate('Y-m'), 'sales' => $byKind, 'packs' => $packs, 'wallets' => $wallets, 'recent' => $recent, 'awaiting_review' => $awaiting];
    }

    public function packSave(): array
    {
        $admin = $this->user();
        $id = $this->int('id');
        $code = strtolower(trim($this->str('code', 40)));
        $name = trim($this->str('name', 80));
        $tokens = (int) $this->int('tokens', 0);
        $price = (int) $this->int('price_minor', 0);
        $days = $this->int('valid_days');
        if (! preg_match('/^[a-z0-9][a-z0-9-]{1,38}$/', $code)) {
            throw new ApiException('Kode paket: huruf kecil, angka, dan tanda hubung (2–39 karakter).', 422);
        }
        if (mb_strlen($name) < 2) {
            throw new ApiException('Nama paket wajib diisi.', 422);
        }
        if ($tokens < 1000 || $tokens > 10_000_000_000) {
            throw new ApiException('Jumlah token minimal 1.000.', 422);
        }
        if ($price < 1000 || $price > 100_000_000) {
            throw new ApiException('Harga minimal Rp 1.000.', 422);
        }
        if ($days !== null && ($days < 1 || $days > 3650)) {
            throw new ApiException('Masa berlaku 1–3650 hari, atau kosong (tidak kedaluwarsa).', 422);
        }
        $dup = $this->db->table('token_packs')->where('code', $code);
        if ($id) {
            $dup->where('id !=', $id);
        }
        if ($dup->countAllResults()) {
            throw new ApiException('Kode paket sudah dipakai.', 409);
        }
        $row = [
            'code' => $code, 'name' => $name, 'description' => mb_substr(trim($this->str('description', 255)), 0, 255) ?: null, 'tokens' => $tokens,
            'price_minor' => $price, 'valid_days' => $days, 'highlight' => $this->bool('highlight') ? 1 : 0,
            'active' => $this->bool('active') === false ? 0 : 1, 'sort_order' => (int) $this->int('sort_order', 0), 'updated_at' => Util::now(),
        ];
        if ($id) {
            if (! $this->db->table('token_packs')->where('id', $id)->countAllResults()) {
                throw new ApiException('Paket tidak ditemukan.', 404);
            }
            $this->db->table('token_packs')->where('id', $id)->update($row);
        } else {
            $this->db->table('token_packs')->insert($row + ['created_at' => Util::now(), 'currency' => 'IDR']);
            $id = (int) $this->db->insertID();
        }
        Audit::log((int) $admin['id'], 'store.pack_save', 'token_pack', $id, ['code' => $code, 'tokens' => $tokens, 'price' => $price, 'active' => $row['active']]);

        return ['ok' => true, 'pack' => TokenWallet::packView($this->db->table('token_packs')->where('id', $id)->get()->getRowArray())];
    }

    public function packDelete(): array
    {
        $admin = $this->user();
        $id = (int) $this->int('id', 0);
        $pack = $this->db->table('token_packs')->where('id', $id)->get()->getRowArray();
        if (! $pack) {
            throw new ApiException('Paket tidak ditemukan.', 404);
        }
        if ($this->db->table('invoices')->where(['token_pack_id' => $id, 'status' => 'open'])->countAllResults()) {
            throw new ApiException('Masih ada invoice terbuka untuk paket ini. Nonaktifkan paket saja agar tidak bisa dibeli lagi.', 409);
        }
        $this->db->table('token_packs')->where('id', $id)->delete();
        Audit::log((int) $admin['id'], 'store.pack_delete', 'token_pack', $id, ['code' => $pack['code']]);

        return ['ok' => true];
    }

    public function tokenAdjust(): array
    {
        $admin = $this->user();
        $ws = $this->db->table('workspaces')->where('uuid', $this->str('workspace_uuid', 36))->get()->getRowArray();
        if (! $ws) {
            throw new ApiException('Workspace tidak ditemukan.', 404);
        }
        $tokens = (int) $this->int('tokens', 0);
        if ($tokens === 0 || abs($tokens) > 10_000_000_000) {
            throw new ApiException('Jumlah token tidak boleh 0.', 422);
        }
        $note = trim($this->str('note', 255));
        if (mb_strlen($note) < 3) {
            throw new ApiException('Tulis alasan penyesuaian (min. 3 karakter).', 422);
        }
        $days = $this->int('valid_days');
        if ($days !== null && ($days < 1 || $days > 3650)) {
            throw new ApiException('Masa berlaku 1–3650 hari.', 422);
        }
        $balance = TokenWallet::adjust((int) $ws['id'], $tokens, $note, (int) $admin['id'], $tokens > 0 ? $days : null);
        Audit::log((int) $admin['id'], 'store.token_adjust', 'workspace', (int) $ws['id'], ['tokens' => $tokens, 'note' => $note, 'balance' => $balance]);

        return ['ok' => true, 'balance' => $balance];
    }
}
