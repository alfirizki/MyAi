# Chat AI: CodeIgniter 4 + JavaScript + MariaDB

Layanan chat AI multi-tenant. Backend memakai **CodeIgniter 4.7** (PHP 8.2 ke atas) dan database **MariaDB 10.6 ke atas**. Frontend-nya SPA **JavaScript vanilla**: UI yang dibuat sebelumnya, dengan CSP ketat tanpa script atau style inline.

Semua API dipanggil lewat satu pintu, `?action=<nama>`. Kontraknya sama dengan aplikasi lama, jadi frontend tidak perlu diubah.

> **Sudah memasang versi sebelumnya?** Ikuti [UPGRADE.md](UPGRADE.md).

---

## Fitur

| Area | Isi |
|---|---|
| **Auth** | **Masuk/daftar dengan Google** (OpenID Connect + PKCE, state & nonce, akun dengan email sama ditautkan otomatis, 2FA tetap diminta); registrasi dan login email (argon2id, rate limit, waktu respons konstan); CSRF per sesi; verifikasi email dan reset kata sandi via email bertoken (sekali pakai, kedaluwarsa); **daftar manual wajib verifikasi email sebelum bisa masuk** (Google otomatis terverifikasi). |
| **Profil** | Profil wajib setelah daftar: jenis kelamin, negara, provinsi & kabupaten/kota (data resmi Kemendagri 2025 untuk Indonesia). Foto profil (WebP 256 px, metadata dibuang, akses terbatas). Email hanya bisa diganti admin. Semua waktu memakai **WIB (GMT+7)**; kuota paket Free berjalan per siklus 1 bulan sejak pemakaian pertama. |
| **2FA** | TOTP dengan aplikasi Authenticator. QR PNG dibuat di server. Anti-replay per langkah waktu, 8 recovery code ter-hash. |
| **Sesi** | Daftar perangkat, cabut satu atau semua sesi, riwayat login (sukses, gagal, 2FA gagal). `auth_version` membuat semua sesi lama gugur saat kata sandi diganti atau akun dinonaktifkan. |
| **Workspace** | Multi-tenant. Peran owner/admin/member, undangan bertoken (email harus cocok), pindah workspace. Owner terakhir terlindungi. |
| **Landing page** | Halaman publik bernuansa teknologi di `/` dengan **mode terang & gelap** dan animasi (menghormati *kurangi gerakan*), yang **mengambil data dari admin**: nama & slogan aplikasi, lencana status layanan, demo chat beranimasi, kartu kemampuan, contoh kode API (curl/python/node), daftar **model aktif beserta harga per 1 juta token input/output** (filter vision/termurah, pencarian), **kalkulator biaya** per model, **paket** dengan toggle bulanan/tahunan (diskon dari pengaturan) dan tabel perbandingan fitur, paket token Toko, FAQ, serta versi aplikasi di footer. Halaman masuk di `/auth` dan daftar di `/auth/daftar` (URL lama `/masuk` & `/daftar` dialihkan otomatis). Pengguna yang sudah login langsung masuk ke chat. |
| **Versi aplikasi** | Nomor versi semver di file `VERSION`, riwayat di `CHANGELOG.md`. Versi tampil di menu pengguna, sidebar admin, landing page, dan halaman **Pembaruan** (versi terpasang vs versi baru di GitHub beserta **catatan rilis** dari CHANGELOG). |
| **Nama aplikasi** | Diubah dari **Pengaturan sistem → Aplikasi** (maks. 40 karakter) bersama slogan. Dipakai di judul halaman, logo, landing page, manifest PWA (`/manifest.webmanifest` dibuat dinamis), email, dokumen, dan kwitansi. Kosong = nama bawaan dari `app/Config/ChatAI.php`. |
| **Batasan paket** | Fitur paket **Pilih model AI** (`model_choice`): paket Free memakai model otomatis pilihan admin (tombol model terkunci + ajakan upgrade; server menolak `model_id` dengan 403). Fitur **Akses API**: paket tanpa fitur ini tidak bisa membuat API key atau memakai `/v1`, baik mode kuota maupun bayar per token. Keduanya bisa diubah per paket di Dashboard → Billing. |
| **Skill AI** | 7 skill bawaan: **UI Frontend** (HTML siap pratinjau), **Presentasi** (PPTX profesional gaya deck laporan: grafik asli PowerPoint yang datanya bisa diedit dengan tabel/KPI/penjelasan di sampingnya, kartu KPI sorotan, plan vs actual, donat bertotal, tabel laporan dengan selisih tersorot, proses chevron, piramida, corong, siklus, rekomendasi bernomor, linimasa, perbandingan, sumber data di kaki slide, 12 tema warna dan 6 gaya tampilan yang dipilih otomatis sesuai topik, atau perpaduan warna sendiri dari pesan pengguna seperti "pakai warna hijau dan emas" atau kode hex brand, tata letak otomatis), **Office** (mesin dokumen JSON: AI menyerahkan spesifikasi eksplisit, server merakit lalu memeriksa hasilnya, yaitu rumus error, slide padat, dan tabel terlalu lebar, dan meminta AI memperbaikinya otomatis; Excel dengan kontrol per sel, format bersyarat, validasi data, dan rujukan antar-tabel; DOCX dengan daftar isi, kotak info & grafik Word asli; XLSX dengan rumus hidup, baris total otomatis, format angka/Rupiah/tanggal & grafik Excel asli; **tambah sheet rekap ke file Excel yang dilampirkan**: minta "tambahkan sheet resume per distrik by …" dan sheet baru berumus COUNTIFS/SUMIFS (header dua tingkat, baris dan kolom total) ditambahkan ke file asli tanpa mengubah sheet lain), **Riset** (pencarian web + sitasi: SearXNG gratis dengan engine Google/Bing/DuckDuckGo, Wikipedia gratis, Google via Serper/SerpApi, Bing via SerpApi, Tavily, Brave, dengan mesin cadangan otomatis; dipakai otomatis untuk pertanyaan yang butuh info terkini seperti harga, kurs, cuaca, jadwal, skor, dan berita; kata kunci disusun AI dari konteks percakapan, beberapa kueri digabung dan diurutkan menurut relevansi, situs tepercaya, dan kebaruan, lalu isi halaman teratas dibaca; mode **Riset mendalam** untuk kajian/laporan: rencana sub-pertanyaan, beberapa putaran pencarian dengan penilaian celah informasi, dan laporan bersitasi), **Gambar** (`/images/generations`), **Backend**, **Analisis File**. **Dipilih otomatis** dari isi pesan (tanpa tombol skill/format di form): kata kunci pemicu per skill (mis. "presentasi" → PPTX, "Excel" → XLSX, "landing page" → HTML, "buatkan logo" → gambar), format file eksplisit ("jadikan PDF"), dan lampiran → Analisis File. Admin dapat mengubah instruksi, format default, kata kunci pemicu, menonaktifkan, atau membuat skill baru di `/dashboard/skill`. |
| **Streaming** | Jawaban dikirim token demi token lewat SSE (`chat_stream`), dengan fallback otomatis ke `chat` biasa bila proxy memblokir stream. |
| **Chat** | Tombol **Stop** (atau Esc) dengan jawaban parsial tetap tersimpan; **buat ulang** jawaban terakhir; **edit** pesan lalu kirim ulang (jawaban lama baru diganti setelah jawaban baru berhasil); **pilih model** di composer (paket dengan fitur Pilih model AI); **failover** otomatis ke model cadangan bila provider gagal sebelum teks pertama; 👍/👎 per jawaban; pencarian judul **dan isi** percakapan; ekspor Markdown; nama model dan waktu di setiap jawaban. |
| **Layanan API AI** | Endpoint **OpenAI-compatible** `/v1/models`, `/v1/chat/completions` (stream SSE & non-stream, input gambar untuk model vision, **function calling** `tools`/`tool_choice`, `temperature`/`top_p`/`stop`/`seed`/`response_format`), `/v1/responses` (Responses API, termasuk streaming event & function tools), `/v1/completions` (format lama), `/v1/embeddings`, dan `/v1/images/generations` (ditagih per gambar). Jenis model (chat/embedding/gambar) diatur admin per model. Pelanggan membuat **API key** (`symdig-…`; kunci lama `mai-…` tetap berlaku; hanya hash SHA-256 yang disimpan, ditampilkan sekali) di menu **API & developer**: masa berlaku, batas request/menit, batas token/bulan, batas biaya/bulan, pembatasan model, dan daftar IP yang diizinkan per kunci (dapat diubah kapan saja). **Riwayat permintaan** (termasuk yang gagal) dan **grafik pemakaian harian** per kunci. Kunci lama `mai-` dapat dimatikan admin. Kuota token akun & paket berlaku sama seperti chat; fitur paket **Akses API** (jumlah request/bulan). RPM & batas paralel per kunci, failover ke model cadangan, error berformat OpenAI, CORS untuk Bearer. Admin melihat dan mencabut semua kunci di `/dashboard/api`. |
| **Harga per token & saldo API** | Admin mengisi harga jual dan harga modal per model (Rp per 1 juta token input/output) di **Dashboard → Model → Harga**. Mode **Bayar per token**: setiap workspace punya saldo prabayar; pelanggan top up lewat QRIS/transfer (atau Midtrans), saldo masuk setelah admin mengonfirmasi. Tiap request menahan perkiraan biaya maksimum, lalu memotong biaya sebenarnya (header `X-MyAI-Cost-IDR`) dan mengembalikan sisanya; request gagal dikembalikan penuh. Saldo kurang → 429 `insufficient_balance`. Model tanpa harga disembunyikan dari API. Admin melihat pendapatan, modal, dan margin per model, serta menyesuaikan saldo (bonus/koreksi/refund) dengan catatan yang tampil di riwayat saldo pelanggan. |
| **Panduan API** | Halaman publik `/docs/api`: langkah memakai API `/v1` di VS Code (Cline, Roo Code, Kilo Code, Continue), OpenCode, Hermes Agent, Cursor, Aider, aplikasi chat kompatibel OpenAI, dan SDK Python/Node. Base URL & nama model terisi otomatis, kode bisa disalin. |
| **Halaman legal & status** | **Syarat & Ketentuan** (`/syarat`), **Kebijakan Privasi** (`/privasi`), dan **Kebijakan Refund** (`/refund`) dengan teks bawaan bahasa Indonesia yang bisa diganti dari Pengaturan sistem (Markdown sederhana, placeholder `{app}`, `{usaha}`, `{email}`). Ditautkan dari landing page dan formulir daftar. **Halaman status** publik `/status` (juga JSON dengan `?format=json`): kondisi web, chat AI per provider, API, riset web, dan pembayaran, uptime 24 jam/7 hari dari metrics, serta pengumuman gangguan/pemeliharaan dari admin. |
| **Tiket bantuan** | Pelanggan membuat tiket dari menu akun → **Bantuan & tiket** (`/?view=bantuan`): kategori (pembayaran/refund, teknis, API, akun, penyalahgunaan), nomor invoice opsional, utas balasan, tutup/buka ulang. Admin membalas di `/dashboard/tiket` (filter status, tutup setelah membalas); balasan juga dikirim lewat email dan tiket baru masuk ke kanal alert. Nama staf disamarkan sebagai "Tim dukungan". |
| **Refund** | Admin mencatat refund penuh/sebagian untuk invoice lunas mana pun (manual, DANA, Midtrans) di **Dashboard → Pembayaran → Lunas → Refund**, dengan alasan. Sistem menarik manfaat yang dibeli (saldo API, sisa token, atau masa paket) dan komisi referral, mencatat event & audit, lalu mengirim email ke pelanggan. Uang dikembalikan manual oleh admin. Kwitansi invoice yang direfund diberi cap REFUND. |
| **Referral** | Setiap pengguna punya tautan `/?ref=KODE` (menu akun → **Ajak teman**). Pendaftar baru lewat tautan itu (form email maupun Google) tercatat; saat pembayarannya lunas, pengajak mendapat komisi **saldo API** (persen dengan batas maksimum) atau **token bonus** (90 hari), hanya pembayaran pertama atau setiap pembayaran. Komisi ditarik bila invoice direfund. Diatur di Pengaturan sistem → Referral. |
| **PPN & faktur** | Opsi **PPN** (bawaan 11%, harga dianggap sudah termasuk PPN): kwitansi menjadi **Faktur/Kwitansi** dengan NPWP penjual, nama/NPWP/alamat pembeli, DPP, dan PPN. Pelanggan mengisi **Profil penagihan** di halaman Workspace; data dibekukan pada invoice saat lunas. Faktur Pajak resmi (e-Faktur/Coretax) tetap dibuat di sistem DJP. |
| **Moderasi & anti-robot** | Pesan chat dan permintaan API diperiksa sebelum dikirim ke model: daftar bawaan (konten seksual anak), daftar kata/frasa admin, dan opsional endpoint `/moderations` provider. Permintaan yang ditolak dicatat dan bisa dilihat admin. Login, daftar, dan lupa kata sandi dilindungi **Cloudflare Turnstile** (opsional), honeypot, dan penolakan email sekali pakai. |
| **Pratinjau** | PDF, gambar, TXT dan HTML (iframe ter-sandbox dengan CSP sendiri), serta PPTX/DOCX/XLSX dari isi jawaban. Lampiran gambar/PDF bisa dipratinjau sebelum dikirim. |
| **Dasbor member** | Halaman **Dasbor saya** (`/?view=dasbor`, dari menu pengguna atau klik kotak kuota di sidebar) untuk setiap pengguna: paket aktif dan masa berlaku, token tersisa (kuota paket + token Toko), pemakaian sendiri bulan ini, grafik token harian 30 hari (milik sendiri vs anggota lain, dengan tooltip dan tampilan tabel), pemakaian kuota fitur paket (lampiran, OCR, dokumen, gambar, riset, API, anggota), percakapan terakhir, 5 tagihan terakhir dengan tombol Bayar/Kwitansi (owner/admin), dan status API. Peringatan muncul bila token hampir/sudah habis, paket akan berakhir, atau ada tagihan belum dibayar. Kotak kuota di sidebar chat kini menampilkan kuota token paket workspace (bukan hanya batas pribadi dari admin). |
| **Toko** | Pelanggan membeli **paket langganan**, **paket token** (token tambahan yang dipakai setelah kuota token bulanan paket habis, dengan masa berlaku), dan **saldo API** (mode bayar per token) dari menu **Toko** (`/?view=toko`). Bayar QRIS/transfer (atau Midtrans); token masuk setelah admin mengonfirmasi. Token dipakai dari yang paling cepat kedaluwarsa. Kuota habis → chat dan API menampilkan ajakan membuka Toko. Admin mengelola katalog paket token, melihat penjualan bulan ini per jenis, dan memberi bonus/koreksi token per workspace di `/dashboard/toko`. |
| **Voucher** | Kode diskon persen (dengan potongan maksimum) atau nominal untuk paket langganan dan/atau paket token. **Batas waktu** (mulai/berakhir), **batas pemakaian total** dan **per workspace**, minimal pembelian. Pelanggan memasukkan kode di Toko dan langsung melihat harga setelah diskon; diskon dihitung ulang dan dikunci di server saat invoice dibuat. Invoice batal/kedaluwarsa mengembalikan kuota voucher. Admin melihat jumlah pemakaian dan total diskon di `/dashboard/toko`. |
| **Kwitansi PDF** | Setiap invoice lunas (paket, paket token, top up) punya kwitansi PDF: nama & alamat usaha, rincian harga, diskon voucher, kode unik, total, metode bayar. Diunduh pelanggan dari Toko/Workspace/dialog invoice dan oleh admin dari Pembayaran atau Toko. |
| **Pengingat email** | Cron harian mengirim email ke owner/admin workspace: paket berbayar berakhir dalam N hari (bawaan 3), masuk masa tenggang, sudah berakhir, token Toko hampir kedaluwarsa, dan kuota token bulanan terpakai 90%. Masing-masing sekali saja (tercatat di `reminders_sent`). Atur di **Pengaturan sistem → Kwitansi & pengingat**. |
| **Pembaruan dari GitHub** | Dashboard mengecek commit baru di repo (tiap 6 jam saat admin membuka dashboard, atau cron `chatai:update --check`) dan menampilkan **banner + badge "Pembaruan tersedia"** beserta daftar perubahan; notifikasi juga dikirim ke webhook/email alert sekali per versi baru. Tombol **Update sekarang** (konfirmasi kata sandi): maintenance → backup database → snapshot file → pasang versi baru (zip dari GitHub, atau `git fetch` + `merge --ff-only` bila instalasi berupa git clone) → `composer install` bila dependensi berubah → `php spark chatai:upgrade` (migrasi + seeder + bersihkan cache) → selesai. Setelah update manual (`git pull`/zip), langkah `chatai:upgrade` dijalankan otomatis oleh request web pertama. Gagal di tengah jalan → file dikembalikan otomatis. `.env`, `writable/`, dan `vendor/` tidak pernah disentuh. Rollback manual dari 3 snapshot terakhir. |
| **PWA** | Manifest, ikon, service worker (cangkang statis + halaman offline, API tidak pernah di-cache), tombol pasang aplikasi, dan notifikasi saat jawaban siap ketika tab tidak aktif. |
| **Pembayaran manual** | **QRIS DANA** (QRIS statis diubah menjadi QRIS dinamis dengan nominal otomatis per invoice, CRC16 tervalidasi) dan **transfer bank**, kode unik 3 digit, unggah bukti bayar (gambar di-encode ulang, PDF dicek), verifikasi admin di `/dashboard/pembayaran` → paket aktif, email ke pelanggan, alert ke admin. |
| **Billing** | Paket free/pro/business beserta entitlement (termasuk kuota gambar dan riset web). Checkout opsional **Midtrans Snap** bulanan/tahunan, notifikasi diverifikasi signature SHA512 **dan** dicek ulang ke Status API, idempoten; paket aktif/diperpanjang otomatis. Lifecycle grace → expired, edit harga/fitur paket dan penetapan paket manual dari admin. Webhook generik ber-HMAC tetap tersedia. |
| **Kuota** | Kuota token bulanan (UTC) per pengguna dan per paket. Reservasi atomik (`SELECT … FOR UPDATE`). Kunci *in-flight* punya TTL; kunci stale direkonsiliasi otomatis, lewat cron, atau dari tombol admin. Pengguna biasa hanya melihat persentase. |
| **Markup harga & tarif Tokenku** | Harga jual = modal × (1 + markup %), bawaan 20% (Pengaturan sistem → Layanan API). Untuk provider `https://tokenku.cloud/v1`, modal tiap model diambil otomatis dari katalog Tokenku saat sinkron provider; tombol **Markup** di Dashboard → Model menerapkan ulang ke semua model. |
| **Nama model kustom** | Admin memberi nama sendiri untuk tiap model (ikon pensil di **Dashboard → Model**), mis. `Jhon Pro` untuk `gpt-4o`. Pelanggan hanya melihat nama ini: pemilih model di chat, riwayat jawaban, landing page, serta ID model di `/v1/models` dan `/v1/chat/completions`. ID asli provider tetap dipakai di belakang layar dan hanya terlihat admin. Nama unik (tanpa membedakan huruf besar/kecil); kosongkan untuk kembali ke ID provider. |
| **Provider** | Provider OpenAI-compatible; API key dienkripsi (AES lewat CI4 Encrypter). Sinkron `/models`, aktivasi model, satu model default; pengguna tidak memilih model. Klien provider dilindungi SSRF: hanya https, IP privat ditolak, DNS dipin, redirect dimatikan, ukuran respons dibatasi. |
| **Chat** | URL percakapan berbasis UUID dengan cek kepemilikan. Riwayat, ganti nama, sematkan, arsip, hapus, pencarian. **Share** berupa snapshot hanya-baca bertoken yang bisa kedaluwarsa dan dicabut. |
| **Lampiran** | PDF, DOC/DOCX, XLS/XLSX, PPT/PPTX, JPG/PNG/GIF/WebP/BMP/AVIF; disimpan privat di `writable/`. Ekstraksi teks dan **OCR ind+eng** (tesseract), termasuk PDF hasil scan. Lampiran ditolak bila: zip bomb, path traversal, makro VBA, ActiveX, OLE Package, executable, MIME tidak cocok, PDF berisi JavaScript/Launch/EmbeddedFile/XFA, atau gambar terlalu besar. |
| **Dokumen** | Jawaban bisa dibuat menjadi **TXT, PDF, DOCX, XLSX, PPTX**. XLSX dijaga dari formula injection. Unduhan dicek kepemilikannya. |
| **Admin** | Dashboard di `/dashboard/*`: pengguna dan kuota, provider, model, laporan token per user × provider × model (UTC), billing, audit, dan operasi. |
| **Audit** | `audit_logs` **immutable**: trigger MariaDB menolak UPDATE/DELETE. Setiap baris menyimpan correlation id dan IP. |
| **Berkas saya (folder per akun)** | Setiap akun punya folder pribadi `writable/uploads/users/u{ID}/` (lampiran & dokumen/gambar hasil AI), di luar `public/`, hanya bisa diunduh pemiliknya lewat API. Halaman **Berkas saya**: daftar, cari, filter, unduh, dan hapus file (satuan/massal) beserta pemakaian penyimpanan. |
| **Audit konten (admin)** | Menu **Audit konten**: isi chat & prompt API per pengguna dan keseluruhan, pencarian lintas pengguna, **penanda otomatis** indikasi kejahatan siber (kata kunci dapat diatur; hanya menandai, tidak memblokir) dengan status tinjauan & notifikasi, **arsip** percakapan yang dihapus/diedit pengguna (90 hari), dan **ekspor bukti** JSON. Akses wajib sesi audit (kata sandi + alasan, 60 menit) dan setiap akses tercatat di audit log. |
| **Observability** | Header `X-Correlation-ID` (diteruskan ke provider sebagai `X-Request-Id`), log API terstruktur, **metrics per menit** (request, error rate, latensi, panggilan provider) di dashboard dan endpoint **Prometheus `/metrics`** (Bearer token), serta **alert** via webhook (Slack/Discord-compatible), email, **Telegram**, dan **WhatsApp (Fonnte)** dengan dedupe & notifikasi pulih. Backup database dapat **disalin otomatis ke luar server** (S3/Cloudflare R2/Backblaze B2 atau Telegram). IP asli pengunjung dibaca aman di belakang Cloudflare Tunnel/Nginx (header hanya dari proxy tepercaya). |
| **Operasi** | Backup terverifikasi (sha256, jumlah baris per tabel) memakai mysqldump atau dumper PHP bawaan; **uji restore otomatis** (impor ke database uji dan bandingkan jumlah baris); restore produksi **hanya lewat CLI** dengan maintenance dan backup pengaman; **self-test end-to-end** (`chatai:verify`) dari CLI atau dashboard. |
| **Rate limit bersama** | Default memakai tabel MariaDB (atomik, berlaku lintas server) tanpa perlu Redis. |
| **Pengaturan sistem** | SMTP, pembayaran (QRIS/transfer/Midtrans), riset web, model gambar, alert, token metrics, dan registrasi diatur dari `/dashboard/sistem`; rahasia disimpan terenkripsi dan tidak pernah dikirim balik ke browser. |
| **Privasi** | Ekspor data akun (JSON). Hapus akun, kecuali admin terakhir atau owner tunggal yang masih punya anggota. |
| **Personalisasi & memori** | Akun → **Personalisasi AI**: instruksi khusus (tentang saya, gaya jawaban) dan **memori** lintas percakapan ("Ingat bahwa …" di chat disimpan otomatis; ubah/hapus di pengaturan). **Template prompt** dari tombol bookmark di kotak pesan atau ketik `/`. **Input suara** (dikte bahasa Indonesia) dan tombol **Bacakan** per jawaban. |
| **Proyek & basis pengetahuan** | Kelompokkan percakapan ke **proyek** (warna, deskripsi, instruksi proyek). Unggah PDF/Word/Excel/PowerPoint/TXT/MD/CSV; isinya dipecah, dicari dengan FULLTEXT, dan kutipan relevan ditambahkan otomatis ke jawaban di proyek tersebut (RAG). Fitur paket `projects`. |
| **Kuota penyimpanan** | Fitur paket `storage_mb` dan `file_retention_days`: unggahan/dokumen baru ditolak saat penuh, notifikasi saat ≥ 90%, file lama dihapus otomatis oleh `chatai:retention`. |
| **Peran staf** | Admin, **Staf dukungan** (tiket, pengguna, pengumuman), **Staf keuangan** (pembayaran, billing, toko, laporan), **Moderator** (audit konten, pengumuman). Menu dan aksi API dibatasi per peran di server. |
| **Pengumuman & notifikasi** | Pengumuman terjadwal per audiens (semua/free/berbayar/staf) tampil sebagai banner, di pusat notifikasi (ikon lonceng), dan opsional lewat email bertahap. Notifikasi pribadi: balasan tiket, pembayaran, penyimpanan, webhook. |
| **Template email** | Dashboard → **Template email**: semua email otomatis dan bingkainya dapat disunting dengan variabel `{{…}}`, pratinjau, kirim uji, kembalikan bawaan. |
| **Webhook pelanggan** | API & developer → **Webhook**: `invoice.paid`, `subscription.updated`, `credit.low`, `api_key.created`, `api_key.revoked`; JSON bertanda tangan HMAC-SHA256, coba ulang bertahap, riwayat & kirim ulang, rotasi rahasia. Fitur paket `webhooks`. |
| **Cookie** | Banner persetujuan cookie di landing page & aplikasi (teks/aktif diatur di Pengaturan sistem → Privasi & fitur AI). |
| **Keamanan HTTP** | CSP `script-src 'self'`, HSTS (di https), X-Frame-Options DENY, nosniff, Referrer-Policy, Permissions-Policy, COOP. |

