<?php

namespace App\Libraries;

/**
 * Alur pembayaran invoice lewat QRIS DANA (otomatis): buat/pakai ulang kode QR per invoice,
 * cek status ke DANA (polling + cron), terima Finish Notify, lalu tandai lunas lewat ManualPayment::markPaid.
 *
 * partnerReferenceNo = "<invoice_number>-<n>" (n = percobaan ke-n, karena QR bisa kedaluwarsa dan dibuat ulang).
 */
final class DanaPayment
{
    /** Jeda minimum antar cek status ke DANA untuk satu invoice (detik). */
    public const CHECK_EVERY = 8;

    /** Invoice yang boleh dibayar dengan QRIS DANA. */
    public static function eligible(array $inv): bool
    {
        return Dana::configured() && $inv['gateway'] === 'manual' && $inv['status'] === 'open' && strtotime($inv['due_at'] . ' UTC') > time();
    }

    /** Nomor invoice dari partnerReferenceNo ("INV-...-2" → "INV-..."). */
    public static function invoiceNumberFromRef(string $ref): ?string
    {
        return preg_match('/^(INV-[A-Z0-9-]+)-(\d{1,3})$/', $ref, $m) ? $m[1] : null;
    }

    /**
     * Kode QR (string EMV) yang masih berlaku untuk invoice; dibuat ke DANA bila belum ada/kedaluwarsa.
     * QR lama dicek dulu (mungkin sudah dibayar) lalu dibatalkan sebelum membuat yang baru.
     * Mengembalikan null bila invoice ternyata sudah lunas.
     */
    public static function qr(array $inv): ?string
    {
        $db = db_connect();
        if (! empty($inv['dana_qr']) && strtotime((string) $inv['dana_valid_until'] . ' UTC') > time() + 60) {
            return (string) $inv['dana_qr'];
        }
        $attempt = 1;
        if (! empty($inv['dana_partner_ref'])) {
            $old = (string) $inv['dana_partner_ref'];
            try {
                $q = Dana::query($old, $inv['dana_reference_no'] ?: null);
                if ($q['state'] === 'paid') {
                    self::paid($inv, $old, $q['raw'], 'poll');

                    return null;
                }
                if ($q['state'] === 'pending') {
                    Dana::cancel($old, $inv['dana_reference_no'] ?: null);
                }
            } catch (\Throwable $e) {
                log_message('warning', '[dana] cek/batal QR lama {ref} gagal: {e}', ['ref' => $old, 'e' => $e->getMessage()]);
            }
            $attempt = (int) substr($old, strrpos($old, '-') + 1) + 1;
        }
        if ($attempt > 999) {
            throw new ApiException('QRIS untuk invoice ini sudah terlalu sering dibuat ulang. Buat invoice baru.', 409);
        }
        $ref = $inv['invoice_number'] . '-' . $attempt;
        $title = match ($inv['kind'] ?? 'subscription') {
            'topup'  => 'Top up saldo API',
            'tokens' => 'Paket token',
            default  => 'Langganan paket',
        } . ' ' . $inv['invoice_number'];
        $res = Dana::createQris($inv, $ref, $title);
        $db->table('invoices')->where(['id' => $inv['id'], 'status' => 'open'])->update([
            'dana_partner_ref' => $ref, 'dana_reference_no' => $res['reference_no'] ?: null,
            'dana_qr' => $res['qr'], 'dana_valid_until' => $res['valid_until'], 'dana_checked_at' => Util::now(),
        ]);

        return $res['qr'];
    }

    /**
     * Cek status ke DANA bila invoice punya order DANA terbuka (dibatasi CHECK_EVERY detik kecuali $force).
     * Mengembalikan invoice terbaru dari database.
     */
    public static function sync(array $inv, bool $force = false): array
    {
        if ($inv['status'] !== 'open' || empty($inv['dana_partner_ref']) || ! Dana::configured()) {
            return $inv;
        }
        if (! $force && $inv['dana_checked_at'] && strtotime($inv['dana_checked_at'] . ' UTC') > time() - self::CHECK_EVERY) {
            return $inv;
        }
        $db = db_connect();
        $db->table('invoices')->where('id', $inv['id'])->update(['dana_checked_at' => Util::now()]);
        try {
            $q = Dana::query((string) $inv['dana_partner_ref'], $inv['dana_reference_no'] ?: null);
            if ($q['state'] === 'paid') {
                self::paid($inv, (string) $inv['dana_partner_ref'], $q['raw'], 'poll');
            } elseif (in_array($q['state'], ['closed', 'not_found'], true)) {
                $db->table('invoices')->where('id', $inv['id'])->update(['dana_qr' => null, 'dana_valid_until' => null]);
            }
        } catch (\Throwable $e) {
            log_message('warning', '[dana] cek status {ref} gagal: {e}', ['ref' => $inv['dana_partner_ref'], 'e' => $e->getMessage()]);
        }

        return $db->table('invoices')->where('id', $inv['id'])->get()->getRowArray();
    }

