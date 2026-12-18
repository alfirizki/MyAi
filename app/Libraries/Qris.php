<?php

namespace App\Libraries;

use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * QRIS (EMVCo Merchant-Presented QR) — dari QRIS statis (mis. QRIS DANA Bisnis/merchant)
 * dibuat QRIS dinamis dengan nominal tertentu, sehingga pelanggan tidak perlu mengetik jumlah.
 *
 * Format: rangkaian TLV "ID(2) + panjang(2) + nilai"; tag 63 = CRC16-CCITT (0xFFFF, poly 0x1021).
 */
final class Qris
{
    /** @return array<string,string> tag => nilai (urutan asli dipertahankan) */
    public static function parse(string $payload): array
    {
        $payload = trim($payload);
        $out = [];
        $i = 0;
        $len = strlen($payload);
        while ($i < $len) {
            if ($i + 4 > $len) {
                throw new ApiException('Data QRIS terpotong.', 422);
            }
            $tag = substr($payload, $i, 2);
            $size = substr($payload, $i + 2, 2);
            if (! ctype_digit($tag) || ! ctype_digit($size) || $i + 4 + (int) $size > $len) {
                throw new ApiException('Format QRIS tidak valid.', 422);
            }
            if (isset($out[$tag])) {
                throw new ApiException('Format QRIS tidak valid (tag ganda).', 422);
            }
            $out[$tag] = substr($payload, $i + 4, (int) $size);
            $i += 4 + (int) $size;
        }

        return $out;
    }

    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }

    /**
     * Validasi QRIS statis/dinamis: struktur TLV, CRC, mata uang IDR, negara ID, ada info merchant.
     * @return array{merchant:string, city:string, dynamic:bool, has_amount:bool}
     */
    public static function validate(string $payload): array
    {
        $payload = trim($payload);
        if (strlen($payload) < 60 || strlen($payload) > 1000 || ! preg_match('/^[\x20-\x7E]+$/', $payload)) {
            throw new ApiException('Data QRIS tidak valid.', 422);
        }
        $tags = self::parse($payload);
        if (($tags['00'] ?? '') !== '01') {
            throw new ApiException('Bukan kode QRIS (format EMV tidak dikenali).', 422);
        }
        if (! isset($tags['63']) || ! str_ends_with($payload, '6304' . $tags['63'])) {
            throw new ApiException('QRIS tidak memiliki checksum di akhir.', 422);
        }
        if (strtoupper($tags['63']) !== self::crc16(substr($payload, 0, -4))) {
            throw new ApiException('Checksum QRIS tidak cocok — pastikan data disalin lengkap.', 422);
        }
        $merchantInfo = false;
        foreach ($tags as $tag => $_) {
            $merchantInfo = $merchantInfo || ((int) $tag >= 26 && (int) $tag <= 51);
        }
        if (! $merchantInfo || ($tags['53'] ?? '') !== '360' || ($tags['58'] ?? '') !== 'ID') {
            throw new ApiException('QRIS harus untuk merchant Indonesia (IDR).', 422);
        }

        return ['merchant' => (string) ($tags['59'] ?? ''), 'city' => (string) ($tags['60'] ?? ''), 'dynamic' => ($tags['01'] ?? '') === '12', 'has_amount' => isset($tags['54'])];
    }

    /** QRIS dinamis dengan nominal (rupiah, bilangan bulat). */
    public static function withAmount(string $payload, int $amount): string
    {
        if ($amount < 1 || $amount > 99_999_999_999) {
            throw new ApiException('Nominal QRIS tidak valid.', 422);
        }
        self::validate($payload);
        $tags = self::parse($payload);
        unset($tags['63'], $tags['54']);
        $tags['01'] = '12'; // point of initiation: dinamis (sekali pakai)
        $tags['54'] = (string) $amount;
        // Tip/biaya layanan dari QR statis tidak dibawa.
        unset($tags['55'], $tags['56'], $tags['57']);
        ksort($tags, SORT_STRING);
        $body = '';
        foreach ($tags as $tag => $value) {
            $body .= $tag . str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT) . $value;
        }
        $body .= '6304';

        return $body . self::crc16($body);
    }

    /** Baca isi QR dari gambar (PNG/JPG) — dipakai admin saat mengunggah QRIS DANA. */
    public static function decodeImage(string $path): string
    {
        try {
            $options = new QROptions(['readerUseImagickIfAvailable' => false, 'readerGrayscale' => true, 'readerIncreaseContrast' => true]);
            $result = (new QRCode($options))->readFromFile($path);
        } catch (\Throwable) {
            throw new ApiException('QR tidak terbaca. Unggah gambar QRIS yang jelas (tanpa terpotong), atau tempel teks QRIS secara manual.', 422);
        }

        return trim((string) $result);
    }

    /** PNG QR (biner). */
    public static function png(string $payload, int $scale = 8): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class, 'outputBase64' => false, 'scale' => $scale, 'quietzoneSize' => 4,
            'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
        ]);

        return (string) (new QRCode($options))->render($payload);
    }
}
