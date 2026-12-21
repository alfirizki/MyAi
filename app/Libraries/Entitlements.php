<?php

namespace App\Libraries;

/**
 * Penegakan paket (plan enforcement) per workspace.
 * Fitur: tokens, chat, attachments, attachment_bytes, ocr, generated_documents, members, conversation_share.
 */
final class Entitlements
{
    private static array $cache = [];

    /** Kosongkan cache per-request (dipakai tes otomatis). */
    public static function flush(): void
    {
        self::$cache = [];
    }

    public static function subscription(int $workspaceId): ?array
    {
        return db_connect()->table('subscriptions s')
            ->select('s.*, p.code AS plan_code, p.name AS plan_name')
            ->join('plans p', 'p.id = s.plan_id')
            ->where('s.workspace_id', $workspaceId)->get()->getRowArray() ?: null;
    }

    /** @return array{enabled:bool, limit:?int, period:string} */
    public static function feature(int $workspaceId, string $key): array
    {
        $cacheKey = $workspaceId . ':' . $key;
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }
        $sub = self::subscription($workspaceId);
        if (! $sub) {
            // Tanpa langganan: perlakukan seperti paket free.
            $planId = db_connect()->table('plans')->select('id')->where('code', 'free')->get()->getRow()->id ?? null;
        } elseif (in_array($sub['status'], ['canceled', 'expired'], true)) {
            $planId = db_connect()->table('plans')->select('id')->where('code', 'free')->get()->getRow()->id ?? null;
        } else {
            $planId = $sub['plan_id'];
        }
        $row = $planId ? db_connect()->table('plan_features')->where(['plan_id' => $planId, 'feature_key' => $key])->get()->getRowArray() : null;
        $result = $row
            ? ['enabled' => (bool) $row['enabled'], 'limit' => $row['quota_limit'] === null ? null : (int) $row['quota_limit'], 'period' => $row['quota_period']]
            : ['enabled' => true, 'limit' => null, 'period' => 'month'];

        return self::$cache[$cacheKey] = $result;
    }

    /** Lempar 402/403 bila fitur tidak tersedia atau kuota paket habis. */
    public static function assert(int $workspaceId, string $key, int $used = 0, int $adding = 1, string $label = 'Fitur ini'): void
    {
        $f = self::feature($workspaceId, $key);
        if (! $f['enabled']) {
            throw new ApiException($label . ' tidak tersedia pada paket workspace Anda.', 403, ['feature' => $key]);
        }
        if ($f['limit'] !== null && $used + $adding > $f['limit']) {
            throw new ApiException('Batas paket untuk ' . strtolower($label) . ' telah tercapai (' . $f['limit'] . ($f['period'] === 'month' ? '/bulan' : '') . ').', 402, ['feature' => $key]);
        }
    }
}