---

## Struktur

```
app/
  Api/            Dispatcher (peta action → handler) + AuthApi, SecurityApi, ChatApi, WorkspaceApi,
                  AdminApi, OpsApi (pengaturan/operasi), BillingApi (checkout)
  Libraries/      Auth, Csrf, Totp, Quota, Entitlements, ProviderClient, AttachmentService,
                  DocumentService, Markdown, Audit, Ops, Mailer, Secrets, RateLimiter, Util,
                  Settings, SafeHttp, Metrics, Alerts, Backup, SelfTest, Midtrans, Billing, Research, Skills
  Controllers/    AppController (landing + SPA + API), Share (/s/<token>), Webhook (/webhooks/midtrans,
                  /webhooks/payment/<provider>), MetricsController (/metrics), Preview (/preview/doc/<id>)
  Commands/       chatai:create-admin | reconcile | backup [--test] | restore | retention | alert | verify
  Config/ChatAI.php   semua batas & kebijakan (bisa dioverride lewat .env: chatai.<properti>)
  Database/Migrations, Seeds/ChatAISeeder.php
  Filters/SecurityHeaders.php
  Views/spa.php, share.php, landing.php
public/           index.php, app.js, style.css, share.css, landing.css/js, sw.js, manifest.webmanifest,
                  offline.html, icons/, assets/fontawesome (lokal)
frontend/        src/*.js (sumber UI) + build.sh → public/app.js
tools/            mock-provider.php (provider tiruan untuk dev), smoke-test.py
writable/         uploads/users/u{ID}/ (folder file privat per akun), backups/, logs/, session
```