    /**
     * Terapkan Finish Notify dari DANA (body sudah diverifikasi tanda tangannya).
     * @return string status pemrosesan: processed | duplicate | closed | ignored
     * @throws ApiException bila data tidak cocok (invoice tidak ada, nominal beda).
     */
    public static function notify(array $body): string
    {
        $ref = (string) ($body['originalPartnerReferenceNo'] ?? '');
        $number = self::invoiceNumberFromRef($ref);
        $inv = $number ? db_connect()->table('invoices')->where('invoice_number', $number)->get()->getRowArray() : null;
        if (! $inv) {
            throw new ApiException('Invoice untuk referensi DANA ini tidak ditemukan.', 404);
        }
        if (($body['merchantId'] ?? null) !== null && (string) $body['merchantId'] !== (string) Settings::get('billing.dana_merchant_id')) {
            throw new ApiException('Merchant ID tidak cocok.', 422);
        }
        $state = Dana::state((string) ($body['latestTransactionStatus'] ?? ''));
        if ($state === 'paid') {
            return self::paid($inv, $ref, $body, 'notify');
        }
        if ($state === 'closed' && $inv['dana_partner_ref'] === $ref) {
            db_connect()->table('invoices')->where('id', $inv['id'])->update(['dana_qr' => null, 'dana_valid_until' => null]);

            return 'closed';
        }

        return 'ignored';
    }

    /** Pembayaran DANA sukses untuk $ref: cocokkan nominal lalu tandai lunas (idempoten). */
    private static function paid(array $inv, string $ref, array $raw, string $source): string
    {
        $value = $raw['amount']['value'] ?? $raw['transAmount']['value'] ?? null;
        if ($value !== null && (int) round((float) $value) !== (int) $inv['amount_minor']) {
            self::alert('DANA: nominal ' . $value . ' untuk ' . $ref . ' tidak sama dengan invoice (Rp ' . $inv['amount_minor'] . '). Periksa manual.');
            throw new ApiException('Nominal pembayaran tidak sama dengan invoice.', 422);
        }
        if ($inv['status'] !== 'open') {
            if ($inv['status'] !== 'paid' || ($inv['pay_method'] ?? '') !== 'qris_dana') {
                // Uang masuk untuk invoice yang sudah ditutup / dibayar dengan cara lain: perlu tindakan admin (refund/kredit).
                self::alert('DANA: pembayaran ' . $ref . ' masuk untuk invoice berstatus ' . $inv['status'] . '. Periksa dan proses manual.');
            }

            return 'duplicate';
        }
        try {
            ManualPayment::markPaid($inv, null, 'dana', $ref, 'dana.' . $source, 'qris_dana', 'QRIS DANA otomatis',
                ['dana_reference_no' => $raw['originalReferenceNo'] ?? $inv['dana_reference_no'] ?? null]);
        } catch (ApiException $e) {
            if ($e->getCode() === 409) {
                return 'duplicate';
            }
            throw $e;
        }
        db_connect()->table('invoices')->where('id', $inv['id'])->update(['dana_qr' => null]);

        return 'processed';
    }

    /** Batalkan order DANA (invoice dibatalkan pelanggan). Gagal tidak menghentikan proses. */
    public static function cancelFor(array $inv): void
    {
        if (empty($inv['dana_partner_ref']) || ! Dana::configured()) {
            return;
        }
        try {
            Dana::cancel((string) $inv['dana_partner_ref'], $inv['dana_reference_no'] ?: null);
        } catch (\Throwable $e) {
            log_message('warning', '[dana] batal order {ref} gagal: {e}', ['ref' => $inv['dana_partner_ref'], 'e' => $e->getMessage()]);
        }
    }

    /** Cron: cek invoice terbuka yang punya order DANA (mis. bila notifikasi DANA tidak sampai). */
    public static function sweep(int $limit = 50): int
    {
        if (! Dana::configured()) {
            return 0;
        }
        $rows = db_connect()->table('invoices')->where('status', 'open')->where('dana_partner_ref IS NOT NULL')
            ->where('created_at >', Util::now(-8 * 86400))->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray();
        $paid = 0;
        foreach ($rows as $inv) {
            if (self::sync($inv, true)['status'] === 'paid') {
                $paid++;
            }
        }

        return $paid;
    }

    private static function alert(string $message): void
    {
        log_message('warning', '[dana] ' . $message);
        Alerts::info($message);
    }
}
