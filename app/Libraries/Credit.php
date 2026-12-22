<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Harga per token per model dan saldo prabayar workspace (layanan API).
 *
 * Satuan: micro-rupiah (1 Rp = 1.000.000 µRp). Harga model = Rupiah per 1 juta token,
 * sehingga biaya µRp = jumlah token × harga (tanpa pembagian, tanpa galat pembulatan).
 *
 * Alur mode "credit" (saldo prabayar):
 *   reserve  → hold(): saldo dipotong sebesar perkiraan biaya maksimum (atomik: UPDATE … WHERE saldo >= hold),
 *   selesai  → settle(): biaya aktual dihitung dari usage provider, selisih hold dikembalikan,
 *   gagal    → release(): seluruh hold dikembalikan.
 * Dengan hold di depan, request paralel tidak dapat membuat saldo minus (kecuali usage aktual melebihi perkiraan).
 */
final class Credit
{
    public const MICRO = 1_000_000;

    public static function mode(): string
    {
        return Settings::get('api.billing_mode') === 'credit' ? 'credit' : 'quota';
    }

    public static function priced(array $model): bool
    {
        if (($model['kind'] ?? 'chat') === 'image') {
            return (float) ($model['price_request'] ?? 0) > 0;
        }

        return (float) ($model['price_input'] ?? 0) > 0 || (float) ($model['price_output'] ?? 0) > 0;
    }

    /** Biaya jual (dan modal) dalam µRp. @return array{sell:int, upstream:?int} */
    public static function cost(array $model, int $promptTokens, int $completionTokens): array
    {
        $sell = (int) round($promptTokens * (float) ($model['price_input'] ?? 0) + $completionTokens * (float) ($model['price_output'] ?? 0));
        $hasCost = $model['cost_input'] !== null || $model['cost_output'] !== null;
        $upstream = $hasCost ? (int) round($promptTokens * (float) ($model['cost_input'] ?? 0) + $completionTokens * (float) ($model['cost_output'] ?? 0)) : null;

        return ['sell' => $sell, 'upstream' => $upstream];
    }

    /** Hitung & simpan biaya untuk satu baris token_usage (dipanggil setelah usage aktual tercatat). */
    public static function priceUsage(int $usageId): void
    {
        $db = db_connect();
        $row = $db->table('token_usage')->select('model_id, prompt_tokens, completion_tokens, status')->where('id', $usageId)->get()->getRowArray();
        if (! $row || $row['status'] !== 'available' || ! $row['model_id']) {
            return;
        }
        $model = $db->table('models')->select('price_input, price_output, cost_input, cost_output')->where('id', $row['model_id'])->get()->getRowArray();
        if (! $model) {
            return;
        }
        $c = self::cost($model, (int) $row['prompt_tokens'], (int) $row['completion_tokens']);
        $db->table('token_usage')->where('id', $usageId)->update(['cost_micros' => $c['sell'], 'upstream_cost_micros' => $c['upstream']]);
    }

    public static function balance(int $workspaceId): int
    {
        return (int) (db_connect()->table('workspaces')->select('credit_micros')->where('id', $workspaceId)->get()->getRow()->credit_micros ?? 0);
    }

    /** Pesan saldo (dipanggil di dalam transaksi reservasi). */
    public static function hold(int $workspaceId, int $usageId, int $micros): void
    {
        $db = db_connect();
        if ($micros > 0) {
            $db->query('UPDATE workspaces SET credit_micros = credit_micros - ? WHERE id = ? AND credit_micros >= ?', [$micros, $workspaceId, $micros]);
            if ($db->affectedRows() !== 1) {
                $balance = self::balance($workspaceId);
                throw new ApiException('Saldo API tidak cukup (saldo ' . self::format($balance) . ', perkiraan biaya maksimum ' . self::format($micros)
                    . '). Isi ulang saldo atau kecilkan max_tokens.', 429, ['code' => 'insufficient_balance']);
            }
        }
        $db->table('token_usage')->where('id', $usageId)->update(['hold_micros' => $micros, 'charged' => 1]);
    }

    /** Selesaikan: kembalikan selisih hold − biaya aktual (biaya dihitung oleh priceUsage). */
    public static function settle(int $usageId): void
    {
        $db = db_connect();
        $db->transStart();
        $row = $db->query('SELECT workspace_id, hold_micros, cost_micros, charged FROM token_usage WHERE id = ? FOR UPDATE', [$usageId])->getRowArray();
        if ($row && (int) $row['charged'] === 1) {
            $refund = (int) $row['hold_micros'] - (int) ($row['cost_micros'] ?? 0);
            if ($refund !== 0) {
                $db->query('UPDATE workspaces SET credit_micros = credit_micros + ? WHERE id = ?', [$refund, $row['workspace_id']]);
            }
            $db->table('token_usage')->where('id', $usageId)->update(['charged' => 2]);
        }
        $db->transComplete();
        if ($row && (int) $row['charged'] === 1) {
            Webhooks::creditLow((int) $row['workspace_id'], self::balance((int) $row['workspace_id']));
        }
    }

