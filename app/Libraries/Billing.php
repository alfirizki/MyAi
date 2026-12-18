<?php

namespace App\Libraries;

/** Logika langganan bersama (webhook generik, Midtrans, admin). */
final class Billing
{
    /** Aktifkan/perpanjang paket workspace setelah pembayaran lunas. */
    public static function activate(int $workspaceId, int $planId, int $months, ?string $periodEnd = null): array
    {
        $db = db_connect();
        $sub = $db->table('subscriptions')->where('workspace_id', $workspaceId)->get()->getRowArray();
        $base = time();
        if ($sub && (int) $sub['plan_id'] === $planId && in_array($sub['status'], ['active', 'trialing', 'grace'], true) && $sub['current_period_end'] && strtotime($sub['current_period_end'] . ' UTC') > $base) {
            $base = strtotime($sub['current_period_end'] . ' UTC'); // perpanjangan: lanjut dari akhir periode
        }
        $end = $periodEnd ?? gmdate('Y-m-d H:i:s', strtotime('+' . max(1, $months) . ' month', $base));
        $data = ['plan_id' => $planId, 'status' => 'active', 'current_period_start' => Util::now(), 'current_period_end' => $end,
            'grace_ends_at' => null, 'canceled_at' => null, 'trial_ends_at' => null, 'updated_at' => Util::now()];
        if ($sub) {
            $db->table('subscriptions')->where('workspace_id', $workspaceId)->update($data);
        } else {
            $db->table('subscriptions')->insert($data + ['workspace_id' => $workspaceId, 'starts_at' => Util::now(), 'created_at' => Util::now()]);
        }

        return ['current_period_end' => $end];
    }

    /**
     * Lifecycle harian: active yang lewat periode → grace 7 hari → expired (kembali ke batas free).
     * Dipanggil oleh cron (chatai:retention) dan aman dijalankan berulang.
     */
    public static function lifecycle(): array
    {
        $db = db_connect();
        $now = Util::now();
        $db->table('subscriptions')->whereIn('status', ['active', 'trialing'])->where('current_period_end IS NOT NULL')->where('current_period_end <', $now)
            ->update(['status' => 'grace', 'grace_ends_at' => Util::now(7 * 86400), 'updated_at' => $now]);
        $grace = $db->affectedRows();
        $db->table('subscriptions')->whereIn('status', ['grace', 'past_due'])->where('grace_ends_at <', $now)->update(['status' => 'expired', 'updated_at' => $now]);
        $expired = $db->affectedRows();
        // Invoice manual yang buktinya sedang diverifikasi tidak dibatalkan otomatis.
        $db->table('invoices')->where('status', 'open')->where('due_at <', $now)->where('proof_uploaded_at IS NULL')->update(['status' => 'void']);

        return ['to_grace' => $grace, 'expired' => $expired, 'voided_invoices' => $db->affectedRows()];
    }
}
