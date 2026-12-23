<?php

namespace App\Libraries;

/**
 * Dompet token tambahan per workspace (paket token dari Toko / pemberian admin).
 *
 * Urutan pemakaian: kuota token paket bulanan dulu; setelah habis, token tambahan dipakai
 * (yang paling cepat kedaluwarsa lebih dulu). Tiap request dibebankan sebesar bagiannya yang melewati
 * kuota paket, dihitung dari pemakaian bulan ini sebelum request tersebut (urut id) di bawah kunci baris
 * workspace — tidak dobel untuk request paralel dan tetap benar bila paket naik/turun di tengah bulan.
 */
final class TokenWallet
{
    /** Saldo token tambahan yang masih berlaku. */
    public static function balance(int $workspaceId): int
    {
        return (int) (db_connect()->table('token_grants')->selectSum('tokens_left', 't')
            ->where('workspace_id', $workspaceId)->where('tokens_left >', 0)
            ->groupStart()->where('expires_at IS NULL')->orWhere('expires_at >', Util::now())->groupEnd()
            ->get()->getRow()->t ?? 0);
    }

    /** @return array{limit:?int, used:int, remaining:?int} kuota token paket bulan ini */
    public static function plan(int $workspaceId): array
    {
        $f = Entitlements::feature($workspaceId, 'tokens');
        $used = Quota::workspaceUsedThisMonth($workspaceId);

        $period = Period::workspace($workspaceId);

        return ['limit' => $f['limit'], 'used' => $used, 'remaining' => $f['limit'] === null ? null : max(0, $f['limit'] - $used),
            'period' => $period['kind'], 'cycle_started' => $period['started'], 'resets_at' => $period['end']];
    }

    /** Boleh memulai request baru: kuota paket masih ada atau saldo token tambahan > 0. */
    public static function canUse(int $workspaceId): bool
    {
        $p = self::plan($workspaceId);

        return $p['limit'] === null || $p['remaining'] > 0 || self::balance($workspaceId) > 0;
    }

    public static function exhaustedMessage(): string
    {
        return 'Kuota token paket workspace bulan ini telah habis. Beli paket token di Toko atau tingkatkan paket.';
    }

    /** Bebankan pemakaian di atas kuota paket ke token tambahan. Idempoten per usage. */
    public static function consume(int $usageId): int
    {
        $db = db_connect();
        $u = $db->table('token_usage')->select('workspace_id, total_tokens, pack_tokens, status, source')->where('id', $usageId)->get()->getRowArray();
        if (! $u || $u['pack_tokens'] !== null || $u['status'] !== 'available' || ! $u['workspace_id']) {
            return 0;
        }
        if ($u['source'] === 'api' && Credit::mode() === 'credit') {
            $db->table('token_usage')->where('id', $usageId)->update(['pack_tokens' => 0]);

            return 0; // API dibayar dari saldo rupiah
        }
        $ws = (int) $u['workspace_id'];
        $limit = Entitlements::feature($ws, 'tokens')['limit'];
        if ($limit === null) {
            $db->table('token_usage')->where('id', $usageId)->update(['pack_tokens' => 0]);

            return 0;
        }
        $db->transStart();
        $db->query('SELECT id FROM workspaces WHERE id = ? FOR UPDATE', [$ws]);
        // klaim usage ini (mencegah dibebankan dua kali)
        $db->table('token_usage')->where('id', $usageId)->where('pack_tokens IS NULL')->update(['pack_tokens' => 0]);
        if (! $db->affectedRows()) {
            $db->transComplete();

            return 0;
        }
        // Kelebihan request ini di atas kuota paket, dihitung dari pemakaian bulan ini SEBELUM request ini (urut id).
        [, $start, $end] = Period::workspace($ws);
        $before = $db->table('token_usage')->selectSum('total_tokens', 't')
            ->where('workspace_id', $ws)->where('status', 'available')->where('id <', $usageId)
            ->where('created_at >=', $start)->where('created_at <', $end);
        if (Credit::mode() === 'credit') {
            $before->where('source !=', 'api');
        }
        $used = (int) ($before->get()->getRow()->t ?? 0);
        $charge = min((int) $u['total_tokens'], max(0, $used + (int) $u['total_tokens'] - $limit));
        if ($charge > 0) {
            $left = $charge;
            $grants = $db->query('SELECT id, tokens_left FROM token_grants WHERE workspace_id = ? AND tokens_left > 0 AND (expires_at IS NULL OR expires_at > ?) ORDER BY expires_at IS NULL, expires_at, id FOR UPDATE', [$ws, Util::now()])->getResultArray();
            foreach ($grants as $g) {
                $take = min($left, (int) $g['tokens_left']);
                $db->table('token_grants')->where('id', $g['id'])->set('tokens_left', 'tokens_left - ' . $take, false)->update();
                $left -= $take;
                if ($left <= 0) {
                    break;
                }
            }
            // pack_tokens = kelebihan request ini (bagian yang tak tertutup saldo tidak ditagih ke pembelian berikutnya)
            $db->table('token_usage')->where('id', $usageId)->update(['pack_tokens' => $charge]);
        }
        $db->transComplete();

        return $charge;
    }

