# QRIS otomatis lewat API DANA

Dengan fitur ini setiap invoice mendapat **QRIS dinamis dari DANA Payment Gateway** dengan nominal pas.
Pelanggan membayar dari aplikasi apa saja yang mendukung QRIS (DANA, GoPay, OVO, ShopeePay, m-banking).
DANA lalu mengirim notifikasi ke server Anda, dan invoice **lunas otomatis**: paket aktif, token atau saldo masuk, dan kwitansi tersedia. Pelanggan tidak perlu mengunggah bukti bayar.

Transfer bank (mis. **BCA**) tetap bisa dipakai berdampingan. Untuk transfer, pelanggan mengunggah bukti dan admin mengonfirmasi di **Dashboard → Pembayaran**.

## 1. Daftar sebagai merchant API DANA

1. Daftar di **DANA Bisnis** (https://dashboard.dana.id) sebagai merchant badan usaha atau perorangan, lalu selesaikan verifikasi (KTP/NPWP/dokumen usaha).
2. Ajukan integrasi **Payment Gateway (SNAP API)** dengan metode **QRIS**. DANA memberi akses **Sandbox** terlebih dahulu.
3. Catat dari dashboard developer DANA:
   - **Client ID** (dipakai sebagai `X-PARTNER-ID`)
   - **Merchant ID**
   - **Shop ID / Store ID** (`externalStoreId`, wajib untuk QRIS)
   - **MCC** (Merchant Category Code), bila diberikan
   - **Kunci publik DANA** (DANA public key), untuk memverifikasi notifikasi
4. Setelah uji sandbox lolos (UAT), DANA memberi kredensial **Produksi**. Kredensial produksi berbeda dari sandbox, jadi ulangi langkah di bawah dengan nilai produksi.

## 2. Atur di aplikasi

Buka **Dashboard → Pengaturan sistem → QRIS otomatis (API DANA)**:

1. Aktifkan **QRIS otomatis lewat API DANA** dan pilih lingkungan **Sandbox** dulu.
2. Isi Merchant ID, Client ID, Store ID, dan MCC.
3. Klik **Buat pasangan kunci**. Kunci privat disimpan terenkripsi di server. Salin **kunci publik merchant** yang muncul, lalu unggah ke dashboard DANA (bagian kunci publik merchant / public key).
   - Bila DANA meminta Anda membuat kunci sendiri, tempel kunci privat PEM Anda di kolom *Kunci privat merchant*.
4. Tempel **Kunci publik DANA** dari dashboard DANA.
5. Salin **URL notifikasi** yang ditampilkan dan isi sebagai *Finish Notify URL* di dashboard DANA:
   `https://domain-anda/v1.0/debit/notify`
6. Klik **Simpan**, lalu **Uji koneksi DANA**. Hasil "Terhubung" berarti tanda tangan, Client ID, dan Merchant ID diterima DANA. Uji ini hanya mengecek status referensi yang tidak ada, jadi tidak membuat transaksi.
7. Di bagian **Pembayaran**, pastikan metode = **Manual**. Isi rekening BCA untuk transfer, satu baris per rekening:
   `BCA | 1234567890 | PT Nama Usaha`

## 3. Cara kerja

| Langkah | Yang terjadi |
|---|---|
| Pelanggan membuka invoice | Server membuat order QRIS ke DANA (`payment-host-to-host.htm`, `NETWORK_PAY_PG_QRIS`) dan menampilkan kode QR. QR dipakai ulang selama masih berlaku. |
| QR kedaluwarsa | Masa berlaku diatur di *Masa berlaku QRIS DANA* (bawaan 60 menit). Order lama dicek lalu dibatalkan, kemudian QR baru dibuat otomatis (`INV-...-2`, `-3`, dst.). |
| Pelanggan membayar | DANA mengirim **Finish Notify** ke `/v1.0/debit/notify`. Tanda tangan diverifikasi dengan kunci publik DANA, nominal dicocokkan, lalu invoice ditandai lunas. |
| Notifikasi tidak sampai | Halaman invoice mengecek status ke DANA tiap beberapa detik, dan cron `chatai:alert` (tiap 5 menit) mengecek semua invoice QRIS DANA yang masih terbuka. Bisa juga dijalankan manual: `php spark chatai:dana-check`. |
| Invoice dibatalkan | Order DANA ikut dibatalkan. |

Pembayaran yang masuk untuk invoice yang sudah dibatalkan, atau dengan nominal berbeda, **tidak** diproses otomatis. Kejadian itu dikirim ke kanal alert (webhook/email) agar admin bisa memeriksa dan mengembalikan dana.

Di **Dashboard → Pembayaran**, invoice yang lunas lewat DANA bermetode **QRIS DANA (otomatis)**. Riwayatnya tercatat di `payment_events` dengan provider `dana`.

## 4. Syarat server

- Situs harus bisa diakses publik lewat **HTTPS** agar notifikasi DANA sampai.
- Bila DANA meminta **IP whitelist**, daftarkan IP publik server Anda.
- `app.baseURL` di `.env` harus berisi domain publik yang benar. URL notifikasi dan URL kembali dibuat dari nilai ini.
- Firewall/WAF jangan memblokir `POST /v1.0/debit/notify`.

## 5. Uji coba

1. Sandbox: buat invoice kecil dari halaman Toko/Workspace, lalu bayar QR dengan simulator/akun uji DANA. Invoice harus berubah menjadi **Lunas** tanpa unggah bukti.
2. Produksi: ganti ke kredensial produksi, ulangi dengan nominal kecil (mis. paket token termurah atau top up minimum).
3. Periksa `writable/logs/` untuk baris berawalan `[dana]` bila ada masalah.

## Kode respons yang sering muncul

| Kode | Arti |
|---|---|
| `2005400` | Order QRIS berhasil dibuat |
| `2005500` | Cek status berhasil (`latestTransactionStatus` 00 lunas, 01 menunggu, 05 dibatalkan) |
| `401xx00` | Tanda tangan ditolak: kunci publik merchant belum diunggah/salah, atau Client ID salah |
| `404xx01` | Transaksi tidak ditemukan (normal pada **Uji koneksi DANA**) |
| `2005600` | Balasan server Anda untuk notifikasi yang berhasil diproses |
