<?php

namespace App\Libraries;

/**
 * Program referral: setiap pengguna punya kode/tautan (/?ref=KODE). Saat pengguna yang diajak membayar invoice,
 * pengajak mendapat komisi: persentase nominal sebagai saldo API, atau sejumlah token (diatur admin).
 * Komisi ditarik kembali bila invoice direfund.
 */
final class Referrals
{
    public static function enabled(): bool
    {
        return (bool) Settings::get('referral.enabled');
    }

    public static function code(array $user): string
    {
        if (! empty($user['referral_code'])) {
            return $user['referral_code'];
        }
        $db = db_connect();
        for ($i = 0; $i < 10; $i++) {
            $code = strtoupper(substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(9))), 0, 8));
            $code = preg_replace('/[^A-Z0-9]/', 'X', $code);
            if (! $db->table('users')->where('referral_code', $code)->countAllResults()) {
                $db->table('users')->where('id', $user['id'])->where('referral_code IS NULL')->update(['referral_code' => $code]);
                break;
            }
        }

        return (string) $db->table('users')->select('referral_code')->where('id', $user['id'])->get()->getRow()->referral_code;
    }

    /** Hubungkan pengguna baru ke pengajak (dipanggil saat registrasi). */
    public static function attach(int $newUserId, string $code): void
    {
        $code = strtoupper(trim($code));
        if (! self::enabled() || ! preg_match('/^[A-Z0-9]{4,16}$/', $code)) {
            return;
        }
        $db = db_connect();
        $ref = $db->table('users')->select('id')->where(['referral_code' => $code, 'active' => 1])->get()->getRowArray();
        if ($ref && (int) $ref['id'] !== $newUserId) {
            $db->table('users')->where('id', $newUserId)->where('referred_by IS NULL')->update(['referred_by' => (int) $ref['id']]);
        }
    }

    /** Komisi untuk invoice lunas (idempoten per invoice). */
    public static function reward(array $inv): void
    {
        if (! self::enabled() || empty($inv['created_by'])) {
            return;
        }
        $db = db_connect();
        $buyer = $db->table('users')->select('id, referred_by')->where('id', $inv['created_by'])->get()->getRowArray();
        if (! $buyer || ! $buyer['referred_by']) {
            return;
        }
        if (Settings::get('referral.first_only') && $db->table('referral_rewards')->where('referred_id', $buyer['id'])->countAllResults()) {
            return;
        }
        if ($db->table('referral_rewards')->where('invoice_id', $inv['id'])->countAllResults()) {
            return;
        }
        $referrer = $db->table('users')->select('id, current_workspace_id, active')->where('id', $buyer['referred_by'])->get()->getRowArray();
        $wsId = (int) ($referrer['current_workspace_id'] ?? 0);
        if (! $referrer || (int) $referrer['active'] !== 1 || ! $wsId) {
            return;
        }
        $type = Settings::get('referral.reward_type') === 'tokens' ? 'tokens' : 'credit';
        if ($type === 'credit') {
            $pct = max(0, min(50, (float) Settings::get('referral.percent')));
            $amount = (int) floor((int) $inv['amount_minor'] * $pct / 100);
            $cap = (int) Settings::get('referral.max_reward');
            $amount = $cap > 0 ? min($amount, $cap) : $amount;
            if ($amount <= 0) {
                return;
            }
            $micros = $amount * Credit::MICRO;
        } else {
            $micros = max(0, (int) Settings::get('referral.tokens'));
            if ($micros <= 0) {
                return;
            }
        }
        $db->table('referral_rewards')->insert([
            'referrer_id' => $referrer['id'], 'referred_id' => $buyer['id'], 'invoice_id' => $inv['id'], 'workspace_id' => $wsId,
            'amount_micros' => $micros, 'status' => $type === 'credit' ? 'credited' : 'tokens', 'created_at' => Util::now(),
        ]);
        $note = 'Komisi referral ' . $inv['invoice_number'];
        if ($type === 'credit') {
            Credit::add($wsId, $micros, 'adjustment', $note);
        } else {
            TokenWallet::adjust($wsId, $micros, $note, null, 90);
        }
        Audit::log(null, 'referral.reward', 'user', (int) $referrer['id'], ['invoice' => $inv['invoice_number'], 'type' => $type, 'amount' => $micros]);
    }

    /** Tarik komisi dari invoice yang direfund. */
    public static function reverse(array $inv): array
    {
        $db = db_connect();
        $r = $db->table('referral_rewards')->where('invoice_id', $inv['id'])->whereIn('status', ['credited', 'tokens'])->get()->getRowArray();
        if (! $r) {
            return [];
        }
        $ws = (int) $r['workspace_id'];
        if ($r['status'] === 'credited') {
            $take = min((int) $r['amount_micros'], max(0, Credit::balance($ws)));
            if ($take > 0) {
                Credit::add($ws, -$take, 'adjustment', 'Komisi referral ditarik (refund ' . $inv['invoice_number'] . ')');
            }
        } else {
            $take = min((int) $r['amount_micros'], TokenWallet::balance($ws));
            if ($take > 0) {
                TokenWallet::adjust($ws, -$take, 'Komisi referral ditarik (refund ' . $inv['invoice_number'] . ')', null);
            }
        }
        $db->table('referral_rewards')->where('id', $r['id'])->update(['status' => 'reversed']);

        return ['referral_reversed' => $take];
    }

    /** Ringkasan untuk halaman referral pengguna. */
    public static function overview(array $user): array
    {
        $db = db_connect();
        $code = self::code($user);
        $rewards = $db->table('referral_rewards')->where('referrer_id', $user['id'])->orderBy('id', 'DESC')->limit(50)->get()->getResultArray();
        $type = Settings::get('referral.reward_type') === 'tokens' ? 'tokens' : 'credit';

        return [
            'enabled' => self::enabled(), 'code' => $code, 'link' => rtrim(base_url(), '/') . '/?ref=' . $code,
            'reward_type' => $type, 'percent' => (float) Settings::get('referral.percent'), 'tokens' => (int) Settings::get('referral.tokens'),
            'max_reward' => (int) Settings::get('referral.max_reward'), 'first_only' => (bool) Settings::get('referral.first_only'),
            'signups' => $db->table('users')->where('referred_by', $user['id'])->countAllResults(),
            'paid' => count(array_filter($rewards, static fn ($r) => $r['status'] !== 'reversed')),
            'credit_micros' => array_sum(array_map(static fn ($r) => $r['status'] === 'credited' ? (int) $r['amount_micros'] : 0, $rewards)),
            'tokens_earned' => array_sum(array_map(static fn ($r) => $r['status'] === 'tokens' ? (int) $r['amount_micros'] : 0, $rewards)),
            'rewards' => array_map(static fn ($r) => ['created_at' => $r['created_at'], 'status' => $r['status'], 'amount' => (int) $r['amount_micros']], $rewards),
        ];
    }
}
