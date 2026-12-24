# Upgrade dari versi sebelumnya

Panduan ini untuk instalasi yang sudah berjalan (mis. `myai.appsonline.my.id`). Data lama tetap aman: semua perubahan database bersifat **tambahan** (tabel dan kolom baru).

## 1. Backup dulu

```bash
cd /var/www/chatai
php spark chatai:backup
```

Simpan juga salinan `.env`, terutama `encryption.key`.

## 2. Timpa file aplikasi

Ekstrak zip baru di atas folder lama. Zip tidak berisi `.env`, `vendor/`, maupun data di `writable/` (hanya file penjaga `index.html`), jadi konfigurasi, lampiran, dan backup Anda tidak tertimpa.

```bash
composer install --no-dev --optimize-autoloader
```

## 3. Migrasi database

```bash
php spark migrate --all
php spark db:seed ChatAISeeder
```

Isi migrasi baru:

- `000008`: tabel `settings`, `rate_limits`, `api_metrics`, `skills`; kolom skill/sumber di pesan, jenis dokumen, dan data checkout di invoice.
- `000009`: 7 skill bawaan beserta fitur paket `image_generation` dan `web_research`.
- `000011`: kolom `google_sub` dan `password_set` di `users` untuk login Google.
- `000012`: kolom `keywords` di `skills` (kata kunci pemilihan skill otomatis; diisi nilai bawaan untuk 7 skill).
- `000013`: layanan API: tabel `api_keys`, kolom `api_key_id` & `source` di `token_usage`, dan fitur paket `api_access` (free nonaktif, pro 20.000 request/bulan, business tanpa batas — ubah di Billing).
- `000014`: harga per token: kolom harga jual/modal di `models`, biaya per request di `token_usage`, `workspaces.credit_micros` (saldo), `invoices.kind` (`subscription`/`topup`), dan tabel `credit_ledger`. Mode penagihan bawaan tetap **Kuota paket**, jadi tidak ada perubahan perilaku sampai admin memilih **Bayar per token**.
- `000015`: Toko: tabel `token_packs` (3 paket token bawaan), `token_grants` (saldo token per workspace + masa berlaku), `invoices.kind` bertambah `tokens` beserta kolom `token_pack_id`/`tokens`, dan `token_usage.pack_tokens`. Tanpa pembelian, perilaku kuota tidak berubah.
- `000016`: tabel `vouchers` dan `reminders_sent`, kolom `invoices.voucher_id` & `discount_minor`. Seeder kini juga mengisi fitur paket `api_access` (sebelumnya hanya lewat migrasi 000013).
- `000017`: fitur paket `model_choice` (**Pilih model AI**): Free nonaktif, Pro & Business aktif. Setelah update, anggota workspace Free memakai model otomatis pilihan admin. Ubah per paket di Dashboard → Billing.
- `000018`: kolom QRIS DANA di `invoices` (`dana_partner_ref`, `dana_reference_no`, `dana_qr`, `dana_valid_until`, `dana_checked_at`). Tidak mengubah perilaku sampai QRIS otomatis DANA diaktifkan.
- `000019`: layanan pelanggan: kolom `kind`, `price_request`, `cost_request` di `models` (semua model lama otomatis `chat`), tabel `support_tickets`, `support_messages`, `referral_rewards`, `moderation_events`, kolom refund & PPN di `invoices`, profil penagihan di `workspaces`, serta `referral_code`/`referred_by` di `users`. Tanpa pengaturan baru, perilaku lama tetap sama (referral dan PPN nonaktif; moderasi bawaan aktif).
- `000024` (1.24.0): kolom personalisasi di `users` (`ai_about`, `ai_style`, `memory_enabled`) dan peran staf baru (`support`, `finance`, `moderator`); tabel `user_memories`, `prompt_templates`, `projects`, `project_files`, `knowledge_chunks` (FULLTEXT), `announcements`, `announcement_reads`, `notifications`, `email_templates`, `webhooks`, `webhook_deliveries`; `conversations.project_id`; fitur paket `storage_mb`, `file_retention_days`, `projects`, `webhooks`.
- `000026` (1.26.0): kolom `extract_status`, `extract_ocr`, `extract_started_at` di `attachments` untuk OCR latar belakang. Lampiran lama otomatis `done`.
- `000027` (1.27.0): memperbarui instruksi bawaan skill Presentasi, hanya bila admin belum mengubahnya.
- `000025` (1.25.0): profil pengguna (`gender`, `country`, `province(_code)`, `city(_code)`, `avatar`, `profile_completed_at`, `verify_required`) dan `workspaces.free_cycle_start`.
- `000010`: umpan balik jawaban, opsi model (dapat dipilih pengguna, urutan cadangan), dan kolom pembayaran manual di invoice (kode unik, bukti bayar, verifikasi).

