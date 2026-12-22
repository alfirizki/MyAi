<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * Pembayaran manual: QRIS (dari QRIS statis DANA/merchant, dibuat dinamis per invoice)
 * dan transfer bank. Pelanggan mengunggah bukti bayar → admin memverifikasi → paket aktif.
 */
final class ManualPayment
{
    public const PROOF_MAX = 5 * 1024 * 1024;

    public static function proofDir(): string
    {
        return rtrim(WRITEPATH, '/') . '/payments';
    }

    public static function qrisPayload(): ?string
    {
        $payload = trim((string) Settings::get('billing.qris_payload'));
        if ($payload === '') {
            return null;
        }
        try {
            Qris::validate($payload);

            return $payload;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<array{bank:string, number:string, name:string}> */
    public static function banks(): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) Settings::get('billing.bank_accounts')) as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) >= 2 && $parts[0] !== '' && $parts[1] !== '') {
                $out[] = ['bank' => mb_substr($parts[0], 0, 40), 'number' => mb_substr($parts[1], 0, 40), 'name' => mb_substr($parts[2] ?? '', 0, 80)];
            }
            if (count($out) >= 6) {
                break;
            }
        }

        return $out;
    }

    public static function configured(): bool
    {
        return Settings::get('billing.gateway') === 'manual' && (self::qrisPayload() !== null || self::banks() !== [] || Dana::configured());
    }

    /** Invoice top up saldo API (QRIS/transfer). Saldo yang masuk = nominal dibayar, termasuk kode unik. */
    public static function createTopup(array $ws, int $amount, array $user): array
    {
        return self::createInvoice($ws, null, 0, $amount, $user, 'topup');
    }

    /** Invoice paket token dari Toko (QRIS/transfer). */
    public static function createTokenOrder(array $ws, array $pack, array $user, ?string $voucher = null): array
    {
        return self::createInvoice($ws, null, 0, (int) $pack['price_minor'], $user, 'tokens', $pack, $voucher);
    }

    /**
     * Buat (atau pakai ulang) invoice manual yang masih menunggu pembayaran.
     * $amount = harga sebelum diskon; voucher (opsional) dicek dan dikunci di dalam transaksi.
     */
    public static function createInvoice(array $ws, ?array $plan, int $months, int $amount, array $user, string $kind = 'subscription', ?array $pack = null, ?string $voucher = null): array
    {
        $db = db_connect();
        $db->transException(true)->transStart();
        try {
            $v = null;
            if ($voucher !== null && trim($voucher) !== '') {
                $v = Vouchers::find($voucher, true);
                if (! $v) {
                    throw new ApiException('Kode voucher tidak ditemukan atau tidak aktif.', 422, ['field' => 'voucher']);
                }
            }
            $existing = $db->table('invoices')->where(['workspace_id' => $ws['id'], 'kind' => $kind, 'plan_id' => $plan['id'] ?? null, 'token_pack_id' => $pack['id'] ?? null, 'months' => $months, 'status' => 'open', 'gateway' => 'manual', 'voucher_id' => $v['id'] ?? null])
                ->where('proof_uploaded_at IS NULL')->where('due_at >', Util::now(3600))->orderBy('id', 'DESC')->get()->getRowArray();
            if ($existing && (int) $existing['amount_minor'] - (int) $existing['unique_code'] + (int) $existing['discount_minor'] === $amount) {
                $db->transComplete();

                return $existing;
            }
            $discount = 0;
            if ($v) {
                $discount = Vouchers::quote($v, $ws, $kind, $amount)['discount'];
            }
            $total = $amount - $discount;
            $code = 0;
            if (Settings::get('billing.unique_code')) {
                // Kode unik 1–999 agar mutasi rekening/QRIS mudah dicocokkan; hindari bentrok dengan invoice terbuka lain.
                $taken = array_map('intval', array_column($db->table('invoices')->select('amount_minor')->where(['status' => 'open', 'gateway' => 'manual'])->get()->getResultArray(), 'amount_minor'));
                for ($try = 0; $try < 50; $try++) {
                    $code = random_int(1, 999);
                    if (! in_array($total + $code, $taken, true)) {
                        break;
                    }
                }
            }
            $hours = max(1, min(168, (int) Settings::get('billing.payment_hours')));
            $number = 'INV-' . gmdate('ymd') . '-' . strtoupper(Util::token(3));
            $db->table('invoices')->insert([
                'workspace_id' => $ws['id'], 'plan_id' => $plan['id'] ?? null, 'kind' => $kind, 'credit_micros' => $kind === 'topup' ? ($amount + $code) * Credit::MICRO : null,
                'token_pack_id' => $pack['id'] ?? null, 'tokens' => $pack ? (int) $pack['tokens'] : null,
                'voucher_id' => $v['id'] ?? null, 'discount_minor' => $discount ?: null,
                'invoice_number' => $number, 'amount_minor' => $total + $code, 'currency' => 'IDR',
                'status' => 'open', 'gateway' => 'manual', 'months' => $months, 'unique_code' => $code ?: null,
                'due_at' => Util::now($hours * 3600), 'created_at' => Util::now(), 'created_by' => $user['id'],
            ]);
            $id = $db->insertID();
            $db->transComplete();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        } finally {
            $db->transException(false);
        }

        return $db->table('invoices')->where('id', $id)->get()->getRowArray();
    }

    /** Tampilan invoice untuk pelanggan. */
    public static function view(array $inv): array
    {
        $plan = db_connect()->table('plans')->select('code, name')->where('id', $inv['plan_id'])->get()->getRowArray();
        $qris = self::qrisPayload();
        $state = match (true) {
            $inv['status'] === 'paid' => 'paid',
            $inv['status'] !== 'open' => 'closed',
            $inv['proof_uploaded_at'] !== null => 'review',
            default => 'awaiting_payment',
        };

        return [
            'invoice_number' => $inv['invoice_number'], 'status' => $inv['status'], 'state' => $state, 'gateway' => $inv['gateway'],
            'kind' => $inv['kind'] ?? 'subscription', 'credit_micros' => isset($inv['credit_micros']) ? (int) $inv['credit_micros'] : null,
            'tokens' => isset($inv['tokens']) ? (int) $inv['tokens'] : null,
            'pack' => ! empty($inv['token_pack_id']) ? db_connect()->table('token_packs')->select('code, name, valid_days')->where('id', $inv['token_pack_id'])->get()->getRowArray() : null,
            'discount_minor' => (int) ($inv['discount_minor'] ?? 0), 'subtotal_minor' => self::subtotal($inv),
            'voucher' => ! empty($inv['voucher_id']) ? db_connect()->table('vouchers')->select('code')->where('id', $inv['voucher_id'])->get()->getRowArray()['code'] ?? null : null,
            'amount_minor' => (int) $inv['amount_minor'], 'unique_code' => (int) ($inv['unique_code'] ?? 0), 'currency' => $inv['currency'],
            'months' => (int) $inv['months'], 'plan' => $plan, 'due_at' => $inv['due_at'], 'paid_at' => $inv['paid_at'], 'created_at' => $inv['created_at'],
            'proof_uploaded_at' => $inv['proof_uploaded_at'], 'pay_method' => $inv['pay_method'], 'review_note' => $inv['review_note'],
            'qris' => DanaPayment::eligible($inv) ? ['merchant' => 'QRIS DANA', 'auto' => true, 'valid_until' => $inv['dana_valid_until'] ?? null]
                : ($qris ? ['merchant' => Qris::validate($qris)['merchant'], 'auto' => false] : null),
            'banks' => self::banks(), 'instructions' => (string) Settings::get('billing.manual_instructions'),
        ];
    }

    /** Harga sebelum diskon dan kode unik. */
    public static function subtotal(array $inv): int
    {
        return (int) $inv['amount_minor'] - (int) ($inv['unique_code'] ?? 0) + (int) ($inv['discount_minor'] ?? 0);
    }

    /**
     * Simpan bukti bayar: gambar di-encode ulang (buang metadata/payload tersembunyi), PDF dicek tanda tangannya.
     * @return array{stored:string, mime:string}
     */
    public static function storeProof(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new ApiException('Unggahan gagal: ' . $file->getErrorString(), 422);
        }
        if ($file->getSize() < 100 || $file->getSize() > self::PROOF_MAX) {
            throw new ApiException('Ukuran bukti bayar maksimal 5 MB.', 422);
        }
        $tmp = $file->getTempName();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        $dir = self::proofDir();
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $info = @getimagesize($tmp);
            if (! $info || $info[0] * $info[1] > 40_000_000) {
                throw new ApiException('Gambar bukti bayar tidak valid.', 422);
            }
            $img = @imagecreatefromstring((string) file_get_contents($tmp));
            if (! $img) {
                throw new ApiException('Gambar bukti bayar tidak dapat dibaca.', 422);
            }
            $max = 2000;
            $w = imagesx($img);
            $h = imagesy($img);
            if (max($w, $h) > $max) {
                $ratio = $max / max($w, $h);
                $img = imagescale($img, (int) round($w * $ratio), (int) round($h * $ratio)) ?: $img;
            }
            $stored = Util::token(20) . '.jpg';
            $canvas = imagecreatetruecolor(imagesx($img), imagesy($img));
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
            imagejpeg($canvas, $dir . '/' . $stored, 85);

            return ['stored' => $stored, 'mime' => 'image/jpeg'];
        }
        if ($mime === 'application/pdf') {
            $head = (string) file_get_contents($tmp, false, null, 0, 5);
            if ($head !== '%PDF-') {
                throw new ApiException('PDF bukti bayar tidak valid.', 422);
            }
            $stored = Util::token(20) . '.pdf';
            if (! copy($tmp, $dir . '/' . $stored)) {
                throw new ApiException('Gagal menyimpan bukti bayar.', 500);
            }

            return ['stored' => $stored, 'mime' => 'application/pdf'];
        }
        throw new ApiException('Bukti bayar harus gambar (JPG/PNG/WEBP) atau PDF.', 422);
    }

    public static function deleteProof(?string $stored): void
    {
        if ($stored) {
            @unlink(self::proofDir() . '/' . basename($stored));
        }
    }

    /** Admin mengonfirmasi pembayaran: invoice lunas, paket aktif, tercatat di payment_events & audit. */
    public static function confirm(array $inv, array $admin, string $note): array
    {
        return self::markPaid($inv, (int) $admin['id'], 'manual', $inv['invoice_number'], 'manual.confirmed', $inv['pay_method'], $note);
    }

    /**
     * Tandai invoice lunas (atomik, sekali saja): aktifkan paket / tambah token / saldo, catat payment_events,
     * audit, dan email pelanggan. Dipakai konfirmasi admin dan pembayaran otomatis (DANA).
     * @throws ApiException 409 bila invoice sudah diproses.
     */
    public static function markPaid(array $inv, ?int $actorId, string $provider, string $eventId, string $eventType, ?string $method, string $note = '', array $payload = []): array
    {
        $db = db_connect();
        $db->transStart();
        $data = ['status' => 'paid', 'paid_at' => Util::now(), 'review_note' => $note ?: null];
        if ($actorId) {
            $data += ['reviewed_by' => $actorId, 'reviewed_at' => Util::now()];
        }
        if ($method) {
            $data['pay_method'] = $method;
        }
        $updated = $db->table('invoices')->where(['id' => $inv['id'], 'status' => 'open'])->update($data);
        if (! $updated || ! $db->affectedRows()) {
            $db->transComplete();
            throw new ApiException('Invoice sudah diproses.', 409);
        }
        $inv['pay_method'] = $method ?? $inv['pay_method'];
        $kind = $inv['kind'] ?? 'subscription';
        $period = match ($kind) {
            'topup'  => ['balance_micros' => Credit::applyTopup($inv, $actorId)],
            'tokens' => ['tokens_balance' => TokenWallet::applyPurchase($inv, $actorId)],
            default  => Billing::activate((int) $inv['workspace_id'], (int) $inv['plan_id'], (int) $inv['months']),
        };
        $db->table('payment_events')->insert([
            'provider' => $provider, 'event_id' => $eventId, 'event_type' => $eventType, 'status' => 'processed',
            'payload' => json_encode(['invoice' => $inv['invoice_number'], 'amount' => (int) $inv['amount_minor'], 'method' => $inv['pay_method'], 'by' => $actorId, 'note' => $note] + $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'received_at' => Util::now(),
        ]);
        $db->transComplete();
        Tax::afterPaid($inv);
        Webhooks::dispatch((int) $inv['workspace_id'], 'invoice.paid', ['invoice' => $inv['invoice_number'], 'kind' => $kind, 'amount' => (int) $inv['amount_minor'],
            'currency' => 'IDR', 'method' => $inv['pay_method'], 'paid_at' => Util::now()]);
        if ($kind === 'subscription') {
            $planCode = db_connect()->table('plans')->select('code')->where('id', $inv['plan_id'])->get()->getRow()->code ?? null;
            Webhooks::dispatch((int) $inv['workspace_id'], 'subscription.updated', ['plan' => $planCode, 'status' => 'active', 'current_period_end' => $period['current_period_end'] ?? null]);
        }
        if (! empty($inv['created_by'])) {
            Notify::user((int) $inv['created_by'], 'payment_paid', 'Pembayaran ' . $inv['invoice_number'] . ' diterima', 'Rp ' . number_format((int) $inv['amount_minor'], 0, ',', '.') . ' telah kami terima. Terima kasih!', '/?view=workspace');
        }
        Audit::log($actorId, $provider === 'manual' ? 'billing.manual_confirm' : 'billing.' . $provider . '_paid', 'workspace', (int) $inv['workspace_id'],
            ['invoice' => $inv['invoice_number'], 'amount' => (int) $inv['amount_minor']]);
        self::notifyCustomer($inv, 'payment_received', ['invoice' => $inv['invoice_number'], 'amount' => 'Rp ' . number_format((int) $inv['amount_minor'], 0, ',', '.'),
            'detail' => match ($kind) {
                'topup'  => 'Saldo API workspace Anda sekarang ' . Credit::format((int) $period['balance_micros']) . '.',
                'tokens' => number_format((int) $inv['tokens'], 0, ',', '.') . ' token sudah ditambahkan. Saldo token tambahan workspace Anda sekarang ' . number_format((int) $period['tokens_balance'], 0, ',', '.') . ' token.',
                default  => 'Paket Anda aktif hingga ' . $period['current_period_end'] . ' UTC.',
            }]);

        return $period;
    }

    /** Admin menolak bukti bayar: invoice tetap terbuka agar pelanggan dapat mengunggah ulang. */
    public static function reject(array $inv, array $admin, string $reason): void
    {
        db_connect()->table('invoices')->where('id', $inv['id'])->update([
            'proof_stored' => null, 'proof_mime' => null, 'proof_uploaded_at' => null, 'review_note' => $reason,
            'reviewed_by' => $admin['id'], 'reviewed_at' => Util::now(), 'due_at' => max((string) $inv['due_at'], Util::now(86400)),
        ]);
        self::deleteProof($inv['proof_stored']);
        Audit::log((int) $admin['id'], 'billing.manual_reject', 'workspace', (int) $inv['workspace_id'], ['invoice' => $inv['invoice_number'], 'reason' => $reason]);
        self::notifyCustomer($inv, 'payment_rejected', ['invoice' => $inv['invoice_number'], 'reason' => $reason]);
        if (! empty($inv['created_by'])) {
            Notify::user((int) $inv['created_by'], 'payment_rejected', 'Bukti bayar ' . $inv['invoice_number'] . ' ditolak', 'Alasan: ' . $reason . '. Unggah ulang bukti yang benar.', '/?view=workspace');
        }
    }

    private static function notifyCustomer(array $inv, string $template, array $vars): void
    {
        if (! Mailer::configured() || ! $inv['created_by']) {
            return;
        }
        $email = db_connect()->table('users')->select('email')->where('id', $inv['created_by'])->get()->getRowArray()['email'] ?? null;
        if ($email) {
            EmailTemplates::send($email, $template, $vars);
        }
    }
}