Sumber frontend ada di `frontend/src/*.js`. Setelah mengubahnya, jalankan `./frontend/build.sh` (butuh Node.js hanya untuk `node --check`) untuk menghasilkan `public/app.js`.

---

## Menjalankan di lokal

Kebutuhan: PHP 8.2+ dengan ekstensi `intl mbstring mysqli gd zip xml curl sodium`, Composer, MariaDB, serta `tesseract-ocr tesseract-ocr-ind poppler-utils` untuk OCR.

```bash
composer install
cp env.example .env       # set CI_ENVIRONMENT=development, baseURL http://localhost:8080/, cookie.secure=false
php spark key:generate
```

Buat database:

```sql
CREATE DATABASE chatai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'chatai'@'localhost' IDENTIFIED BY 'password-kuat';
GRANT ALL ON chatai.* TO 'chatai'@'localhost';
```

```bash
php spark migrate --all
php spark db:seed ChatAISeeder
php spark chatai:create-admin --email admin@contoh.id     # kata sandi diminta tanpa ditampilkan
php spark serve
```

Buka http://localhost:8080, lalu masuk sebagai admin. Tambahkan provider di **Dashboard → Provider**, kemudian pilih model default di **Model**.

**Tanpa provider sungguhan:** jalankan `php -S 127.0.0.1:9090 tools/mock-provider.php` dan set `chatai.allowPrivateProviderHosts = true` di `.env`. Setelah itu tambahkan provider dengan URL `http://127.0.0.1:9090/v1` dan key `mock-key`.