    /** Tambahkan token hasil pembelian (idempoten per invoice). */
    public static function applyPurchase(array $inv, ?int $actorId): int
    {
        $db = db_connect();
        if ($db->table('token_grants')->where('invoice_id', $inv['id'])->countAllResults()) {
            return self::balance((int) $inv['workspace_id']);
        }
        $pack = $inv['token_pack_id'] ? $db->table('token_packs')->where('id', $inv['token_pack_id'])->get()->getRowArray() : null;
        $tokens = (int) ($inv['tokens'] ?: ($pack['tokens'] ?? 0));
        if ($tokens <= 0) {
            throw new ApiException('Invoice tidak berisi jumlah token.', 422);
        }
        $days = $pack && $pack['valid_days'] ? (int) $pack['valid_days'] : null;
        $db->table('token_grants')->insert([
            'workspace_id' => $inv['workspace_id'], 'kind' => 'purchase', 'pack_id' => $pack['id'] ?? null, 'invoice_id' => $inv['id'],
            'tokens' => $tokens, 'tokens_left' => $tokens, 'expires_at' => $days ? Util::now($days * 86400) : null,
            'actor_id' => $actorId, 'note' => ($pack['name'] ?? 'Paket token') . ' · ' . $inv['invoice_number'], 'created_at' => Util::now(),
        ]);

        return self::balance((int) $inv['workspace_id']);
    }

    /** Penyesuaian admin: positif = beri token (opsional masa berlaku), negatif = kurangi dari saldo aktif. */
    public static function adjust(int $workspaceId, int $tokens, string $note, ?int $actorId, ?int $validDays = null): int
    {
        $db = db_connect();
        $db->transStart();
        $db->query('SELECT id FROM workspaces WHERE id = ? FOR UPDATE', [$workspaceId]);
        if ($tokens > 0) {
            $db->table('token_grants')->insert([
                'workspace_id' => $workspaceId, 'kind' => 'adjustment', 'tokens' => $tokens, 'tokens_left' => $tokens,
                'expires_at' => $validDays ? Util::now($validDays * 86400) : null, 'actor_id' => $actorId, 'note' => $note, 'created_at' => Util::now(),
            ]);
        } else {
            $need = -$tokens;
            if ($need > self::balance($workspaceId)) {
                $db->transComplete();
                throw new ApiException('Saldo token tambahan workspace hanya ' . number_format(self::balance($workspaceId), 0, ',', '.') . '.', 422);
            }
            $grants = $db->query('SELECT id, tokens_left FROM token_grants WHERE workspace_id = ? AND tokens_left > 0 AND (expires_at IS NULL OR expires_at > ?) ORDER BY expires_at IS NULL, expires_at, id FOR UPDATE', [$workspaceId, Util::now()])->getResultArray();
            foreach ($grants as $g) {
                $take = min($need, (int) $g['tokens_left']);
                $db->table('token_grants')->where('id', $g['id'])->set('tokens_left', 'tokens_left - ' . $take, false)->update();
                $need -= $take;
                if ($need <= 0) {
                    break;
                }
            }
            $db->table('token_grants')->insert([
                'workspace_id' => $workspaceId, 'kind' => 'adjustment', 'tokens' => $tokens, 'tokens_left' => 0,
                'actor_id' => $actorId, 'note' => $note, 'created_at' => Util::now(),
            ]);
        }
        $db->transComplete();

        return self::balance($workspaceId);
    }

    /** Riwayat token tambahan workspace (terbaru dulu). */
    public static function history(int $workspaceId, int $limit = 20): array
    {
        $rows = db_connect()->table('token_grants g')->select('g.id, g.kind, g.tokens, g.tokens_left, g.expires_at, g.note, g.created_at, p.name AS pack')
            ->join('token_packs p', 'p.id = g.pack_id', 'left')->where('g.workspace_id', $workspaceId)->orderBy('g.id', 'DESC')->limit($limit)->get()->getResultArray();
        $now = Util::now();

        return array_map(static fn ($r) => [
            'kind' => $r['kind'], 'pack' => $r['pack'], 'note' => $r['note'], 'tokens' => (int) $r['tokens'], 'tokens_left' => (int) $r['tokens_left'],
            'expires_at' => $r['expires_at'], 'created_at' => $r['created_at'],
            'state' => (int) $r['tokens'] < 0 ? 'deduct' : ((int) $r['tokens_left'] <= 0 ? 'used' : ($r['expires_at'] !== null && $r['expires_at'] <= $now ? 'expired' : 'active')),
        ], $rows);
    }

    /** Tanggal kedaluwarsa terdekat dari saldo aktif. */
    public static function nextExpiry(int $workspaceId): ?array
    {
        $r = db_connect()->table('token_grants')->select('expires_at, SUM(tokens_left) AS t')->where('workspace_id', $workspaceId)->where('tokens_left >', 0)
            ->where('expires_at >', Util::now())->groupBy('expires_at')->orderBy('expires_at')->limit(1)->get()->getRowArray();

        return $r ? ['expires_at' => $r['expires_at'], 'tokens' => (int) $r['t']] : null;
    }

    public static function packView(array $p): array
    {
        return ['id' => (int) $p['id'], 'code' => $p['code'], 'name' => $p['name'], 'description' => $p['description'], 'tokens' => (int) $p['tokens'],
            'price_minor' => (int) $p['price_minor'], 'currency' => $p['currency'], 'valid_days' => $p['valid_days'] === null ? null : (int) $p['valid_days'],
            'highlight' => (bool) $p['highlight'], 'active' => (bool) $p['active'], 'sort_order' => (int) $p['sort_order']];
    }

    public static function packs(bool $all = false): array
    {
        $q = db_connect()->table('token_packs')->orderBy('sort_order')->orderBy('price_minor');
        if (! $all) {
            $q->where('active', 1);
        }

        return array_map([self::class, 'packView'], $q->get()->getResultArray());
    }
}
