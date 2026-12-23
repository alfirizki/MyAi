<?php

namespace App\Libraries;

/**
 * Pengingat email untuk owner/admin workspace (dijalankan cron harian chatai:retention atau chatai:remind):
 * - sub_expiring    : paket langganan berbayar berakhir dalam N hari (pembayaran manual tidak diperpanjang otomatis)
 * - sub_grace       : paket sudah lewat periode, masuk masa tenggang
 * - sub_expired     : masa tenggang habis, kembali ke batas Free
 * - tokens_expiring : token Toko yang masih tersisa akan kedaluwarsa dalam N hari
 * - quota_90        : kuota token bulanan paket terpakai ≥ 90%
 * Setiap pengingat dikirim sekali per (workspace, jenis, ref) — dicatat di reminders_sent.
 */
final class Reminders
{
    public static function run(bool $dryRun = false): array
    {
        if (! Settings::get('billing.reminders')) {
            return ['skipped' => 'dinonaktifkan di Pengaturan sistem'];
        }
        if (! Mailer::configured() && ! $dryRun) {
            return ['skipped' => 'SMTP belum diatur'];
        }
        $days = max(1, min(14, (int) Settings::get('billing.reminder_days') ?: 3));
        $out = ['sub_expiring' => 0, 'sub_grace' => 0, 'sub_expired' => 0, 'tokens_expiring' => 0, 'quota_90' => 0, 'emails' => 0];
        foreach (self::collect($days) as $r) {
            if (self::sent((int) $r['workspace_id'], $r['kind'], $r['ref'])) {
                continue;
            }
            $to = self::recipients((int) $r['workspace_id']);
            if (! $dryRun) {
                foreach ($to as $email) {
                    try {
                        if (Mailer::send($email, $r['subject'], $r['body']) === true) {
                            $out['emails']++;
                        }
                    } catch (\Throwable $e) {
                        log_message('warning', '[reminder] email gagal: {e}', ['e' => $e->getMessage()]);
                    }
                }
            } else {
                $out['emails'] += count($to);
                $out[$r['kind']]++;

                continue;
            }
            db_connect()->query('INSERT IGNORE INTO reminders_sent (workspace_id, kind, ref, recipients, sent_at) VALUES (?, ?, ?, ?, ?)',
                [$r['workspace_id'], $r['kind'], $r['ref'], count($to), Util::now()]);
            $out[$r['kind']]++;
        }

        return $out;
    }