    /** Batalkan: seluruh hold dikembalikan, biaya 0. */
    public static function release(int $usageId): void
    {
        $db = db_connect();
        $db->transStart();
        $row = $db->query('SELECT workspace_id, hold_micros, charged FROM token_usage WHERE id = ? FOR UPDATE', [$usageId])->getRowArray();
        if ($row && (int) $row['charged'] === 1) {
            if ((int) $row['hold_micros'] > 0) {
                $db->query('UPDATE workspaces SET credit_micros = credit_micros + ? WHERE id = ?', [(int) $row['hold_micros'], $row['workspace_id']]);
            }
            $db->table('token_usage')->where('id', $usageId)->update(['charged' => 2, 'cost_micros' => 0]);
        }
        $db->transComplete();
    }

    /** Request API macet melewati TTL: tandai gagal dan kembalikan hold-nya. @return int jumlah baris */
    public static function releaseStale(?int $userId = null): int
    {
        $db = db_connect();
        $ttl = config(ChatAI::class)->inflightTtlSeconds;
        $b = $db->table('token_usage')->select('id')->where(['source' => 'api', 'status' => 'pending'])->where('created_at <', Util::now(-$ttl));
        if ($userId) {
            $b->where('user_id', $userId);
        }
        $ids = array_map('intval', array_column($b->get()->getResultArray(), 'id'));
        foreach ($ids as $id) {
            $db->table('token_usage')->where(['id' => $id, 'status' => 'pending'])->update(['status' => 'unavailable', 'completed_at' => Util::now()]);
            self::release($id);
        }

        return count($ids);
    }

    /** Tambah/kurangi saldo dengan jejak di credit_ledger. @return int saldo baru */
    public static function add(int $workspaceId, int $micros, string $kind, ?string $note = null, ?int $actorId = null, ?int $invoiceId = null): int
    {
        $db = db_connect();
        $db->transException(true)->transStart();
        try {
            $db->query('SELECT id FROM workspaces WHERE id = ? FOR UPDATE', [$workspaceId]);
            $db->query('UPDATE workspaces SET credit_micros = credit_micros + ? WHERE id = ?', [$micros, $workspaceId]);
            $balance = self::balance($workspaceId);
            $db->table('credit_ledger')->insert([
                'workspace_id' => $workspaceId, 'amount_micros' => $micros, 'balance_after' => $balance, 'kind' => $kind,
                'invoice_id' => $invoiceId, 'actor_id' => $actorId, 'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'created_at' => Util::now(),
            ]);
            $db->transComplete();

            return $balance;
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        } finally {
            $db->transException(false);
        }
    }

    /** Invoice top-up lunas → saldo bertambah (idempoten lewat UNIQUE credit_ledger.invoice_id). */
    public static function applyTopup(array $inv, ?int $actorId): int
    {
        if (db_connect()->table('credit_ledger')->where('invoice_id', $inv['id'])->countAllResults()) {
            return self::balance((int) $inv['workspace_id']);
        }
        $micros = (int) ($inv['credit_micros'] ?: (int) $inv['amount_minor'] * self::MICRO);

        return self::add((int) $inv['workspace_id'], $micros, 'topup', 'Top up ' . $inv['invoice_number'], $actorId, (int) $inv['id']);
    }

    public static function format(int $micros): string
    {
        $rp = $micros / self::MICRO;
        $decimals = abs($rp) < 100 && fmod(abs($rp), 1.0) > 0 ? 2 : 0;

        return ($rp < 0 ? '-' : '') . 'Rp ' . number_format(abs($rp), $decimals, ',', '.');
    }

    /** Pemakaian & biaya API bulan berjalan untuk workspace. */
    public static function monthSummary(int $workspaceId): array
    {
        [, $start, $end] = Util::monthRange();
        $r = db_connect()->table('token_usage')->select("COUNT(*) AS requests, COALESCE(SUM(total_tokens),0) AS tokens, COALESCE(SUM(cost_micros),0) AS cost")
            ->where(['workspace_id' => $workspaceId, 'source' => 'api', 'status' => 'available'])->where('created_at >=', $start)->where('created_at <', $end)->get()->getRowArray();

        return ['requests' => (int) $r['requests'], 'tokens' => (int) $r['tokens'], 'cost_micros' => (int) $r['cost']];
    }

    public static function priceView(array $m): array
    {
        return ['input_per_million' => $m['price_input'] === null ? null : (float) $m['price_input'],
            'output_per_million' => $m['price_output'] === null ? null : (float) $m['price_output'], 'currency' => 'IDR'];
    }
}
