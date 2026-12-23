<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Kuota token bulanan (bulan kalender WIB; kuota paket workspace mengikuti Period::workspace).
 * Reservasi memakai transaksi InnoDB + SELECT ... FOR UPDATE pada baris user
 * sehingga dua request paralel dari user yang sama tidak lolos bersamaan.
 * Kunci token_inflight punya expires_at; kunci kedaluwarsa (stale) direkonsiliasi
 * otomatis saat reservasi berikutnya, oleh admin, atau oleh `spark chatai:reconcile`.
 */
final class Quota
{
    public static function usedThisMonth(int $userId): array
    {
        [, $start, $end] = Util::monthRange();
        $row = db_connect()->table('token_usage')
            ->select("COUNT(*) AS requests, COALESCE(SUM(CASE WHEN status='available' THEN total_tokens END),0) AS used, SUM(status='unavailable') AS unavailable, SUM(status='pending') AS pending")
            ->where('user_id', $userId)->where('created_at >=', $start)->where('created_at <', $end)
            ->get()->getRowArray();

        return ['requests' => (int) $row['requests'], 'used' => (int) $row['used'], 'unavailable' => (int) $row['unavailable'], 'pending' => (int) $row['pending']];
    }

    /** Pemakaian token paket workspace pada periode kuota berjalan (bulan WIB, atau siklus Free sejak pemakaian pertama). */
    public static function workspaceUsedThisMonth(int $workspaceId): int
    {
        [, $start, $end] = Period::workspace($workspaceId);

        $q = db_connect()->table('token_usage')->selectSum('total_tokens', 't')
            ->where('workspace_id', $workspaceId)->where('status', 'available')
            ->where('created_at >=', $start)->where('created_at <', $end);
        if (Credit::mode() === 'credit') {
            $q->where('source !=', 'api'); // mode bayar per token: API dibayar dari saldo, tidak memakai kuota paket
        }

        return (int) ($q->get()->getRow()->t ?? 0);
    }

    /** Status kuota. Admin mendapat angka lengkap; user mendapat persentase. */
    public static function status(array $user, ?int $workspaceId = null): array
    {
        $ws = null;
        if ($workspaceId) {
            // Kuota token paket workspace + token tambahan: batas yang benar-benar berlaku bagi member.
            $ws = TokenWallet::plan($workspaceId) + ['wallet' => TokenWallet::balance($workspaceId)];
        }
        $usage = self::usedThisMonth((int) $user['id']);
        $limit = (int) ($user['monthly_token_limit'] ?? 0);
        $inflight = db_connect()->table('token_inflight')->where('user_id', $user['id'])->countAllResults() > 0;
        $full = [
            'month'                => Util::localMonth(),
            'timezone'             => 'Asia/Jakarta (WIB)',
            'monthly_token_limit'  => $limit ?: null,
            'used_tokens'          => $usage['used'],
            'requests'             => $usage['requests'],
            'unavailable_requests' => $usage['unavailable'],
            'remaining_tokens'     => $limit ? max(0, $limit - $usage['used']) : null,
            'blocked'              => $limit > 0 && $usage['used'] >= $limit,
            'in_flight'            => $inflight,
            'hard_total_guarantee' => false,
        ];
        if ($user['role'] === 'admin') {
            $full['monthly_token_limit'] = $limit;

            return $full + ($ws ? ['workspace' => $ws] : []);
        }
        if (! $limit) {
            return ['state' => 'unlimited', 'blocked' => false] + ($ws ? ['workspace' => $ws] : []);
        }

        return ['state' => 'available', 'percentage' => round(min(100, $usage['used'] / $limit * 100), 1), 'blocked' => $full['blocked']] + ($ws ? ['workspace' => $ws] : []);
    }