Seeder aman dijalankan ulang: ia hanya melengkapi data yang belum ada.

Catatan versi 1.11.0:

- File `public/manifest.webmanifest` dihapus; manifest kini dibuat oleh route `/manifest.webmanifest` dari nama aplikasi. Bila web server Anda punya aturan khusus untuk file itu, hapus aturannya (file lama yang tertinggal di `public/` boleh dihapus, karena file statis didahulukan oleh web server).
- Nama aplikasi dan slogan diatur di **Pengaturan sistem → Aplikasi**. Kosong = memakai `appName` di `app/Config/ChatAI.php` seperti sebelumnya.
- Paket tanpa **Akses API** kini juga tidak bisa membuat API key pada mode bayar per token.

Catatan versi 1.12.0: tidak ada migrasi. Pengaturan riset lama tetap berlaku (kunci Brave lama di "API key Tavily" tetap dipakai bila mesin utama Brave). Atur mesin cadangan, mis. Wikipedia, di **Pengaturan sistem → Riset web**, lalu klik **Uji pencarian**.

Catatan versi 1.13.0: jalankan `php spark migrate --all` (migrasi `000018`). Untuk QRIS otomatis, ikuti [`docs/DANA.md`](docs/DANA.md); tanpa itu alur QRIS statis & transfer bank tetap sama. Cron `chatai:alert` (tiap 5 menit) kini juga mengecek status invoice QRIS DANA, jadi tidak perlu cron baru. Pastikan `POST /v1.0/debit/notify` tidak diblokir firewall/WAF.

Catatan versi 1.14.0: jalankan `php spark migrate --all` (migrasi `000019`). Halaman `/syarat`, `/privasi`, `/refund`, dan `/status` langsung aktif; tinjau teks legalnya. Model embedding/gambar dari provider perlu diubah jenisnya di **Dashboard → Model** dan dicentang **Dapat dipilih** agar muncul di API. Opsional: Turnstile, referral, dan PPN di Pengaturan sistem (README → *Layanan pelanggan*). Bila memakai Cloudflare Turnstile, CSP otomatis mengizinkan `challenges.cloudflare.com`.

Catatan versi 1.34.0: tanpa migrasi. Mesin dokumen JSON aktif otomatis (Pengaturan sistem → AI & Riset web → Pembuatan dokumen). Membuat dokumen kini memakai lebih banyak token: batas jawaban 12.000 dan 1–2 permintaan perbaikan bila ada masalah. Pakai model yang kuat untuk skill Office/Presentasi.

Catatan versi 1.33.0: tanpa migrasi. Lampirkan file Excel lalu minta "tambahkan sheet resume/rekap per …"; sheet baru berumus ditambahkan ke file asli. File Excel berisi rumus ke workbook lain kini tetap terbaca.

Catatan versi 1.32.1: tanpa migrasi. SearXNG otomatis memakai engine cadangan bila engine bawaan server gagal.

Catatan versi 1.32.0: migrasi `000029` memperbarui instruksi skill Riset (hanya bila belum diubah admin). Mode Riset mendalam aktif otomatis; atur di tab AI & Riset web. Jalankan `php spark chatai:upgrade`.