---

### Server kecil / Termux (Android)

`php spark serve` bawaan hanya melayani **satu permintaan dalam satu waktu**. Selama ada upload yang sedang di-OCR atau jawaban AI yang sedang mengalir, permintaan lain ikut menunggu dan aplikasi terasa "macet". Jalankan beberapa worker:

```bash
cd ~/myai && PHP_CLI_SERVER_WORKERS=4 php spark serve --host 127.0.0.1 --port 8080
```

Catatan untuk HP:
- Upload gambar dan **PDF hasil scan** memakai OCR (tesseract), yang di prosesor HP bisa makan 5–20 detik per halaman. Sejak 1.26 OCR berjalan **di latar belakang**, jadi upload langsung selesai. Halaman PDF di-OCR paralel sesuai jumlah inti CPU. PDF yang berisi teks asli, Word, Excel, dan PowerPoint tidak di-OCR dan jauh lebih cepat.
- `php spark chatai:verify` menampilkan lama OCR dan jumlah inti CPU, sehingga kecepatan perangkat bisa dicek.
- Batas memori proses berat diatur dengan `chatai.heavyMemoryLimit` di `.env` (bawaan 512M).

## Deploy ke produksi

1. Upload proyek ke mis. `/var/www/chatai`. **Document root harus `public/`**, jangan root proyek.
2. Jalankan `composer install --no-dev --optimize-autoloader`.
3. Siapkan `.env` dari `env.example`:
   - `CI_ENVIRONMENT=production`
   - `app.baseURL` diisi domain https
   - `encryption.key` dari `php spark key:generate`. **Simpan cadangannya.** Tanpa kunci ini, API key provider dan secret 2FA tidak bisa didekripsi.
   - Isi kredensial DB, lalu SMTP jika ingin verifikasi email dan reset kata sandi.