    /**
     * Reservasi sebelum memanggil provider. Mengembalikan usage_id.
     * @throws ApiException 409 bila ada permintaan lain berjalan, 429 bila kuota habis.
     */
    public static function reserve(array $user, int $workspaceId, int $providerId, int $modelId, ?int $conversationId, int $estimate): int
    {
        $db = db_connect();
        $ttl = config(ChatAI::class)->inflightTtlSeconds;
        $db->transException(true)->transStart();
        try {
            $db->query('SELECT id FROM users WHERE id = ? FOR UPDATE', [$user['id']]);
            $lock = $db->query('SELECT * FROM token_inflight WHERE user_id = ? FOR UPDATE', [$user['id']])->getRowArray();
            if ($lock) {
                if ($lock['expires_at'] > Util::now()) {
                    throw new ApiException('Permintaan sebelumnya masih diproses. Tunggu hingga selesai.', 409);
                }
                self::releaseStale($lock);
            }
            $limit = (int) ($user['monthly_token_limit'] ?? 0);
            $used = self::usedThisMonth((int) $user['id'])['used'];
            if ($limit > 0 && $used >= $limit) {
                throw new ApiException('Kuota token bulan ini telah habis. Hubungi admin untuk menambah batas.', 429);
            }
            if (! TokenWallet::canUse($workspaceId)) {
                throw new ApiException(TokenWallet::exhaustedMessage(), 402, ['code' => 'plan_tokens_exhausted', 'store' => true]);
            }
            Period::touch($workspaceId); // siklus kuota Free dimulai pada pemakaian pertama
            $db->table('token_usage')->insert([
                'user_id' => $user['id'], 'workspace_id' => $workspaceId, 'provider_id' => $providerId, 'model_id' => $modelId,
                'conversation_id' => $conversationId, 'status' => 'pending', 'reserved_tokens' => $estimate, 'created_at' => Util::now(),
            ]);
            $usageId = (int) $db->insertID();
            $db->table('token_inflight')->insert([
                'user_id' => $user['id'], 'usage_id' => $usageId, 'reserved_tokens' => $estimate,
                'expires_at' => Util::now($ttl), 'created_at' => Util::now(),
            ]);
            $db->transComplete();

            return $usageId;
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        } finally {
            $db->transException(false);
        }
    }

    /** Selesaikan reservasi dengan usage aktual dari provider (null = tidak tersedia). */
    public static function complete(int $usageId, ?array $usage, ?int $conversationId = null): void
    {
        $db = db_connect();
        $prompt = isset($usage['prompt_tokens']) ? (int) $usage['prompt_tokens'] : null;
        $completion = isset($usage['completion_tokens']) ? (int) $usage['completion_tokens'] : null;
        $total = isset($usage['total_tokens']) ? (int) $usage['total_tokens'] : ($prompt !== null && $completion !== null ? $prompt + $completion : null);
        $data = [
            'status' => $total === null ? 'unavailable' : 'available',
            'prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $total, 'completed_at' => Util::now(),
        ];
        if ($conversationId) {
            $data['conversation_id'] = $conversationId;
        }
        $db->table('token_usage')->where('id', $usageId)->update($data);
        $db->table('token_inflight')->where('usage_id', $usageId)->delete();
        if ($total !== null) {
            Credit::priceUsage($usageId); // biaya per token per model (untuk saldo API & laporan pendapatan)
            TokenWallet::consume($usageId); // pemakaian di atas kuota paket → token tambahan dari Toko
        }
    }

    /** Batalkan reservasi (provider gagal): usage dicatat unavailable tanpa token. */
    public static function cancel(int $usageId): void
    {
        $db = db_connect();
        $db->table('token_usage')->where('id', $usageId)->update(['status' => 'unavailable', 'completed_at' => Util::now()]);
        $db->table('token_inflight')->where('usage_id', $usageId)->delete();
    }

    private static function releaseStale(array $lock): void
    {
        $db = db_connect();
        $db->table('token_usage')->where('id', $lock['usage_id'])->where('status', 'pending')->update(['status' => 'unavailable', 'completed_at' => Util::now()]);
        $db->table('token_inflight')->where('user_id', $lock['user_id'])->delete();
    }

    public static function staleLocks(): array
    {
        return db_connect()->table('token_inflight i')
            ->select('i.user_id, u.email, i.usage_id, i.reserved_tokens, i.created_at, i.expires_at')
            ->join('users u', 'u.id = i.user_id')
            ->where('i.expires_at <', Util::now())->orderBy('i.expires_at')->get()->getResultArray();
    }

    public static function reconcileStale(): int
    {
        $count = 0;
        foreach (self::staleLocks() as $lock) {
            $db = db_connect();
            $db->transStart();
            $row = $db->query('SELECT * FROM token_inflight WHERE user_id = ? AND expires_at < ? FOR UPDATE', [$lock['user_id'], Util::now()])->getRowArray();
            if ($row) {
                self::releaseStale($row);
                $count++;
            }
            $db->transComplete();
        }

        return $count;
    }
}