Catatan versi 1.31.1: tanpa migrasi. Pertanyaan tentang orang, lembaga, atau tempat tertentu ("siapa itu …", nama bergelar, profil) kini otomatis dicarikan di web.

Catatan versi 1.31.0: tanpa migrasi. Pengaturan sistem kini memakai tab dan kolom pencarian. Pencarian web memakai kueri yang disusun AI dan membaca 3 halaman teratas; keduanya bisa diatur di tab AI & Riset web.

Catatan versi 1.30.2: migrasi `000028` mengosongkan engine SearXNG lama (`google,bing,duckduckgo`) agar memakai engine bawaan instance. Jalankan `php spark chatai:upgrade`.

Catatan versi 1.30.1: tanpa migrasi. Kueri pencarian web dibersihkan menjadi kata kunci, hasil yang tidak nyambung dibuang, dan Wikipedia dipakai sebagai cadangan terakhir.

Catatan versi 1.30.0: tanpa migrasi. Pertanyaan yang butuh info terkini otomatis memakai pencarian web. Bila memakai SearXNG, pastikan format JSON aktif. Lihat bagian "Pemecahan masalah" di `docs/SEARXNG.md`.

Catatan versi 1.29.0: tanpa migrasi. Pengguna bisa meminta perpaduan warna dokumen langsung di pesannya, misalnya "pakai warna biru dongker dan kuning" atau kode hex brand.

Catatan versi 1.28.0: tanpa migrasi. Warna dan gaya tampilan PPT kini dipilih otomatis sesuai topik. Bisa diatur manual dengan baris `Tema:` dan `Gaya:`.

Catatan versi 1.27.0: ada migrasi kecil (`000027`), dijalankan otomatis. Pembuat PPT kini menghasilkan deck bergaya laporan: kartu KPI sorotan, grafik dengan tabel atau KPI di sampingnya, plan vs actual, tabel dengan selisih tersorot, proses, piramida, corong, siklus, rekomendasi bernomor, dan sumber data di kaki slide. Tidak ada langkah manual.

Catatan versi 1.26.0: **ada migrasi** (`000026`), dijalankan otomatis oleh updater atau auto-upgrade. Upload gambar dan PDF hasil scan kini langsung selesai, karena OCR dikerjakan proses latar belakang (`php spark chatai:extract`). Bila pesan dikirim sebelum OCR selesai, server menunggu teksnya siap. Butuh `proc_open` dan PHP CLI. Bila tidak tersedia, atau `.env` berisi `chatai.backgroundExtract = false`, OCR dikerjakan langsung seperti sebelumnya. Cron `chatai:reconcile` menyelesaikan OCR yang tertinggal.

Catatan versi 1.25.1: mulai versi ini **langkah pasca-update berjalan otomatis**. Lewat Dashboard → Pembaruan, updater menjalankan migrasi, seeder, dan bersihkan cache. Setelah update manual (`git pull`/salin zip), request web pertama menjalankannya sendiri (bila ada migrasi baru, database di-backup dulu ke `writable/backups`). Bisa juga dijalankan langsung: `php spark chatai:upgrade`. Pastikan user web server boleh menulis ke `writable/upgrade/`. Untuk mematikan versi otomatis, set `chatai.autoUpgrade = false` di `.env`.

