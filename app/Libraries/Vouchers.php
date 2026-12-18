<?php

namespace App\Libraries;

/**
 * Voucher diskon untuk Toko: persen atau nominal, dengan batas waktu (mulai/berakhir) dan batas penggunaan
 * (total dan per workspace). Diskon dihitung saat invoice dibuat lalu disimpan di invoice (voucher_id, discount_minor).
 *
 * Satu pemakaian = invoice lunas, atau invoice yang masih menunggu pembayaran (belum lewat batas waktu / sedang
 * diverifikasi). Invoice yang batal/kedaluwarsa otomatis mengembalikan kuota voucher.
 */
final class Vouchers
{
    /** Total bayar minimum setelah diskon (QRIS/transfer butuh nominal > 0). */
    public const MIN_TOTAL = 1000;

    public const KINDS = ['subscription' => 'paket langganan', 'tokens' => 'paket token'];

    public static function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }

    public static function find(string $code, bool $lock = false): ?array
    {
        $code = self::normalize($code);
        if (! preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/', $code)) {
            return null;
        }
        $db = db_connect();
        $row = $lock
            ? $db->query('SELECT * FROM vouchers WHERE code = ? FOR UPDATE', [$code])->getRowArray()
            : $db->table('vouchers')->where('code', $code)->get()->getRowArray();

        return $row ?: null;
    }

    /** Jumlah pemakaian voucher (lunas + menunggu bayar yang masih berlaku), opsional untuk satu workspace. */
    public static function usage(int $voucherId, ?int $workspaceId = null): int
    {
        $b = db_connect()->table('invoices')->where('voucher_id', $voucherId)
            ->groupStart()
                ->where('status', 'paid')
                ->orGroupStart()->where('status', 'open')->groupStart()->where('due_at >', Util::now())->orWhere('proof_uploaded_at IS NOT NULL')->groupEnd()->groupEnd()
            ->groupEnd();
        if ($workspaceId !== null) {
            $b->where('workspace_id', $workspaceId);
        }

        return $b->countAllResults();
    }

    public static function discountFor(array $v, int $amount): int
    {
        $d = $v['type'] === 'percent' ? intdiv($amount * min(100, (int) $v['value']), 100) : (int) $v['value'];
        if ($v['type'] === 'percent' && $v['max_discount'] !== null && (int) $v['max_discount'] > 0) {
            $d = min($d, (int) $v['max_discount']);
        }

        return max(0, min($d, $amount - self::MIN_TOTAL));
    }

    /** Cek yang tidak bergantung pada barang: aktif, masa berlaku, dan batas pemakaian. */
    public static function precheck(?array $v, array $ws): void
    {
        if (! $v || ! (int) $v['active']) {
            throw new ApiException('Kode voucher tidak ditemukan atau tidak aktif.', 422, ['field' => 'voucher']);
        }
        $now = time();
        if ($v['starts_at'] && strtotime($v['starts_at'] . ' UTC') > $now) {
            throw new ApiException('Voucher ' . $v['code'] . ' baru berlaku mulai ' . self::fmtDate($v['starts_at']) . '.', 422, ['field' => 'voucher']);
        }
        if ($v['ends_at'] && strtotime($v['ends_at'] . ' UTC') <= $now) {
            throw new ApiException('Voucher ' . $v['code'] . ' sudah berakhir pada ' . self::fmtDate($v['ends_at']) . '.', 422, ['field' => 'voucher']);
        }
        if ($v['max_uses'] !== null && self::usage((int) $v['id']) >= (int) $v['max_uses']) {
            throw new ApiException('Kuota voucher ' . $v['code'] . ' sudah habis.', 422, ['field' => 'voucher']);
        }
        if ($v['max_per_workspace'] !== null && self::usage((int) $v['id'], (int) $ws['id']) >= (int) $v['max_per_workspace']) {
            throw new ApiException('Voucher ' . $v['code'] . ' sudah dipakai workspace ini (maksimal ' . (int) $v['max_per_workspace'] . '× per workspace).', 422, ['field' => 'voucher']);
        }
    }

    /**
     * Cek voucher untuk pembelian. Melempar 422 dengan alasan yang jelas bila tidak dapat dipakai.
     * Panggil di dalam transaksi dengan voucher yang dikunci (find(..., true)) agar batas pemakaian tidak terlampaui.
     * @return array{voucher: array, discount: int, total: int}
     */
    public static function quote(?array $v, array $ws, string $kind, int $amount): array
    {
        self::precheck($v, $ws);
        if (! isset(self::KINDS[$kind])) {
            throw new ApiException('Voucher tidak berlaku untuk top up saldo.', 422, ['field' => 'voucher']);
        }
        if ($v['applies_to'] !== 'all' && $v['applies_to'] !== $kind) {
            throw new ApiException('Voucher ' . $v['code'] . ' hanya berlaku untuk ' . self::KINDS[$v['applies_to']] . '.', 422, ['field' => 'voucher']);
        }
        if ($amount < (int) $v['min_amount']) {
            throw new ApiException('Voucher ' . $v['code'] . ' berlaku untuk pembelian minimal ' . self::rp((int) $v['min_amount']) . '.', 422, ['field' => 'voucher']);
        }
        $discount = self::discountFor($v, $amount);
        if ($discount <= 0) {
            throw new ApiException('Voucher ' . $v['code'] . ' tidak memberi potongan untuk pembelian ini.', 422, ['field' => 'voucher']);
        }

        return ['voucher' => $v, 'discount' => $discount, 'total' => $amount - $discount];
    }

    /**
     * Jalankan $fn(total, quote|null) di dalam transaksi dengan voucher terkunci (untuk checkout gateway).
     */
    public static function withQuote(string $code, array $ws, string $kind, int $amount, callable $fn): mixed
    {
        $db = db_connect();
        $db->transException(true)->transStart();
        try {
            $q = trim($code) === '' ? null : self::quote(self::find($code, true), $ws, $kind, $amount);
            $out = $fn($q ? $q['total'] : $amount, $q);
            $db->transComplete();

            return $out;
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        } finally {
            $db->transException(false);
        }
    }

    /** Info voucher untuk pelanggan (tanpa statistik). */
    public static function publicView(array $v): array
    {
        return [
            'code' => $v['code'], 'description' => $v['description'], 'type' => $v['type'], 'value' => (int) $v['value'],
            'max_discount' => $v['max_discount'] === null ? null : (int) $v['max_discount'], 'min_amount' => (int) $v['min_amount'],
            'applies_to' => $v['applies_to'], 'ends_at' => $v['ends_at'], 'label' => self::label($v),
        ];
    }

    public static function adminView(array $v): array
    {
        $now = Util::now();
        $state = match (true) {
            ! (int) $v['active'] => 'inactive',
            $v['ends_at'] && $v['ends_at'] <= $now => 'ended',
            $v['starts_at'] && $v['starts_at'] > $now => 'scheduled',
            $v['max_uses'] !== null && (int) $v['used'] >= (int) $v['max_uses'] => 'exhausted',
            default => 'active',
        };

        return self::publicView($v) + [
            'id' => (int) $v['id'], 'starts_at' => $v['starts_at'], 'max_uses' => $v['max_uses'] === null ? null : (int) $v['max_uses'],
            'max_per_workspace' => $v['max_per_workspace'] === null ? null : (int) $v['max_per_workspace'], 'active' => (bool) $v['active'],
            'used' => (int) $v['used'], 'paid' => (int) $v['paid'], 'discount_total' => (int) $v['discount_total'], 'state' => $state, 'created_at' => $v['created_at'],
        ];
    }

    /** Semua voucher beserta statistik pemakaian (admin). */
    public static function all(): array
    {
        $db = db_connect();
        $rows = $db->table('vouchers')->orderBy('id', 'DESC')->get()->getResultArray();
        $stats = [];
        foreach ($db->table('invoices')->select("voucher_id, SUM(status = 'paid') AS paid, SUM(CASE WHEN status = 'paid' THEN discount_minor ELSE 0 END) AS discount_total", false)
            ->where('voucher_id IS NOT NULL')->groupBy('voucher_id')->get()->getResultArray() as $s) {
            $stats[(int) $s['voucher_id']] = $s;
        }
        $out = [];
        foreach ($rows as $v) {
            $v['used'] = self::usage((int) $v['id']);
            $v['paid'] = (int) ($stats[(int) $v['id']]['paid'] ?? 0);
            $v['discount_total'] = (int) ($stats[(int) $v['id']]['discount_total'] ?? 0);
            $out[] = self::adminView($v);
        }

        return $out;
    }

    public static function label(array $v): string
    {
        $base = $v['type'] === 'percent' ? 'Diskon ' . (int) $v['value'] . '%' : 'Potongan ' . self::rp((int) $v['value']);
        if ($v['type'] === 'percent' && $v['max_discount'] !== null && (int) $v['max_discount'] > 0) {
            $base .= ' (maks. ' . self::rp((int) $v['max_discount']) . ')';
        }

        return $base . ($v['applies_to'] !== 'all' ? ' · ' . self::KINDS[$v['applies_to']] : '');
    }

    public static function rp(int $n): string
    {
        return 'Rp ' . number_format($n, 0, ',', '.');
    }

    private static function fmtDate(string $utc): string
    {
        return gmdate('d-m-Y H:i', strtotime($utc . ' UTC')) . ' UTC';
    }
}
