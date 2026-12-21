<?php

namespace App\Libraries;

/**
 * PPN pada faktur/kwitansi. Harga yang dibayar pelanggan diperlakukan sudah termasuk PPN,
 * jadi PPN = total × tarif / (100 + tarif) dan DPP = total − PPN. Nilai dibekukan saat invoice lunas,
 * bersama salinan profil penagihan workspace, agar kwitansi lama tidak berubah bila pengaturan diganti.
 */
final class Tax
{
    public static function enabled(): bool
    {
        return (bool) Settings::get('billing.tax_enabled') && self::rate() > 0;
    }

    public static function rate(): int
    {
        return max(0, min(100, (int) Settings::get('billing.tax_rate')));
    }

    /** Pisahkan PPN dari total yang sudah termasuk pajak. */
    public static function split(int $total, int $rate): array
    {
        $tax = $rate > 0 ? (int) round($total * $rate / (100 + $rate)) : 0;

        return ['dpp' => $total - $tax, 'tax' => $tax];
    }

    /** Profil penagihan workspace (nama, NPWP, alamat, email untuk faktur). */
    public static function profile(int $workspaceId): array
    {
        $w = db_connect()->table('workspaces')->select('name, billing_name, billing_npwp, billing_address, billing_email')->where('id', $workspaceId)->get()->getRowArray() ?? [];

        return [
            'name' => (string) ($w['billing_name'] ?? '') ?: (string) ($w['name'] ?? ''),
            'npwp' => (string) ($w['billing_npwp'] ?? ''),
            'address' => (string) ($w['billing_address'] ?? ''),
            'email' => (string) ($w['billing_email'] ?? ''),
        ];
    }

    /** Normalisasi NPWP: 15 atau 16 digit (NIK/NPWP baru). Kosong diperbolehkan. */
    public static function normalizeNpwp(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }
        if (! in_array(strlen($digits), [15, 16], true)) {
            throw new ApiException('NPWP harus 15 atau 16 digit.', 422);
        }

        return $digits;
    }

    /** Bekukan PPN & profil pembeli pada invoice yang baru lunas. Idempoten. */
    public static function stamp(array $inv): void
    {
        if (! empty($inv['billing_snapshot'])) {
            return;
        }
        $rate = self::enabled() ? self::rate() : 0;
        $split = self::split((int) $inv['amount_minor'], $rate);
        db_connect()->table('invoices')->where('id', $inv['id'])->update([
            'tax_rate' => $rate ?: null,
            'tax_minor' => $rate ? $split['tax'] : null,
            'billing_snapshot' => json_encode(self::profile((int) $inv['workspace_id']), JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** Dipanggil setiap invoice berubah menjadi lunas (manual, DANA, Midtrans). Kegagalan tidak membatalkan pembayaran. */
    public static function afterPaid(array $inv): void
    {
        foreach ([[self::class, 'stamp'], [Referrals::class, 'reward']] as $fn) {
            try {
                $fn($inv);
            } catch (\Throwable $e) {
                log_message('warning', '[paid-hook] {f} gagal: {e}', ['f' => $fn[0] . '::' . $fn[1], 'e' => $e->getMessage()]);
            }
        }
    }
}