Catatan versi 1.25.0: **ada migrasi** (`php spark migrate --all`, migrasi `000025`): kolom profil, foto, dan `verify_required` di `users` serta `workspaces.free_cycle_start` (diisi otomatis dari pemakaian token pertama tiap workspace). Hal yang berubah bagi pelanggan:
- Pengguna non-admin yang sudah ada **wajib melengkapi profil** (jenis kelamin, negara, provinsi, kab/kota) saat membuka aplikasi berikutnya; akses API key yang sudah dibuat tetap jalan.
- **Pendaftaran manual baru wajib verifikasi email** sebelum bisa masuk, *hanya bila layanan email sudah dikonfigurasi* (Dashboard → Pengaturan sistem → Email, lalu kirim email uji). Tanpa layanan email, pendaftaran tetap langsung masuk seperti sebelumnya. Matikan lewat `auth.require_email_verification` bila tidak diinginkan. Akun lama tidak terkunci.
- **Periode kuota pindah ke WIB**: bulan berjalan dihitung dari tanggal 1 pukul 00.00 WIB (sebelumnya 07.00 WIB/00.00 UTC). Workspace **Free** kini memakai siklus 1 bulan sejak pemakaian pertama, jadi tanggal resetnya bisa berbeda per workspace.
- Foto profil disimpan di `writable/uploads/users/u{ID}/profile/`; ikut backup bila Anda mem-backup folder itu.
Tidak ada dependensi atau cron baru.

Catatan versi 1.24.0: **ada migrasi** (`php spark migrate --all`, migrasi `000024`). Tidak ada dependensi baru dan cron tidak perlu diubah: `chatai:reconcile` (tiap menit) kini juga mengirim webhook pelanggan dan email pengumuman, `chatai:retention` (harian) menghapus file yang melewati masa simpan paket. **Tinjau kuota di Dashboard → Billing** sebelum update bila pelanggan lama sudah menyimpan banyak file: Free 200 MB / 90 hari, Pro 5 GB / 365 hari, Business tanpa batas. File lama yang melewati masa simpan akan terhapus pada jalankan `chatai:retention` berikutnya; naikkan atau kosongkan `file_retention_days` dulu bila tidak diinginkan. `Permissions-Policy` kini mengizinkan mikrofon untuk situs sendiri (input suara); bila Nginx/Cloudflare menimpa header ini, tambahkan `microphone=(self)`. Bila Kebijakan Privasi memakai teks sendiri, sebutkan memori AI, basis pengetahuan proyek, dan cookie.

Catatan versi 1.23.0: satu migrasi kecil (`php spark migrate`) yang memperbarui prompt bawaan skill Presentasi bila belum diubah admin. Bila Anda pernah mengubah prompt itu, salin contoh format baru dari `DocumentService::PPTX_GUIDE` atau tekan *Reset* di Dashboard → Skill. Tidak ada dependensi baru.

Catatan versi 1.22.1: **dependensi berubah** (`composer.lock`). Updater di Dashboard menjalankan `composer install` otomatis; bila update manual, jalankan `composer install --no-dev --optimize-autoloader`. Tidak ada migrasi.

Catatan versi 1.22.0: **ada migrasi** (`php spark migrate`) yang memindahkan lampiran & dokumen lama dari `writable/uploads/attachments` dan `writable/uploads/documents` ke folder per akun `writable/uploads/users/u{ID}/`. Pastikan user web server (mis. `www-data`) boleh menulis ke `writable/uploads/`; jalankan migrasi sebagai user yang sama (`sudo -u www-data php spark migrate`) agar folder baru tidak dimiliki root. Folder lama boleh dibiarkan; file yang tidak tercatat di database tidak dipindahkan. Bila Anda mem-backup file secara terpisah, sertakan `writable/uploads/users/`.

Catatan versi 1.21.0: **ada migrasi** (`php spark migrate`) untuk tabel `content_flags`, `conversation_archive`, dan kolom isi prompt di `api_request_logs`. Menu baru **Audit konten** hanya untuk admin. Bila Anda memakai teks Kebijakan Privasi sendiri (Pengaturan sistem → Halaman legal), tambahkan penjelasan tentang pemeriksaan & peninjauan konten serta masa simpan arsip. Pengaturan ada di Pengaturan sistem → Audit konten.

Catatan versi 1.20.1: tanpa migrasi; hanya tampilan diagnosis IP di Pengaturan sistem (file `public/app.js` berubah).

