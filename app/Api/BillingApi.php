<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Billing;
use App\Libraries\Midtrans;
use App\Libraries\RateLimiter;
use App\Libraries\Settings;
use App\Libraries\Util;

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
        if (! Midtrans::configured()) {
            throw new ApiException('Checkout belum aktif. Admin perlu mengisi Midtrans di Pengaturan sistem.', 503);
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
            throw new ApiException('Midtrans hanya mendukung IDR.', 422);
        }
        $amount = self::price($plan, $months);
        $orderId = 'CAI-' . gmdate('ymdHis') . '-' . strtoupper(Util::token(3));
        $finish = rtrim(base_url(), '/') . '/?view=workspace&checkout=' . rawurlencode($orderId);
        $snap = Midtrans::createTransaction($orderId, $amount, $plan['name'] . ' ' . $months . ' bulan · ' . $ws['name'], $user['email'], $finish);
        $this->db->table('invoices')->insert([
            'workspace_id' => $ws['id'], 'plan_id' => $plan['id'], 'invoice_number' => $orderId, 'amount_minor' => $amount, 'currency' => 'IDR',
            'status' => 'open', 'gateway' => 'midtrans', 'months' => $months, 'external_id' => $snap['token'], 'checkout_url' => $snap['redirect_url'],
            'due_at' => Util::now(86400), 'created_at' => Util::now(), 'created_by' => $user['id'],
        ]);
        Audit::log((int) $user['id'], 'billing.checkout', 'workspace', (int) $ws['id'], ['order_id' => $orderId, 'plan' => $plan['code'], 'months' => $months, 'amount' => $amount]);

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

        return ['invoice' => ['invoice_number' => $inv['invoice_number'], 'status' => $inv['status'], 'amount_minor' => (int) $inv['amount_minor'], 'currency' => $inv['currency'], 'paid_at' => $inv['paid_at']]];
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
                $this->db->table('plan_features')->insert($row + ['plan_id' => $plan['id'], 'feature_key' => $key, 'quota_period' => $key === 'members' ? 'total' : 'month']);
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
