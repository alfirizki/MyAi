<?php

namespace App\Libraries;

/**
 * Refund invoice lunas oleh admin. Uang dikembalikan manual (transfer/e-wallet) oleh admin;
 * sistem mencatat refund dan menarik manfaat yang dibeli:
 * - top up saldo API → saldo dikurangi (tidak di bawah 0),
 * - paket token → sisa token dari pembelian itu dihapus,
 * - langganan → masa aktif dipotong sebanyak bulan yang dibeli (bila habis, paket berakhir),
 * - komisi referral dari invoice itu ditarik.
 */
final class Refunds
{
    public static function refund(array $inv, array $admin, int $amountMinor, string $note, bool $reverse = true): array
    {
        if ($inv['status'] !== 'paid') {
            throw new ApiException('Hanya invoice lunas yang bisa direfund.', 409);
        }
        if ($amountMinor < 1 || $amountMinor > (int) $inv['amount_minor']) {
            throw new ApiException('Nominal refund 1 – ' . number_format((int) $inv['amount_minor'], 0, ',', '.') . '.', 422, ['field' => 'amount']);
        }
        $note = trim($note);
        if (mb_strlen($note) < 3) {
            throw new ApiException('Tulis alasan refund.', 422, ['field' => 'note']);
        }
        $db = db_connect();
        $db->transStart();
        $db->table('invoices')->where(['id' => $inv['id'], 'status' => 'paid'])->update([
            'status' => 'refunded', 'refunded_at' => Util::now(), 'refund_minor' => $amountMinor, 'refund_note' => mb_substr($note, 0, 255), 'refunded_by' => $admin['id'],
        ]);
        if (! $db->affectedRows()) {
            $db->transComplete();
            throw new ApiException('Invoice sudah diproses.', 409);
        }
        $effects = [];
        if ($reverse) {
            $ws = (int) $inv['workspace_id'];
            $kind = $inv['kind'] ?? 'subscription';
            if ($kind === 'topup') {
                $credit = (int) ($inv['credit_micros'] ?: (int) $inv['amount_minor'] * Credit::MICRO);
                $take = min($credit, max(0, Credit::balance($ws)));
                if ($take > 0) {
                    Credit::add($ws, -$take, 'refund', 'Refund ' . $inv['invoice_number'], (int) $admin['id']);
                }
                $effects['credit_removed_micros'] = $take;
            } elseif ($kind === 'tokens') {
                $left = (int) ($db->table('token_grants')->selectSum('tokens_left', 'n')->where('invoice_id', $inv['id'])->get()->getRow()->n ?? 0);
                $db->table('token_grants')->where('invoice_id', $inv['id'])->update(['tokens_left' => 0]);
                $effects['tokens_removed'] = $left;
            } else {
                $sub = $db->table('subscriptions')->where('workspace_id', $ws)->get()->getRowArray();
                if ($sub && (int) $sub['plan_id'] === (int) $inv['plan_id'] && $sub['current_period_end']) {
                    $end = strtotime('-' . max(1, (int) $inv['months']) . ' month', strtotime($sub['current_period_end'] . ' UTC'));
                    if ($end <= time()) {
                        $db->table('subscriptions')->where('workspace_id', $ws)->update(['status' => 'expired', 'current_period_end' => Util::now(), 'grace_ends_at' => null, 'updated_at' => Util::now()]);
                        $effects['subscription'] = 'expired';
                    } else {
                        $db->table('subscriptions')->where('workspace_id', $ws)->update(['current_period_end' => gmdate('Y-m-d H:i:s', $end), 'updated_at' => Util::now()]);
                        $effects['subscription'] = 'period_end ' . gmdate('Y-m-d H:i:s', $end);
                    }
                    Entitlements::flush();
                }
            }
            $effects += Referrals::reverse($inv);
        }
        $db->table('payment_events')->insert([
            'provider' => 'refund', 'event_id' => $inv['invoice_number'], 'event_type' => 'invoice.refunded', 'status' => 'processed',
            'payload' => json_encode(['invoice' => $inv['invoice_number'], 'amount' => $amountMinor, 'by' => (int) $admin['id'], 'note' => $note, 'effects' => $effects], JSON_UNESCAPED_UNICODE),
            'received_at' => Util::now(),
        ]);
        $db->transComplete();
        Audit::log((int) $admin['id'], 'billing.refund', 'workspace', (int) $inv['workspace_id'], ['invoice' => $inv['invoice_number'], 'amount' => $amountMinor] + $effects);
        if (Mailer::configured() && $inv['created_by']) {
            $email = $db->table('users')->select('email')->where('id', $inv['created_by'])->get()->getRow()->email ?? null;
            if ($email) {
                try {
                    Mailer::send($email, 'Refund diproses — ' . $inv['invoice_number'], 'Refund invoice ' . $inv['invoice_number'] . ' sebesar Rp ' . number_format($amountMinor, 0, ',', '.')
                        . " telah kami proses.\nAlasan: " . $note . "\n\nDana dikirim ke rekening/e-wallet Anda dalam 7 hari kerja.");
                } catch (\Throwable $e) {
                    log_message('warning', '[refund] email gagal: {e}', ['e' => $e->getMessage()]);
                }
            }
        }

        return $effects;
    }
}