4. Jalankan `php spark migrate --all && php spark db:seed ChatAISeeder && php spark chatai:create-admin --email …`
5. Hak akses: `chown -R www-data:www-data writable && chmod -R 750 writable`.
6. Matikan `expose_php` di `php.ini`. Set `upload_max_filesize = 12M` dan `post_max_size = 14M`.

### Nginx

```nginx
server {
    listen 443 ssl http2;
    server_name chatai.contoh.id;
    root /var/www/chatai/public;
    index index.php;
    client_max_body_size 14m;

    location / { try_files $uri $uri/ /index.php$is_args$args; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_read_timeout 300s;     # panggilan provider / pembuatan gambar bisa lama
        fastcgi_buffering off;         # wajib agar streaming jawaban (SSE) langsung terkirim
    }
    location = /sw.js { add_header Cache-Control "no-cache"; try_files $uri =404; }
    location ~ /\. { deny all; }
    location ~* \.(css|js|woff2?|ttf)$ { expires 7d; access_log off; }
}
```

### Apache

Arahkan `DocumentRoot` ke `public/`. `public/.htaccess` bawaan CodeIgniter sudah menangani rewrite. Pastikan `AllowOverride All` dan `mod_rewrite` aktif.

### Cron (`crontab -u www-data -e`)

```cron
* * * * *   cd /var/www/chatai && php spark chatai:reconcile     >> writable/logs/cron.log 2>&1
*/5 * * * * cd /var/www/chatai && php spark chatai:alert         >> writable/logs/cron.log 2>&1
15 2 * * *  cd /var/www/chatai && php spark chatai:backup --test >> writable/logs/cron.log 2>&1
45 3 * * *  cd /var/www/chatai && php spark chatai:retention     >> writable/logs/cron.log 2>&1   # + pengingat email
0 */6 * * * cd /var/www/chatai && php spark chatai:update --check >> writable/logs/cron.log 2>&1
```

`chatai:reconcile` juga menulis `writable/cron.heartbeat` (dicek oleh verifikasi). `chatai:backup --test` membuat backup lalu langsung menguji restore. Agar uji restore berupa impor penuh, buat database kosong khusus dan isi `chatai.restoreTestDatabase` di `.env`:

```sql
CREATE DATABASE chatai_restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL ON chatai_restore_test.* TO 'chatai'@'localhost';
```

Salin juga `writable/backups/` ke lokasi lain (off-site), mis. dengan rclone atau rsync.

### Restore (hanya CLI)

```bash
php spark chatai:restore 20261210T021500Z-abc123def456 --force
```

Urutan restore: verifikasi sha256, aktifkan maintenance (API membalas 503 kecuali untuk admin), buat backup pengaman, import, `migrate`, lalu matikan maintenance. Bila gagal, maintenance tetap aktif sampai file `writable/maintenance.flag` dihapus.

### Login dengan Google

