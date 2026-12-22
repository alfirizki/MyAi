<?php

namespace App\Libraries;

/**
 * Halaman legal publik (Syarat & Ketentuan, Kebijakan Privasi, Kebijakan Refund).
 * Teks diatur admin di Pengaturan sistem → Legal (format Markdown sederhana); kosong = teks bawaan.
 * Placeholder: {app}, {usaha}, {email}, {alamat}, {situs}.
 */
final class Legal
{
    public const DOCS = [
        'syarat'  => ['Syarat & Ketentuan', 'legal.terms'],
        'privasi' => ['Kebijakan Privasi', 'legal.privacy'],
        'refund'  => ['Kebijakan Refund', 'legal.refund'],
    ];

    public static function title(string $slug): ?string
    {
        return self::DOCS[$slug][0] ?? null;
    }

    /** Teks Markdown dokumen (sudah diisi placeholder). */
    public static function markdown(string $slug): string
    {
        $custom = trim((string) Settings::get(self::DOCS[$slug][1]));
        $text = $custom !== '' ? $custom : self::defaultText($slug);
        $business = trim((string) Settings::get('billing.business_name')) ?: Util::appName();

        return strtr($text, [
            '{app}' => Util::appName(), '{usaha}' => $business,
            '{email}' => trim((string) Settings::get('app.support_email')) ?: 'email dukungan yang tercantum di situs',
            '{alamat}' => trim((string) Settings::get('billing.business_address')) ?: '-',
            '{situs}' => rtrim(base_url(), '/'),
        ]);
    }

    public static function updatedAt(string $slug): ?string
    {
        $row = db_connect()->table('settings')->select('updated_at')->where('key', self::DOCS[$slug][1])->get()->getRowArray();

        return $row['updated_at'] ?? null;
    }

    /** Markdown sederhana → HTML aman: ## judul, ### subjudul, paragraf, daftar -/1., **tebal**, tautan https/mailto. */
    public static function html(string $md): string
    {
        $inline = static function (string $t): string {
            $t = esc($t);
            $t = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $t);
            $t = preg_replace_callback('/\[([^\]]+)\]\(((?:https:\/\/|mailto:|\/)[^\s)]+)\)/u', static fn ($m) => '<a href="' . $m[2] . '"' . (str_starts_with($m[2], 'https://') ? ' rel="noopener noreferrer" target="_blank"' : '') . '>' . $m[1] . '</a>', $t);

            return $t;
        };
        $out = [];
        $list = null;
        $para = [];
        $flushPara = static function () use (&$para, &$out, $inline): void {
            if ($para) {
                $out[] = '<p>' . $inline(implode(' ', $para)) . '</p>';
                $para = [];
            }
        };
        $closeList = static function () use (&$list, &$out): void {
            if ($list) {
                $out[] = '</' . $list . '>';
                $list = null;
            }
        };
        foreach (preg_split('/\R/', $md) as $line) {
            $line = rtrim($line);
            if ($line === '') {
                $flushPara();
                $closeList();
                continue;
            }
            if (preg_match('/^(#{1,3})\s+(.+)$/', $line, $m)) {
                $flushPara();
                $closeList();
                $lvl = min(3, strlen($m[1]) + 1);
                $out[] = "<h{$lvl}>" . $inline($m[2]) . "</h{$lvl}>";
                continue;
            }
            if (preg_match('/^\s*(?:([-*])|(\d+)\.)\s+(.+)$/', $line, $m)) {
                $flushPara();
                $tag = $m[1] !== '' ? 'ul' : 'ol';
                if ($list !== $tag) {
                    $closeList();
                    $out[] = '<' . $tag . '>';
                    $list = $tag;
                }
                $out[] = '<li>' . $inline($m[3]) . '</li>';
                continue;
            }
            $closeList();
            $para[] = trim($line);
        }
        $flushPara();
        $closeList();