    /** Daftar pengingat yang jatuh tempo (belum difilter yang sudah terkirim). */
    public static function collect(int $days): array
    {
        $db = db_connect();
        $now = Util::now();
        $soon = Util::now($days * 86400);
        $url = rtrim(base_url(), '/');
        $out = [];

        $subs = $db->table('subscriptions s')->select('s.workspace_id, s.status, s.current_period_end, s.grace_ends_at, s.updated_at, p.name AS plan, w.name AS workspace')
            ->join('plans p', 'p.id = s.plan_id')->join('workspaces w', 'w.id = s.workspace_id')
            ->where('p.price_minor >', 0)->whereIn('s.status', ['active', 'grace', 'expired'])->where('s.current_period_end IS NOT NULL')->get()->getResultArray();
        foreach ($subs as $s) {
            $end = self::date($s['current_period_end']);
            $ref = substr((string) $s['current_period_end'], 0, 10);
            if ($s['status'] === 'active' && $s['current_period_end'] > $now && $s['current_period_end'] <= $soon) {
                $out[] = self::item($s['workspace_id'], 'sub_expiring', $ref, "Paket {$s['plan']} berakhir {$end}",
                    "Paket {$s['plan']} untuk workspace \"{$s['workspace']}\" akan berakhir pada {$end}.\n\nPembayaran QRIS/transfer tidak diperpanjang otomatis. Perpanjang sekarang agar kuota dan fitur tidak terputus:\n{$url}/?view=toko&tab=plan");
            } elseif ($s['status'] === 'grace') {
                $grace = self::date((string) $s['grace_ends_at']);
                $out[] = self::item($s['workspace_id'], 'sub_grace', $ref, "Paket {$s['plan']} sudah berakhir — masa tenggang sampai {$grace}",
                    "Paket {$s['plan']} untuk workspace \"{$s['workspace']}\" berakhir pada {$end}. Fitur paket masih aktif selama masa tenggang sampai {$grace}.\n\nSetelah itu workspace kembali ke batas paket Free. Perpanjang di:\n{$url}/?view=toko&tab=plan");
            } elseif ($s['status'] === 'expired' && $s['updated_at'] >= Util::now(-7 * 86400)) {
                $out[] = self::item($s['workspace_id'], 'sub_expired', $ref, "Paket {$s['plan']} telah berakhir",
                    "Masa tenggang paket {$s['plan']} untuk workspace \"{$s['workspace']}\" telah habis. Workspace sekarang memakai batas paket Free.\n\nAktifkan kembali kapan saja di:\n{$url}/?view=toko&tab=plan");
            }
        }

        $grants = $db->table('token_grants g')->select('g.id, g.workspace_id, g.tokens_left, g.expires_at, w.name AS workspace')
            ->join('workspaces w', 'w.id = g.workspace_id')->where('g.tokens_left >', 0)->where('g.expires_at >', $now)->where('g.expires_at <=', $soon)->get()->getResultArray();
        foreach ($grants as $g) {
            $n = number_format((int) $g['tokens_left'], 0, ',', '.');
            $out[] = self::item($g['workspace_id'], 'tokens_expiring', (string) $g['id'], "{$n} token akan kedaluwarsa " . self::date($g['expires_at']),
                "Workspace \"{$g['workspace']}\" masih punya {$n} token tambahan dari Toko yang akan kedaluwarsa pada " . self::date($g['expires_at']) . ".\n\nToken dipakai otomatis setelah kuota bulanan paket habis. Lihat saldo token di:\n{$url}/?view=toko");
        }

        // Workspace yang memakai token dalam 31 hari terakhir; periode kuota tiap workspace bisa berbeda (siklus Free).
        $active = array_column($db->table('token_usage')->select('DISTINCT workspace_id', false)->where('created_at >=', Util::now(-31 * 86400))->where('workspace_id IS NOT NULL')->get()->getResultArray(), 'workspace_id');
        foreach ($active as $wsId) {
            $p = TokenWallet::plan((int) $wsId);
            if ($p['limit'] === null || $p['limit'] <= 0 || $p['used'] < $p['limit'] * 0.9) {
                continue;
            }
            $ws = $db->table('workspaces')->select('name')->where('id', $wsId)->get()->getRowArray();
            $wallet = TokenWallet::balance((int) $wsId);
            $left = number_format(max(0, (int) $p['remaining']), 0, ',', '.');
            $period = Period::workspace((int) $wsId);
            $reset = $period['end'] ? Period::wib($period['end']) : '-';
            $out[] = self::item($wsId, 'quota_90', $period[0], "Kuota token bulan ini hampir habis ({$left} tersisa)",
                "Workspace \"" . ($ws['name'] ?? '-') . "\" sudah memakai " . number_format((int) $p['used'], 0, ',', '.') . ' dari ' . number_format((int) $p['limit'], 0, ',', '.') . " token kuota bulan ini.\n\n"
                . ($wallet > 0 ? 'Setelah kuota habis, ' . number_format($wallet, 0, ',', '.') . " token tambahan dari Toko akan dipakai otomatis.\n\n" : "Setelah kuota habis, chat dan API berhenti sampai kuota direset pada {$reset}. Beli paket token agar tetap jalan.\n\n")
                . "{$url}/?view=toko");
        }

        return $out;
    }

    public static function sent(int $workspaceId, string $kind, string $ref): bool
    {
        return db_connect()->table('reminders_sent')->where(['workspace_id' => $workspaceId, 'kind' => $kind, 'ref' => $ref])->countAllResults() > 0;
    }

    /** Email owner/admin workspace yang akunnya aktif. */
    public static function recipients(int $workspaceId): array
    {
        return array_column(db_connect()->table('workspace_members m')->select('u.email')->join('users u', 'u.id = m.user_id')
            ->where(['m.workspace_id' => $workspaceId, 'u.active' => 1])->whereIn('m.role', ['owner', 'admin'])->get()->getResultArray(), 'email');
    }

    private static function item(int|string $ws, string $kind, string $ref, string $subject, string $body): array
    {
        $name = \App\Libraries\Util::appName();

        return ['workspace_id' => (int) $ws, 'kind' => $kind, 'ref' => $ref, 'subject' => $subject . ' — ' . $name,
            'body' => "Halo,\n\n{$body}\n\nSalam,\n{$name}\n\n(Email otomatis. Atur notifikasi ini dengan menghubungi admin layanan.)"];
    }

    private static function date(string $utc): string
    {
        return Period::wib($utc);
    }
}