Catatan versi 1.20.0: **ada migrasi** (`php spark migrate`) untuk tabel `api_request_logs` dan kolom baru di `api_keys`. Setelah update, buka Dashboard → Pengaturan sistem → **Jaringan, IP & domain** dan pastikan "IP Anda terbaca" menunjukkan IP Anda yang sebenarnya (bukan 127.0.0.1). Bila server diakses langsung tanpa Cloudflare/Nginx, pilih "Tanpa proxy". Domain tambahan diatur di `.env`: `app.extraHostnames = 'ai.domainlain.com'`. Riwayat permintaan API dibersihkan oleh cron harian `chatai:retention`; salinan backup ke luar server ikut cron `chatai:backup`.

Catatan versi 1.19.0: tanpa migrasi. API key baru berawalan `symdig-`; kunci lama `mai-` tetap diterima. Halaman masuk memakai desain baru (file `public/app.js` dan `public/style.css` berubah); bersihkan cache CDN bila ada. File font `schibsted-grotesk-*` lama boleh dihapus dari `public/assets/fonts/`.

Catatan versi 1.18.1: tanpa migrasi. Halaman baru `/docs/api` langsung aktif; pastikan file `app/Views/partials/api_guide.php` ikut tersalin.

Catatan versi 1.18.0: hanya tampilan (tanpa migrasi). Pastikan file baru `public/theme-init.js` dan font baru di `public/assets/fonts/` ikut tersalin; bila memakai CDN/cache, bersihkan cache `landing.css` dan `landing.js`.

Catatan versi 1.17.0: tanpa migrasi. Server perlu bisa mengakses `https://tokenku.cloud` (HTTPS keluar). Setelah update: buka **Dashboard → Model → Markup**, isi 20, centang *Ambil dulu modal terbaru dari katalog Tokenku*, lalu **Terapkan**. Pastikan mode penagihan API **Bayar per token** bila ingin saldo pelanggan dipotong sesuai harga ini.

Catatan versi 1.16.0: hanya tampilan (tanpa migrasi). Pastikan folder baru `public/assets/fonts/` ikut tersalin; bila memakai CDN/cache di depan server, bersihkan cache `landing.css`.

Catatan versi 1.15.0: tidak ada migrasi. Halaman masuk kini `https://domain/auth` (daftar: `/auth/daftar`); `/masuk` & `/daftar` lama otomatis dialihkan, jadi bookmark dan tautan lama tetap jalan. Untuk menyembunyikan nama provider, buka **Dashboard → Model** dan klik ikon pensil di tiap model. Bila sudah ada pelanggan API, beri tahu mereka nama model baru (atau sarankan `"model": "auto"`), karena nama lama tidak berlaku lagi setelah diganti.

### Merilis versi baru

1. Naikkan nomor di `VERSION` (semver: MAYOR.MINOR.PATCH).
2. Tambahkan entri `## [x.y.z] - YYYY-MM-DD` di atas `CHANGELOG.md` dengan butir `- ` per perubahan.
3. Commit & push. Halaman **Pembaruan** di dashboard instalasi lain akan menampilkan versi baru beserta catatan rilisnya.

## 4. Cron

Ganti isi cron menjadi:

```cron
* * * * *   cd /var/www/chatai && php spark chatai:reconcile     >> writable/logs/cron.log 2>&1
*/5 * * * * cd /var/www/chatai && php spark chatai:alert         >> writable/logs/cron.log 2>&1
15 2 * * *  cd /var/www/chatai && php spark chatai:backup --test >> writable/logs/cron.log 2>&1
45 3 * * *  cd /var/www/chatai && php spark chatai:retention     >> writable/logs/cron.log 2>&1
0 */6 * * * cd /var/www/chatai && php spark chatai:update --check >> writable/logs/cron.log 2>&1
```

## 5. Web server

- **Nginx:** tambahkan `fastcgi_buffering off;` dan `fastcgi_read_timeout 300s;` di blok PHP agar streaming jawaban langsung tampil (lihat README).
- **Apache + PHP-FPM:** bila jawaban baru tampil setelah selesai, tambahkan `flushpackets=on` pada `ProxyPassMatch`/`SetHandler` FPM, atau matikan `mod_deflate` untuk respons `text/event-stream`.
- Aplikasi tetap berfungsi tanpa langkah ini: bila stream diblokir, UI otomatis memakai mode biasa.