        return implode("\n", $out);
    }

    public static function defaultText(string $slug): string
    {
        return match ($slug) {
            'syarat' => <<<'MD'
## 1. Tentang layanan
{app} ("Layanan") adalah layanan asisten kecerdasan buatan (AI) yang dioperasikan oleh {usaha} ("Kami"). Dengan membuat akun atau memakai Layanan, termasuk API, Anda menyetujui Syarat & Ketentuan ini.

## 2. Akun
- Anda wajib memberikan data yang benar dan menjaga kerahasiaan kata sandi serta API key.
- Satu akun hanya untuk satu orang. Aktivitas pada akun dan API key Anda menjadi tanggung jawab Anda.
- Pengguna di bawah 17 tahun harus mendapat izin orang tua atau wali.

## 3. Penggunaan yang dilarang
Anda tidak boleh memakai Layanan untuk:
- konten yang melanggar hukum Indonesia, termasuk pornografi anak, terorisme, perjudian, penipuan, dan ujaran kebencian;
- membuat malware, meretas sistem, atau mengirim spam;
- melanggar hak kekayaan intelektual atau privasi orang lain;
- menjual ulang akses tanpa izin tertulis, atau membebani sistem secara berlebihan (scraping, serangan).

Kami dapat menolak permintaan, menghapus konten, membatasi, atau menutup akun yang melanggar, tanpa pengembalian dana.

## 4. Jawaban AI
Jawaban dibuat otomatis oleh model AI dan bisa keliru, tidak lengkap, atau usang. Periksa kembali sebelum dipakai untuk keputusan penting (kesehatan, hukum, keuangan). Anda bertanggung jawab atas penggunaan hasil Layanan.

## 5. Konten Anda
Konten yang Anda kirim dan hasil yang dibuat tetap milik Anda. Anda memberi Kami izin terbatas untuk memproses konten tersebut agar Layanan berjalan, termasuk meneruskannya ke penyedia model AI. Pengolahan data dijelaskan di [Kebijakan Privasi](/privasi).

## 6. Paket, kuota, dan pembayaran
- Harga, kuota token, dan fitur setiap paket tercantum di situs dan dapat berubah dengan pemberitahuan.
- Pembayaran melalui QRIS atau transfer bank. Paket aktif setelah pembayaran terverifikasi.
- Paket token dan saldo API berlaku sesuai masa berlaku yang tertera dan tidak dapat diuangkan.
- Pengembalian dana diatur di [Kebijakan Refund](/refund).

## 7. Ketersediaan layanan
Kami berupaya menjaga Layanan tetap tersedia, tetapi tidak menjamin bebas gangguan. Status layanan dapat dilihat di [halaman status](/status). Pemeliharaan terjadwal diumumkan bila memungkinkan.

## 8. Batasan tanggung jawab
Sejauh diizinkan hukum, tanggung jawab Kami atas kerugian yang timbul dari Layanan dibatasi sebesar jumlah yang Anda bayarkan dalam 3 bulan terakhir.

## 9. Perubahan dan hukum yang berlaku
Kami dapat mengubah ketentuan ini. Perubahan penting diberitahukan lewat situs atau email. Ketentuan ini tunduk pada hukum Republik Indonesia.

## 10. Kontak
{usaha} · {alamat} · {email}
MD,
            'privasi' => <<<'MD'
## 1. Data yang kami kumpulkan
- **Data akun:** email, nama, kata sandi (disimpan dalam bentuk hash), dan data login Google bila Anda memakainya.
- **Konten:** pesan chat, lampiran, dan dokumen yang Anda buat.
- **Data transaksi:** invoice, metode pembayaran, bukti bayar, data penagihan (nama usaha, NPWP) bila Anda isi. Kami tidak menyimpan PIN atau data kartu.
- **Data teknis:** alamat IP, jenis perangkat/browser, log akses, dan pemakaian token untuk keamanan dan penagihan.

## 2. Penggunaan data
- Menjalankan Layanan: memproses pesan ke model AI, menyimpan riwayat, dan menghitung kuota.
- Memverifikasi pembayaran, membuat kwitansi/faktur, dan mengirim email layanan (pengingat, reset kata sandi).
- Keamanan: mencegah penyalahgunaan, spam, dan akses tidak sah. Prompt chat dan API diperiksa otomatis terhadap indikasi kejahatan siber; bila ada laporan atau indikasi pelanggaran, admin yang berwenang dapat meninjau isi percakapan terkait. Setiap peninjauan dicatat beserta alasannya, dan data dapat diserahkan kepada aparat penegak hukum bila diwajibkan oleh hukum.
- Kami **tidak menjual** data pribadi Anda.

## 3. Pihak ketiga
Data dibagikan hanya sebatas yang diperlukan kepada:
- penyedia model AI untuk memproses permintaan Anda;
- penyedia pembayaran (mis. DANA) untuk memproses transaksi;
- penyedia email, hosting, dan mesin pencari web (khusus kata kunci pencarian).

## 4. Penyimpanan dan keamanan
Data disimpan di server yang dilindungi enkripsi koneksi (HTTPS). Rahasia seperti API key disimpan terenkripsi. Percakapan disimpan sampai Anda menghapusnya atau akun ditutup. Untuk keperluan keamanan, salinan percakapan yang Anda hapus atau ubah disimpan terbatas paling lama 90 hari lalu dihapus otomatis, dan isi permintaan API disimpan sesuai masa simpan riwayat API. Log teknis dihapus berkala.

## 5. Hak Anda
Sesuai UU No. 27 Tahun 2022 tentang Pelindungan Data Pribadi, Anda berhak mengakses, memperbaiki, mengekspor, dan menghapus data Anda. Ekspor dan hapus akun tersedia di menu **Akun**. Untuk permintaan lain, hubungi {email}.

## 6. Cookie
Kami hanya memakai cookie yang diperlukan untuk login dan keamanan (CSRF), tanpa cookie iklan.

## 7. Perubahan kebijakan
Perubahan kebijakan ini diumumkan di halaman ini beserta tanggal pembaruannya.

## 8. Kontak
{usaha} · {alamat} · {email}
MD,
            default => <<<'MD'
## 1. Prinsip umum
Layanan {app} bersifat digital dan langsung dapat dipakai setelah pembayaran terverifikasi. Karena itu, pembayaran pada dasarnya **tidak dapat dikembalikan**, kecuali pada kondisi di bawah.

## 2. Kondisi yang dapat direfund
- **Pembayaran ganda:** Anda membayar invoice yang sama lebih dari sekali.
- **Salah nominal atau invoice:** dana masuk untuk invoice yang sudah dibatalkan atau kedaluwarsa.
- **Gangguan layanan:** Layanan tidak dapat dipakai lebih dari 72 jam berturut-turut karena kesalahan Kami.
- **Paket belum dipakai:** permintaan diajukan maksimal 3 × 24 jam setelah pembayaran, dan token atau saldo belum terpakai lebih dari 5%.

## 3. Yang tidak dapat direfund
- Token, saldo API, atau paket yang sudah dipakai sebagian besar atau sudah kedaluwarsa.
- Akun yang dibatasi atau ditutup karena melanggar [Syarat & Ketentuan](/syarat).
- Kode unik pada nominal transfer dan biaya transfer antarbank.

## 4. Cara mengajukan
1. Buka **Bantuan** di aplikasi dan buat tiket dengan kategori **Pembayaran / refund**, atau kirim email ke {email}.
2. Sertakan nomor invoice, tanggal bayar, dan alasan.
3. Kami menjawab dalam 2 hari kerja. Bila disetujui, dana dikembalikan ke rekening atau akun e-wallet pengirim dalam 7 hari kerja.

## 5. Akibat refund
Setelah refund diproses, paket kembali ke kondisi sebelum pembelian: token atau saldo yang dibeli ditarik, dan masa aktif paket disesuaikan.

## 6. Kontak
{usaha} · {alamat} · {email}
MD,
        };
    }
}