1. [Google Cloud Console](https://console.cloud.google.com/) → **APIs & Services → OAuth consent screen**: isi nama aplikasi, email dukungan, dan domain (`myai.appsonline.my.id`), lalu publikasikan.
2. **Credentials → Create credentials → OAuth client ID** → *Web application*. Pada **Authorized redirect URIs** tambahkan `https://domain-anda/auth/google/callback` (persis seperti yang tampil di pengaturan).
3. Salin **Client ID** dan **Client Secret** ke **Dashboard → Pengaturan sistem → Login Google**, simpan. Tombol "Masuk dengan Google" langsung muncul di `/auth` dan `/auth/daftar`.

Akun baru dari Google tidak punya kata sandi; pengguna dapat membuatnya di **Akun → Keamanan** (dibutuhkan untuk 2FA, ekspor, dan hapus akun). Bila registrasi publik ditutup, hanya email yang sudah terdaftar yang bisa masuk dengan Google.

### QRIS otomatis lewat API DANA (disarankan)

Bila Anda sudah terdaftar sebagai merchant API **DANA Payment Gateway**, aktifkan **Pengaturan sistem → QRIS otomatis (API DANA)**. Setiap invoice lalu mendapat QRIS dinamis dari DANA, dan pembayaran terverifikasi otomatis lewat notifikasi DANA (`POST /v1.0/debit/notify`), pengecekan status dari halaman invoice, dan cron `chatai:alert`. Transfer bank BCA tetap tersedia dengan bukti bayar. Langkah pendaftaran, kunci RSA, dan uji coba ada di [`docs/DANA.md`](docs/DANA.md).

### Pembayaran QRIS statis & transfer bank (BCA)

1. Di aplikasi **DANA**: buka QRIS merchant Anda (DANA Bisnis / QRIS Saya) lalu simpan gambar QR-nya. QRIS merchant lain (GoPay Merchant, bank, dsb.) juga bisa — yang penting **QRIS statis** (tanpa nominal).
2. **Dashboard → Pengaturan sistem → Pembayaran**: metode = *Manual*, klik **Unggah gambar QRIS DANA** (server membaca isi QR dan memvalidasi checksum), isi rekening bank (`Bank | Nomor | Atas nama`, satu per baris), atur kode unik dan batas waktu, lalu **Simpan**.
3. Pelanggan memilih paket di halaman **Workspace** → muncul invoice dengan QRIS bernominal (bisa dibayar dari DANA, GoPay, OVO, ShopeePay, m-banking) dan/atau daftar rekening → pelanggan mengunggah bukti bayar.
4. Admin membuka **Dashboard → Pembayaran**, mencocokkan nominal (termasuk kode unik) dengan mutasi DANA Bisnis / rekening, lalu **Konfirmasi** (paket aktif seketika) atau **Tolak** dengan alasan (pelanggan bisa unggah ulang). Bila SMTP aktif, pelanggan menerima email; bukti baru juga dikirim ke kanal alert.

Bukti bayar disimpan privat di `writable/payments/` dan hanya bisa dibuka admin. Invoice yang belum dibayar dibatalkan otomatis oleh `chatai:retention` setelah batas waktu; invoice yang sedang diverifikasi tidak ikut dibatalkan.

> Catatan: QRIS di sini dibuat dari QRIS statis Anda, jadi dana masuk ke akun merchant Anda sendiri dan **pencocokan tetap manual**. Untuk konfirmasi otomatis gunakan **QRIS otomatis lewat API DANA** di atas (atau Midtrans).

### Pembayaran Midtrans (opsional)

1. Di **Dashboard → Pengaturan sistem → Pembayaran**: pilih metode Midtrans, isi server key & client key (sandbox dulu), simpan.
2. Di dashboard Midtrans → Settings → Configuration, isi **Payment Notification URL** dengan `https://domain-anda/webhooks/midtrans` (ditampilkan juga di halaman pengaturan).
3. Owner/admin workspace membeli paket di halaman **Workspace** (bulanan atau tahunan dengan diskon). Setelah pembayaran, notifikasi diverifikasi (signature + Status API) dan paket aktif otomatis; pembayar diarahkan kembali ke aplikasi dan status invoice dicek.
4. Uji dengan kartu/VA sandbox, lalu centang **mode produksi** dan ganti ke server key produksi.

### Webhook pembayaran generik

Untuk gateway lain, isi `chatai.paymentWebhookSecret`. Gateway diarahkan ke `POST https://domain/webhooks/payment/<nama-gateway>` dengan header `X-Signature: sha256=<HMAC-SHA256(body, secret)>`.

Contoh body:

```json
{"id":"evt_123","type":"invoice.paid",
 "data":{"workspace_uuid":"…","plan_code":"pro","invoice_number":"INV-001","amount_minor":99000,"currency":"IDR","period_end":"2027-01-10"}}
```

| Event | Efek |
|---|---|
| `invoice.paid`, `subscription.renewed` | Paket aktif sampai `period_end`. |
| `invoice.refunded` | Invoice ditandai refunded. |
| `invoice.payment_failed` | Status grace selama 7 hari. |
| `subscription.canceled` | Kembali ke batas paket free. |

Event yang sama tidak diproses dua kali.

### Layanan API AI (OpenAI-compatible)

1. Admin: **Pengaturan sistem → Layanan API** (aktif/nonaktif, RPM bawaan, request paralel, maks key per pengguna, maks token keluaran). Atur fitur paket **Akses API** di **Billing → Ubah paket** (bawaan: free tidak, pro 20.000 request/bulan, business tanpa batas).
2. Pelanggan: menu akun → **API & developer** → **Buat API key**, salin kuncinya (hanya ditampilkan sekali).
3. Pakai SDK OpenAI dengan base URL `https://domain-anda/v1`:

```bash
curl https://myai.appsonline.my.id/v1/chat/completions \
  -H "Authorization: Bearer $MYAI_API_KEY" -H "Content-Type: application/json" \
  -d '{"model":"auto","messages":[{"role":"user","content":"Halo!"}]}'
```

Nama model sama dengan nama yang diatur admin di dashboard, bukan ID provider (`GET /v1/models`, field `type` = `chat`/`embedding`/`image`); `auto` memakai model chat utama. `n` > 1 belum didukung (dibalas 400).

- **Function calling**: kirim `tools` (dan opsional `tool_choice`, `parallel_tool_calls`; `functions`/`function_call` lama juga diterima). Jawaban berisi `tool_calls` dengan `finish_reason: "tool_calls"` (juga lewat stream); kirim hasilnya sebagai pesan `role: "tool"` dengan `tool_call_id`. Provider modelnya harus mendukung tools.
- **Embeddings**: di **Dashboard → Model**, ubah jenis model menjadi **Embedding**, centang **Dapat dipilih**, isi harga input. Lalu `POST /v1/embeddings` dengan `input` teks atau array (maks. 2048), opsional `dimensions`.
- **Gambar**: ubah jenis model menjadi **Gambar**, isi **harga per gambar**, lalu `POST /v1/images/generations` (`prompt`, `n` 1–4, `size`; hasil `b64_json`). Butuh fitur paket **Pembuatan gambar**.
- Model chat salah jenis (mis. model embedding di `/v1/chat/completions`) ditolak dengan kode `model_wrong_type`. Prompt yang melanggar moderasi dibalas 400 `content_policy`. Bila klien memutus stream sebelum provider mengirim usage, token dihitung dari perkiraan jumlah karakter supaya tidak ada pemakaian gratis. Header `Authorization` sudah diteruskan ke PHP oleh `fastcgi_params` (nginx) dan `public/.htaccess` (Apache); pastikan `fastcgi_buffering off` tetap ada agar stream tidak tertahan.

#### Harga per token & saldo prabayar

1. **Dashboard → Model → Harga** pada tiap model: isi harga jual input/output (Rp per 1 juta token). Harga modal (dari provider) opsional, hanya untuk laporan margin.
2. **Pengaturan sistem → Layanan API → Cara penagihan API**: pilih **Bayar per token (saldo prabayar)**. Atur juga minimal dan maksimal top up per invoice (bawaan Rp 10.000 – Rp 10.000.000). Dalam mode ini fitur paket *Akses API* dan kuota token paket tidak dipakai untuk API; batas per kunci (RPM, token/bulan, model) tetap berlaku.
3. Pelanggan: **API & developer → Top up saldo** → pilih nominal → bayar QRIS/transfer dan unggah bukti. Kode unik ikut menjadi saldo.
4. Admin: **Dashboard → Pembayaran → Konfirmasi**. Saldo bertambah sekali saja (dicatat di riwayat saldo; konfirmasi ganda ditolak).
5. Pendapatan, modal, margin per model, dan saldo tiap workspace ada di **Dashboard → API** (tombol **Sesuaikan** untuk bonus/koreksi/refund).

Biaya dihitung dari usage provider: `token input × harga input + token output × harga output` (dicatat dalam mikro-rupiah, tanpa pembulatan per request). Mode **Kuota paket** (bawaan) tetap memakai kuota token dan fitur paket seperti sebelumnya; harga tetap dicatat untuk laporan.

### Toko: paket token

1. **Dashboard → Toko → Katalog paket token**: ubah harga, jumlah token, masa berlaku (kosong = tidak kedaluwarsa), tanda *Terlaris*, atau nonaktifkan paket. Bawaan: Hemat 200 rb token Rp 20.000 (30 hari), Populer 1 jt token Rp 85.000 (60 hari), Bisnis 5 jt token Rp 375.000 (90 hari).
2. Pelanggan (owner/admin workspace): menu pengguna → **Toko** → pilih paket → bayar QRIS/transfer → unggah bukti. Member biasa bisa melihat Toko tetapi tidak bisa membeli.
3. Admin: **Dashboard → Pembayaran → Konfirmasi**. Token masuk sekali saja; masa berlaku dihitung sejak konfirmasi.
4. Urutan pemakaian: kuota token bulanan paket dulu, lalu token Toko (yang paling cepat kedaluwarsa duluan). Hanya kelebihan di atas kuota paket yang memotong token Toko. Dalam mode API **Bayar per token**, pemakaian API memakai saldo, bukan kuota/token Toko.
5. **Saldo token workspace → Sesuaikan**: beri bonus (bisa dengan masa berlaku) atau kurangi saldo; tercatat di riwayat pelanggan dan audit.

### Layanan pelanggan: legal, status, tiket, refund, referral, PPN

1. **Halaman legal**: buka `/syarat`, `/privasi`, `/refund`. Isi **Pengaturan sistem → Kwitansi & pengingat** (nama usaha, alamat) dan email kontak agar placeholder terisi; ganti teksnya di **Pengaturan sistem → Halaman legal** bila perlu (sebaiknya ditinjau ahli hukum).
2. **Status layanan**: `/status` otomatis. Saat gangguan/pemeliharaan, pilih level dan tulis pengumuman di **Pengaturan sistem → Status layanan**.
3. **Anti-robot**: buat widget di Cloudflare Turnstile (gratis) untuk domain Anda, isi *site key* dan *secret* di **Pengaturan sistem → Keamanan: anti-robot**. Tambahkan domain email yang ingin ditolak bila perlu. Tanpa Turnstile, honeypot dan daftar email sekali pakai tetap aktif.
4. **Moderasi**: aktif bawaan. Tambahkan kata/frasa terlarang di **Pengaturan sistem → Moderasi konten**; centang cek provider bila provider Anda punya `/moderations` (mis. OpenAI, gratis).
5. **Tiket**: tidak perlu pengaturan; aktifkan SMTP agar balasan terkirim lewat email dan kanal alert agar admin diberi tahu tiket baru.
6. **Refund**: **Dashboard → Pembayaran → Lunas · refund → Refund**. Transfer uangnya sendiri ke pelanggan.
7. **Referral**: aktifkan dan pilih bentuk komisi di **Pengaturan sistem → Referral / afiliasi**.
8. **PPN**: aktifkan di **Pengaturan sistem → Pajak (PPN) & faktur** dan isi NPWP usaha bila sudah PKP.

### Voucher, kwitansi, dan pengingat

1. **Dashboard → Toko → Voucher → Voucher baru**: kode (mis. `HEMAT20`), jenis (persen/nominal), nilai, potongan maksimum, minimal pembelian, berlaku untuk (langganan/token/keduanya), tanggal mulai & berakhir, batas pemakaian total dan per workspace. Voucher yang sudah dipakai tidak bisa dihapus, cukup dinonaktifkan.
2. Satu pemakaian dihitung saat invoice dibuat (invoice lunas atau masih menunggu bayar). Invoice yang dibatalkan/kedaluwarsa mengembalikan kuota. Total setelah diskon minimal Rp 1.000. Voucher tidak berlaku untuk top up saldo API.
3. **Pengaturan sistem → Kwitansi & pengingat**: isi nama dan alamat usaha untuk kwitansi, lalu jumlah hari pengingat. Pengingat butuh SMTP dan dikirim oleh `chatai:retention` (cron harian). Kirim manual atau cek dulu: `php spark chatai:remind --dry-run`.

### Pembaruan dari GitHub

1. **Token (repo privat):** GitHub → Settings → Developer settings → **Fine-grained tokens** → *Generate new token*. Repository access: **Only select repositories** → repo aplikasi; Permissions → **Contents: Read-only**. Tempel di **Pengaturan sistem → Pembaruan aplikasi**, lalu Simpan (disimpan terenkripsi).
2. Repo dan branch diatur di `.env` (`chatai.updateRepo`, `chatai.updateBranch`, bawaan `alfirizki/MyAi` / `main`). Sengaja tidak bisa diubah dari dashboard, supaya akun admin yang bocor tidak bisa memasang kode dari repo lain.
3. **Izin file:** user PHP (mis. `www-data`) harus bisa menulis folder aplikasi. Halaman **Pembaruan → Pemeriksaan sebelum update** menunjukkan bila belum, beserta perintah `chown` yang perlu dijalankan.
4. Buka **Dashboard → Pembaruan**. Pada instalasi pertama (dipasang manual dari zip), versi terpasang belum tercatat: klik **Update sekarang** untuk memasang versi terbaru, atau **Tandai … sebagai terpasang** bila file di server sudah sama dengan commit terbaru.
5. Saat ada commit baru: banner muncul di semua halaman admin → **Lihat & update** → periksa daftar perubahan → **Update sekarang** → masukkan kata sandi. Kemajuan tampil langkah demi langkah; setelah selesai klik **Muat ulang halaman**.

Lewat SSH (disarankan bila web server membatasi waktu permintaan, mis. Apache mod_php):

```bash
php spark chatai:update            # status + daftar perubahan, lalu tanya
php spark chatai:update --yes      # langsung pasang
php spark chatai:update --rollback snap-20261218T125928Z-16053c
```

Di PHP-FPM, update dari dashboard berjalan di latar (respons dikirim dulu, halaman memantau kemajuan). Rollback hanya mengembalikan file; bila update menjalankan migrasi, pulihkan juga backup database yang dibuat otomatis (`php spark chatai:restore <id> --force`, ID tertera di langkah "Backup database").

### Verifikasi setelah deploy

```bash
php spark chatai:verify             # self-test: DB, storage, OCR, PDF, keamanan lampiran, semua format, migrasi, cron, backup, email, PWA, HTTPS, SSRF
php spark chatai:verify --provider  # + satu panggilan nyata ke provider AI
```

Hasil yang sama bisa dijalankan dari **Dashboard → Audit & operasi → Jalankan verifikasi**. Uji alur lengkap API:

```bash
CHATAI_URL=https://staging.contoh.id/ CHATAI_ADMIN_PASSWORD='…' python3 tools/smoke-test.py
```

Jalankan di **staging**, karena skrip ini membuat percakapan dan dokumen nyata. Setelah itu cek **Dashboard → Audit & operasi** untuk melihat health, migrasi, dan backup.

---

## Konfigurasi penting (`app/Config/ChatAI.php`)

| Properti | Default | Keterangan |
|---|---|---|
| `attachmentMaxFiles / MaxBytes / MaxTotalBytes` | 5 / 10 MiB / 25 MiB | per pesan |
| `ocrLanguages`, `ocrMaxPages` | `ind+eng`, 10 | OCR PDF scan |
| `chatHistoryMessages`, `chatMaxOutputTokens` | 20, 4096 | konteks & output |
| `inflightTtlSeconds` | 180 | umur kunci kuota sebelum dianggap stale |
| `rateLimits` | login 10/menit, chat 20/menit, gambar 10/5 menit, … | per IP atau per user |
| `rateLimitBackend` | `db` | `db` = tabel MariaDB (bersama lintas server), `cache` = cache CI4 |
| `restoreTestDatabase` | kosong | database kosong khusus untuk uji restore impor penuh |
| `slowRequestMs` | 5000 | ambang request lambat di metrics |
| `backupRetention` | 14 | jumlah backup yang disimpan |
| `allowPrivateProviderHosts` | false | **wajib false di produksi** |

Rate limit default disimpan di MariaDB sehingga sudah berlaku bersama untuk banyak server tanpa Redis.

---

## Tes otomatis

Tes berjalan otomatis di GitHub Actions (`.github/workflows/tests.yml`) pada setiap push ke `main` dan pull request: MariaDB 10.11 + PHP 8.3, **PHPUnit** (`tests/app`: voucher, kwitansi, pengingat, dompet token, QRIS, data instalasi baru), migrasi dari database kosong, **tes API end-to-end** (`tests/api/smoke_test.py`: login & CSRF, chat ke provider tiruan, voucher, beli token, unggah bukti, konfirmasi, kwitansi PDF, API `/v1`, hak akses), `chatai:verify`, serta rollback dan migrasi ulang.

Menjalankan di lokal (butuh database uji kosong `chatai_test`, diatur lewat `database.tests.*` di `.env`):

```bash
vendor/bin/phpunit --no-coverage
export SMOKE_ADMIN_EMAIL=admin@contoh.id SMOKE_ADMIN_PASSWORD='...'
python3 tests/api/smoke_test.py
python3 tests/api/flows_test.py
python3 tests/api/modules_test.py
```

Tes API membuat data uji (pengguna, voucher, invoice) di database yang dipakai server, jadi jalankan hanya di lokal/staging, jangan di produksi.

## Yang sudah diuji

Di MariaDB 10.11 + PHP 8.3, dengan provider tiruan (`tools/mock-provider.php`, mendukung streaming dan gambar):

- **Layanan API `/v1`:** models, chat non-stream & stream (`include_usage`, `finish_reason`, `[DONE]`), parameter diteruskan (`user` tidak diteruskan, `max_tokens` dipangkas), alias `auto`, input gambar model vision, error 400/401/403/404/429/503 berformat OpenAI, galat 4xx provider tidak memicu failover sedangkan 5xx beralih ke cadangan, RPM, batas paralel, batas token per kunci, pembatasan model, paket tanpa akses API, layanan dinonaktifkan, pemakaian dicatat walau klien memutus stream, kunci dicabut → 401, **SDK resmi `openai` (Python)** untuk chat, stream, models, dan tipe error. UI API key (buat, tampil sekali, pakai, cabut) dan halaman admin di desktop & mobile.
- **Pembaruan dari GitHub** (dengan server tiruan GitHub API + repo lokal): repo privat tanpa token → pesan jelas, token tersimpan terenkripsi, versi belum tercatat, deteksi commit baru (jumlah, daftar perubahan, flag migrasi), kata sandi salah ditolak, update zip (file diperbarui, migrasi jalan, `.env`/`writable`/`vendor` utuh, maintenance mati, backup + snapshot + audit), file yang dihapus di upstream ikut terhapus, rollback manual, migrasi rusak → rollback otomatis + situs tetap hidup, versi terpasang tak dikenal, update dari web dinonaktifkan, non-admin ditolak, CLI `--yes`/`--check`, mode git (fetch + ff-only + rollback). Alur browser lengkap (token → tandai versi → banner & badge → dialog → update → muat ulang) di desktop & mobile.
- **Voucher, kwitansi, pengingat:** potongan persen/nominal/maksimum dan total minimal Rp 1.000, kode tidak dikenal/nonaktif/belum mulai/berakhir/salah jenis/di bawah minimal ditolak, batas per workspace dan total (invoice batal mengembalikan kuota), invoice dipakai ulang tanpa dihitung dua kali, statistik admin, kwitansi PDF (rincian = total dibayar, belum lunas → 409), pengingat terkirim sekali ke owner/admin (bukan member), dry-run tidak mencatat. Alur browser (buat voucher → pakai di Toko → harga terpotong → bayar → konfirmasi → unduh kwitansi → voucher habis ditolak) di desktop & mobile.
- **Toko:** beli paket token (owner/admin; member 403), invoice dipakai ulang, unggah bukti, konfirmasi (ganda 409) → token masuk dengan masa berlaku, hanya kelebihan di atas kuota paket yang dipotong, kenaikan kuota paket di tengah bulan tidak memotong token, chat & API memotong token, kuota + token habis → chat 402 / API 429 dengan ajakan ke Toko, token kedaluwarsa diabaikan, bonus & pengurangan admin (melebihi saldo → 422), validasi katalog, paket nonaktif tersembunyi, hapus paket dengan invoice terbuka ditolak, laporan penjualan, mode bayar per token tidak memakai token Toko. Alur browser lengkap (menu → Toko → beli → bukti → konfirmasi admin → saldo token → kuota habis → ajakan Toko) di desktop & mobile.
- **Harga per token & saldo:** validasi harga, model tanpa harga disembunyikan, saldo kosong → 429, biaya tepat sesuai usage (non-stream & stream, header biaya), penahanan vs `max_tokens`, request gagal dan request tertahan (reconcile) dikembalikan, top up minimal, konfirmasi top up menambah saldo tepat sekali, penyesuaian admin, laporan pendapatan/margin. Alur browser lengkap (isi harga → top up → unggah bukti → konfirmasi admin → saldo terpotong oleh request API → sesuaikan saldo) di desktop & mobile.
- **API:** semua action. Termasuk login salah dan benar, CSRF ditolak, rate limit 429, registrasi dan kebijakan kata sandi, alur 2FA (enable, login, kode replay ditolak, recovery code), kuota habis (429), entitlement paket free (share 403), undangan, ekspor dan hapus akun, sesi gugur saat akun dinonaktifkan, webhook (diproses, duplikat, tanda tangan salah), dan rekonsiliasi kunci stale.
- **Skill & streaming:** `chat_stream` mengirim event delta lalu done; skill UI Frontend menghasilkan HTML, Presentasi menghasilkan PPTX, Gambar menghasilkan PNG, Riset jatuh ke fallback tanpa mesin pencari; skill tidak dikenal → 422.
- **Chat:** stop di tengah streaming (jawaban parsial tersimpan dengan penanda), buat ulang, edit pesan pertama (pesan sesudahnya terganti), model tidak tersedia → 422, failover dari model gagal (503) ke cadangan dengan pemakaian token tercatat pada model yang benar, umpan balik, pencarian isi pesan, ekspor Markdown.
- **QRIS & transfer:** baca QR dari gambar, checksum salah ditolak, QRIS dinamis berisi nominal invoice (didekode ulang dari PNG), kode unik, invoice dipakai ulang, bukti palsu ditolak, tolak → unggah ulang → konfirmasi → paket aktif, konfirmasi ganda 409, event & audit tercatat.
- **Midtrans:** pending tetap open, jumlah tidak cocok ditolak, settlement → paket aktif +12 bulan, idempoten, signature salah ditolak, lifecycle grace/expired.
- **Operasi:** backup (mysqldump & dumper PHP), uji restore mode impor (jumlah baris identik, trigger audit ikut), `chatai:verify` lulus, `/metrics` Prometheus, alert uji.
- **Lampiran:** DOCX, PNG, dan PDF scan berhasil di-OCR. TXT, makro, path traversal, EXE berkedok PDF, PDF ber-JavaScript, dan zip bomb **ditolak**.
- **Dokumen:** TXT, PDF, DOCX, XLSX, PPTX, HTML berhasil dibuat dan diunduh; PPTX dirender ulang via LibreOffice untuk cek visual.
- **Audit log:** DELETE ditolak oleh trigger.
- **UI (Playwright):** pemilih model, stop, buat ulang, edit, umpan balik, failover, tombol gulir, ekspor, pencarian; alur bayar QRIS/transfer lengkap (pengaturan → invoice → unggah bukti → verifikasi admin → lunas) di desktop dan mobile; landing page (desktop & mobile), `/auth`, `/auth/daftar`, tautan reset dari email, skill otomatis (tanpa tombol skill/format, badge skill terdeteksi), streaming, pratinjau HTML/PPTX/gambar/lampiran, riwayat dengan badge skill, pengaturan sistem, skill admin, verifikasi, billing, workspace; ditambah 26 langkah UI lama. **0 error konsol dan 0 pelanggaran CSP.**

QRIS otomatis DANA diuji dengan tanda tangan RSA asli (kunci dibuat saat tes) dan respons DANA tiruan: pembuatan order, QR kedaluwarsa, polling, notifikasi bertanda tangan (palsu ditolak, diproses sekali), dan nominal tidak cocok (`tests/app/DanaTest.php`).

Fitur layanan pelanggan 1.14 diuji di `tests/app/ServiceProviderTest.php` (tiket, batas tiket, refund saldo/token/langganan, komisi referral beserta batas & pembatalan saat refund, PPN dibekukan saat lunas, moderasi, honeypot, escaping halaman legal) dan di smoke test API (tiket lintas pengguna, refund ganda ditolak, function calling, embeddings, gambar, moderasi).

Belum bisa diuji dari lingkungan pengembangan: koneksi ke sandbox/produksi DANA sungguhan (butuh kredensial merchant), pembayaran QRIS sungguhan dari aplikasi DANA (uji di produksi dengan nominal kecil), transaksi Midtrans sandbox sungguhan dan mesin pencari riset sungguhan (keduanya butuh kunci dan akses jaringan publik). Lakukan di staging.

## Belum termasuk

Verifikasi otomatis transfer bank (mutasi rekening), integrasi e-Faktur/Coretax DJP, pendaftaran PSE Kominfo (urusan administrasi di luar aplikasi), dan potongan harga bertingkat per volume; SSO SAML, deteksi login mencurigakan berbasis lokasi, aplikasi mobile native (PWA sudah bisa dipasang di Android/iOS), dan tracing terdistribusi (OpenTelemetry). Correlation id sudah diteruskan ke provider untuk penelusuran.

### Mesin pencari (skill Riset)

Atur di **Pengaturan sistem → Riset web**, lalu klik **Uji pencarian**.

| Pilihan | Biaya | Cara |
|---|---|---|
| **SearXNG** | Gratis, self-host | Panduan lengkap di [`docs/SEARXNG.md`](docs/SEARXNG.md): Docker + Caddy (HTTPS otomatis + Basic Auth). Isi URL https dan login `user:sandi` di aplikasi. Kolom engine dikosongkan agar memakai engine bawaan instance, sama seperti saat SearXNG dibuka di browser. |
| **Wikipedia** | Gratis, tanpa API key | Pilih saja. Cocok sebagai mesin cadangan (hanya artikel ensiklopedia). |
| **Google — Serper.dev** | Kuota gratis saat daftar, lalu berbayar | Daftar di serper.dev, salin API key. |
| **Google / Bing — SerpApi** | Paket gratis bulanan, lalu berbayar | Daftar di serpapi.com; satu API key untuk Google dan Bing. |
| **Tavily** | Kredit gratis bulanan | Daftar di tavily.com. |
| **Brave Search** | Berbayar (ada kredit bulanan) | api-dashboard.search.brave.com. |

API resmi Bing Search sudah ditutup Microsoft (Agustus 2025), dan Google Custom Search JSON API tidak menerima pengguna baru serta berhenti 1 Januari 2027. Karena itu, hasil Google/Bing diambil lewat SearXNG, Serper, atau SerpApi. Kuota gratis tiap layanan bisa berubah, jadi cek halaman harga masing-masing.