## 6. Uji restore (disarankan)

```sql
CREATE DATABASE chatai_restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL ON chatai_restore_test.* TO 'chatai'@'localhost';
```

Tambahkan di `.env`:

```
chatai.restoreTestDatabase = chatai_restore_test
```

## 7. Atur dari dashboard admin

Buka **Dashboard → Pengaturan sistem**:

| Bagian | Yang diisi | Membuka item kesiapan |
|---|---|---|
| Login Google | Client ID & Secret dari Google Cloud Console; daftarkan redirect URI yang tampil di halaman (lihat README) | — |
| Email (SMTP) | host, port, user, password, pengirim → **Kirim email uji** | Verifikasi email, reset via email |
| Pembayaran | Metode *Manual*: **Unggah gambar QRIS DANA**, rekening bank (`Bank \| Nomor \| Atas nama`). Midtrans opsional. | Billing |
| Riset web | SearXNG (Google+Bing+DuckDuckGo) / Wikipedia / Google via Serper atau SerpApi / Bing via SerpApi / Tavily / Brave, plus mesin cadangan | Skill Riset dengan sumber |
| Pembuatan gambar | nama model gambar provider (mis. `gpt-image-1`) | Skill Gambar |
| Alert | webhook Slack/Discord dan/atau email → **Kirim alert uji** | Observability |
| Metrics | token untuk `/metrics` (Prometheus) | Observability |
| Keamanan: anti-robot | site key & secret Cloudflare Turnstile, domain email yang ditolak | — |
| Halaman legal / Status layanan | teks Syarat, Privasi, Refund; pengumuman gangguan | — |
| Referral / Pajak (PPN) | bentuk komisi; tarif PPN & NPWP usaha | — |

Buka **Dashboard → Model**: centang **Dapat dipilih** pada model yang boleh dipilih pengguna dan atur **Cadangan #1/#2** untuk failover otomatis.

**Pembaruan berikutnya cukup dari dashboard:** isi token GitHub di **Pengaturan sistem → Pembaruan aplikasi**, pastikan folder aplikasi bisa ditulis user PHP (`chown -R www-data:www-data /var/www/chatai`), lalu buka **Dashboard → Pembaruan** dan klik **Tandai … sebagai terpasang** (karena versi ini dipasang manual). Setelah itu setiap commit baru di GitHub memunculkan notifikasi dan bisa dipasang dengan **Update sekarang**. Detail: README → *Pembaruan dari GitHub*.

Untuk menjual API per token: klik **Harga** pada tiap model, lalu di **Pengaturan sistem → Layanan API** ubah **Cara penagihan API** ke **Bayar per token (saldo prabayar)**.

Isi **Pengaturan sistem → Kwitansi & pengingat** (nama/alamat usaha; pengingat email butuh SMTP). Voucher dibuat di **Dashboard → Toko → Voucher**.

Atur harga paket token di **Dashboard → Toko** (pelanggan membelinya dari menu pengguna → **Toko**).

Pembayaran yang masuk (paket, paket token, dan top up saldo) diverifikasi di **Dashboard → Pembayaran**.

Lalu buka **Dashboard → Audit & operasi**: klik **Buat backup**, **Uji restore**, dan **Jalankan verifikasi**. Papan **Kesiapan produksi** di Ringkasan dihitung langsung dari kondisi server, dan setiap item mengarah ke halaman tempat memperbaikinya.

## 8. Cek

```bash
php spark chatai:verify --provider
```

Buka `https://domain/` saat belum login: landing page harus tampil. `/auth` membuka halaman masuk (`/masuk` lama dialihkan ke sana).

> Kredensial admin yang pernah dibagikan di luar sistem sebaiknya diganti di **Dashboard → Pengaturan akun**.
