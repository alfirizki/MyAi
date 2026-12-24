# Catatan rilis

Format versi: `MAYOR.MINOR.PATCH` ([Semantic Versioning](https://semver.org/lang/id/)).
Naikkan **MINOR** untuk fitur baru, **PATCH** untuk perbaikan, **MAYOR** untuk perubahan yang butuh langkah manual.
Setiap rilis: ubah file `VERSION` dan tambahkan bagian baru di paling atas berkas ini. Dashboard → Pembaruan menampilkan catatan rilis di bawah.

## [1.34.0] - 2027-01-12

**Mesin dokumen JSON dengan pemeriksaan dan perbaikan otomatis untuk Excel, Word, dan PowerPoint.**

- AI tidak lagi menulis isi dokumen sebagai Markdown. AI menyerahkan penjelasan singkat dan satu blok `docspec` berisi JSON yang menjelaskan dokumen secara eksplisit. Blok JSON tidak tampil di chat; selama ditulis, chat hanya menampilkan "Menyusun spesifikasi dokumen…".
- **Excel (`SpecWorkbook`)**: kontrol penuh per sel.
  - Posisi tabel (`at`), rumus dengan penanda `{r}`, `{first}`/`{last}`, dan `{first:id}` untuk merujuk tabel lain, serta rujukan antar-sheet.
  - Sel bebas bergaya (title, label, kpi, input biru untuk asumsi, total), sel gabungan, format bersyarat, validasi data (daftar pilihan atau rentang angka), grafik dari tabel atau rentang sel, lebar kolom, dan pane beku.
  - Nilai rumus ikut disimpan, jadi pratinjau di HP langsung menampilkan angka.
- **Word dan PowerPoint**: blok JSON (heading, paragraf, daftar bertingkat, tabel, grafik, callout; atau slide dengan layout eksplisit: stats, chart, timeline, process, columns, cards, actions, quote, section, dan lainnya) diterjemahkan ke mesin desain yang sudah ada, termasuk tema, gaya, dan grafik asli.
- **Pemeriksaan otomatis setelah dirakit**:
  - Excel: setiap rumus dihitung untuk mencari `#DIV/0!`, `#REF!`, `#NAME?`, rumus yang ditolak, dan id tabel yang salah.
  - PowerPoint: slide terlalu padat, butir atau judul terlalu panjang, tabel terlalu besar, dan grafik tanpa angka.
  - Word: heading yang melompat level, bagian kosong, dan tabel terlalu lebar.
  - Temuan dikirim balik ke AI untuk diperbaiki (bawaan 2 putaran). Hasilnya dicatat di bawah jawaban, misalnya "2 masalah ditemukan dan sudah diperbaiki".
- Bila AI tidak menyerahkan JSON yang valid, mesin Markdown lama dipakai otomatis.
- Pengaturan baru di **Pengaturan sistem → AI & Riset web → Pembuatan dokumen**: aktif/nonaktif, jumlah putaran perbaikan, dan batas token dokumen (bawaan 12.000).
- KPI PowerPoint kini mengenali satuan berupa kata, misalnya "-3,2 poin | Prevalensi".

## [1.33.0] - 2027-01-11

**Chat bisa menambahkan sheet rekap/resume langsung ke file Excel yang dilampirkan.**

- Lampirkan file `.xlsx`/`.xls`, lalu minta misalnya "tambahkan sheet resume per distrik by noodle new/exist/wo type outdoor". AI membaca struktur file (baris header, kolom, nilai yang muncul) dan merancang tabel rekap. Aplikasi lalu menambahkan sheet baru ke **file asli** dan mengirimkannya untuk diunduh.
- Angka di sheet rekap memakai rumus `COUNTIFS`/`SUMIFS` yang merujuk data asli, jadi ikut berubah bila data diubah. Rekap memuat header dua tingkat (mis. status → type outdoor), baris total dan kolom total. Sheet dan rumus lain tidak diubah.
- Pratinjau angkanya tampil di chat. Bila AI gagal merancang rekap, chat tetap menjawab seperti biasa.
- **Perbaikan:** file Excel berisi rumus yang merujuk workbook lain (`[File.xlsx]Sheet1!A1`) atau fungsi yang tidak dikenal sebelumnya terbaca **kosong** seluruhnya. Sekarang nilai tersimpan di file yang dipakai, dan satu sheet bermasalah tidak lagi menggagalkan sheet lain.

## [1.32.1] - 2027-01-10

**SearXNG memakai engine cadangan bila engine bawaan server ditangguhkan.**

- Diagnosis dari produksi: engine bawaan server (google cse, duckduckgo) "terlalu banyak permintaan" atau kehabisan waktu, sementara di browser hasil datang dari engine lain (keenable, yahoo, bing) yang aktif lewat preferensi/cookie browser.
- Urutan percobaan kini: engine sesuai pengaturan → engine bawaan → bahasa auto → **engine cadangan** (`bing, yahoo, keenable, brave, mojeek, startpage, qwant, yandex, wikipedia`).
- Percobaan yang sudah kosong karena engine gagal tidak diulang untuk kueri berikutnya dalam chat yang sama, agar engine yang sedang ditangguhkan tidak makin dibebani.
- Pertanyaan tentang orang/lembaga: kata kunci pertama selalu nama polosnya (tanpa tambahan seperti "profil biografi").
- `docs/SEARXNG.md`: penjelasan engine di browser vs di server, dan cara mengaktifkan engine bawaan.

## [1.32.0] - 2027-01-09

**Riset mendalam, dan pencarian nama yang lebih andal.**

### Riset mendalam (baru)
Tekniknya diadaptasi dari repo riset AI populer (konsep, bukan kode): GPT Researcher, Stanford STORM, dzhng/deep-research, Jina node-DeepResearch, LangChain open_deep_research, dan MindSearch.
- **Dipicu** oleh kata "riset mendalam", "kajian", "laporan riset", "analisis mendalam", "studi literatur", "riset pasar", "deep research", dan sejenisnya.
- **Alur:** AI merencanakan 3–5 sub-pertanyaan dari sudut pandang berbeda → putaran 1 mencari semua sub-pertanyaan dan membaca 4 halaman teratas → AI menilai celah informasi dan menyusun kueri lanjutan → putaran 2 mencari celah itu → laporan bersitasi (ringkasan eksekutif, bagian per sub-pertanyaan, analisis lintas sumber, data yang bertentangan, keterbatasan, rekomendasi).
- Dibatasi maksimal ±75 detik, 3 putaran, dan 12 sumber agar aman di server kecil. Memakai ±2.000 token tambahan.
- Pengaturan baru di tab AI & Riset web: "Riset mendalam" dan "Putaran riset mendalam (1–3)".

### Instruksi skill Riset diperbarui
- Pertanyaan singkat (siapa/apa/berapa) dijawab langsung dalam 1–3 paragraf bersitasi; format laporan hanya untuk permintaan riset.
- Triangulasi sumber, utamakan sumber primer/resmi, tandai data yang bertentangan.
- Untuk orang: hanya informasi profesional yang tercantum di sumber.
- Migrasi `000029` memperbarui instruksi hanya bila admin belum mengubahnya.

### Pencarian lebih andal
- **SearXNG mencoba bahasa "auto"** (seperti di browser) bila `language=id-ID` tidak memberi hasil yang nyambung. Beberapa engine tidak mengembalikan apa-apa untuk id-ID.
- **Gelar akademik dibuang dari kata kunci** ("evis ritawani hasibuan, SST., M.Kes" → "evis ritawani hasibuan").
- **Diagnosis untuk admin:** bila hasil kosong, catatan di bawah jawaban admin memuat kata kunci dan langkah pencarian (engine, bahasa, jumlah hasil, engine yang tidak merespons).

## [1.31.1] - 2027-01-08

**Pertanyaan tentang orang, lembaga, atau tempat tertentu kini dicarikan di web.**

- Sebelumnya pencarian otomatis hanya untuk pertanyaan terkini (harga, berita, "sekarang"…). Pertanyaan seperti "siapa itu Evis Ritawani Hasibuan, S.ST., M.Kes" dijawab dari pengetahuan model, yang tidak memuat orang tersebut.
- Kini pencarian web dipicu oleh: "siapa itu/siapakah/kenal/profil/biodata/biografi …", nama dengan gelar akademik atau profesi (S.ST., M.Kes, S.Kom, dr., Prof., …), dan pertanyaan "apa itu/di mana/alamat" tentang nama berhuruf kapital (mis. "apa itu Institut Kesehatan Helvetia?").
- Pertanyaan pengetahuan umum ("siapa penemu bola lampu", "apa itu fotosintesis") tetap dijawab tanpa pencarian agar hemat kuota.

## [1.31.0] - 2027-01-07

**Pencarian web lebih pintar, dan Pengaturan sistem memakai tab.**

### Pencarian web
- **Kata kunci disusun AI dari percakapan.** Pertanyaan lanjutan seperti "berapa umurnya?" dilengkapi dengan nama orang yang dibahas sebelumnya. Kondisi terkini diberi tahun berjalan, dan pertanyaan majemuk dipecah menjadi 1–3 kueri. Bila AI gagal atau fitur dimatikan, aplikasi memakai kata kunci biasa. Memakai ±300 token model chat per pencarian.
- **Beberapa kueri digabung dan diurutkan:** relevansi dengan pertanyaan, muncul di lebih dari satu kueri, situs tepercaya (go.id, ac.id, Wikipedia, media nasional), dan kebaruan (untuk pertanyaan terkini, sumber 7 hari terakhir didahulukan).
- **Isi halaman teratas dibaca** (bawaan 3 halaman). Paragraf yang paling relevan dikirim ke AI, jadi jawaban tidak hanya berdasar cuplikan pendek. Unduhan dibatasi 600 KB per halaman dan total ±14 detik agar aman di server kecil; PDF dan berkas lain dilewati.
- Hasil pencarian yang sama disimpan sementara selama 10 menit.
- Di bawah daftar sumber kini tampil kata kunci yang dipakai ("Dicari: …") dan tanggal sumber bila ada.
- Pengaturan baru di tab **AI & Riset web**: "Kueri pencarian disusun AI" dan "Jumlah halaman teratas yang dibaca isinya" (0–5).

### Pengaturan sistem
- **Tab:** Umum, AI & Riset web, Pembayaran, Login & keamanan, Email & notifikasi, Layanan API, Sistem & backup. Tab terakhir diingat selama sesi browser.
- **Kolom pencarian** lintas tab (mis. "SMTP", "QRIS", "Telegram"): menampilkan bagian yang cocok, nama tabnya, dan menyorot kolom yang cocok.
- Tombol lompat ke tiap bagian di dalam tab, penanda status (titik hijau) pada tab, dan tanda **Belum disimpan** pada bagian yang isiannya diubah.

## [1.30.2] - 2027-01-06

**SearXNG memakai engine yang sama dengan saat dibuka di browser.**

- Engine SearXNG bawaan aplikasi kini **kosong**, artinya memakai engine bawaan instance. Sebelumnya aplikasi memaksa `google,bing,duckduckgo`, yang sering diblokir di IP server atau memberi hasil tidak nyambung, sementara di browser SearXNG memakai engine lain yang hasilnya benar.
- Migrasi otomatis mengosongkan pengaturan lama bila masih bernilai `google,bing,duckduckgo`. Isian yang sudah diubah admin tidak disentuh.
- Bila admin memaksa engine tertentu dan hasilnya tidak nyambung dengan pertanyaan, aplikasi otomatis mengulang dengan engine bawaan instance.

## [1.30.1] - 2027-01-05

**Hasil pencarian web lebih nyambung dengan pertanyaan.**

- **Kueri berbentuk kata kunci:** kata tanya dan pengisi (siapa, apa, berapa, nama, yang, adalah…) dibuang, dan "saat ini/sekarang" diganti tahun berjalan. Contoh: "siapa nama wakil presiden indonesia saat ini?" → "wakil presiden indonesia 2026". Sebelumnya mesin pencari mencocokkan kata "siapa" sehingga hasilnya halaman kamus.
- **Hasil yang tidak nyambung dibuang:** hasil yang tidak memuat kata inti pertanyaan tidak dikirim ke AI.
- **Wikipedia sebagai cadangan terakhir otomatis:** bila semua mesin yang diatur tidak memberi hasil yang nyambung, aplikasi mencari di Wikipedia (gratis).

## [1.30.0] - 2027-01-04

**Chat memakai pencarian web untuk informasi terkini, dan SearXNG lebih andal.**

- **Pencarian web otomatis untuk pertanyaan terkini:**
  - Sebelumnya pencarian hanya berjalan untuk kata kunci skill Riset ("cari di internet", "berita terbaru", dan sejenisnya). Pertanyaan seperti "harga emas hari ini" atau "siapa juara liga tadi malam" dijawab dari pengetahuan bawaan model.
  - Kini pertanyaan tentang harga, kurs, cuaca, jadwal, skor, berita, "siapa … sekarang", "hari ini", "terbaru", dan tahun berjalan otomatis memakai pencarian web.
  - Saat skill lain aktif (mis. PPT atau Word), hasil web ditambahkan sebagai konteks bila pertanyaannya jelas butuh data terkini.
  - Obrolan biasa tidak memicu pencarian.
- **Kueri pencarian lebih bersih:** kata perintah dan basa-basi dibuang ("tolong carikan … dong?" → "harga emas hari ini").
- **AI diarahkan mengutamakan hasil web:** untuk fakta terkini, hasil web didahulukan dibanding pengetahuan bawaan model, lengkap dengan waktu pengambilan (WIB) dan sitasi [n].
- **SearXNG lebih andal:**
  - Permintaan dikirim dengan header seperti peramban (Accept-Language, Accept-Encoding gzip, User-Agent), agar lolos limiter/bot detection SearXNG.
  - Bila engine yang dipilih (mis. Google) kosong karena IP server diblokir, aplikasi otomatis mencoba lagi dengan engine bawaan instance.
- **Pesan galat SearXNG menunjuk penyebab sebenarnya** (sebelumnya "menolak API key"): format JSON belum aktif (403), limiter (429), diblokir Cloudflare, perlu login (401), atau yang diterima halaman HTML.
- `docs/SEARXNG.md`: bagian baru "Pemecahan masalah".

## [1.29.0] - 2027-01-03

**Perpaduan warna sesuai permintaan pengguna (PPT, Word, Excel).**

- Pengguna cukup menulis di pesannya, misalnya:
  - "pakai warna hijau dan emas"
  - "kombinasi warna biru dongker + kuning"
  - "warna brand kami #0F4C81 dan #F2A900"
- Permintaan ini selalu dipakai dan mengalahkan `Tema:` yang ditulis AI. Warna yang ditolak ("jangan merah") diabaikan.
- Baris `Warna: utama, aksen` di Markdown juga dikenali: nama warna Indonesia/Inggris (±90 nama, termasuk "biru tua", "hijau tosca", "marun") atau kode hex.
  - `Warna:` hanya dianggap opsi bila isinya murni daftar warna, sehingga baris seperti "Warna: Merah, ukuran L" di isi dokumen tidak terpengaruh.
- **Warna pertama** dipakai untuk judul, grafik, dan latar. **Warna kedua** menjadi aksen: garis judul, kaki slide, lingkaran dekoratif, nomor bagian, agenda, dan seri grafik kedua.
- **Warna dijaga agar tetap terbaca:**
  - Warna yang terlalu terang untuk teks (mis. kuning) digelapkan otomatis; versi aslinya menjadi aksen.
  - Hitam atau dongker dipakai sebagai latar gelap.
  - Nomor pada lingkaran agenda memilih teks putih atau gelap sesuai kontras.
- Satu nama tema bawaan (mis. "Tema: hijau") tetap memakai palet bawaan yang sudah diselaraskan.

## [1.28.0] - 2027-01-02

**PPT: warna dan tampilan menyesuaikan topik.**

- **Warna sesuai topik:** dipilih dari seluruh isi deck, bukan hanya judul. Judul dan subjudul berbobot lebih.
  - 20 kelompok topik, misalnya kesehatan → teal, keuangan → biru, hukum dan logistik → navy, anak → oranye, properti → emas, kopi → cokelat, kecantikan → pink, teknologi → gelap.
  - Tema baru: `navy`, `pink`, `emas`, `cokelat` (total 12).
- **Gaya tampilan sesuai topik:** mengatur sampul, pembatas bagian, penutup, hiasan judul, kaki slide, dan huruf judul besar.
  - `modern`: bulatan.
  - `korporat`: panel tegas dan huruf Georgia.
  - `ceria`: latar terang, bulatan warna-warni, dan huruf Trebuchet.
  - `teknologi`: matriks titik.
  - `alam`: bukit lembut.
  - `elegan`: bingkai tipis, rata tengah, dan huruf Georgia.
- **Pilihan manual tetap menang:** `Tema: …` dan `Gaya: …`. Alias juga dikenali, misalnya `dongker`, `tosca`, `formal`, `mewah`.
- Pembuat Excel dan Word ikut memakai deteksi topik yang sama.
- Ukuran judul besar dihitung per kata sesuai lebar huruf gaya, sehingga tidak meluber atau menimpa subjudul.

## [1.27.0] - 2027-01-01

**Pembuat PPT lebih pintar: gaya deck laporan profesional dan diagram infografis.**

Dipelajari dari contoh deck laporan dan 13 template referensi. Polanya dibuat ulang dengan bentuk asli PowerPoint, tanpa menyalin gambar atau aset template.

- **Ringkasan KPI:** kartu KPI ringkas. Nilai yang ditebalkan (`- **Rp598 jt** | Realisasi`) menjadi kartu sorotan berwarna. Baris "Label: penjelasan" di bawahnya tampil sebagai baris rincian.
- **Grafik + panel samping:**
  - Tabel kedua di slide grafik tampil sebagai tabel rincian di samping grafik. Bisa juga kartu KPI, atau kotak penjelasan berjudul ("Cara membaca: …").
  - Donat menampilkan total di tengah.
  - "Plan/Target vs Actual" otomatis: rencana abu-abu, realisasi warna utama, dengan label nilai.
- **Tabel bergaya laporan:**
  - Kepala tabel gelap, garis tipis, baris Total tebal, angka rata kanan.
  - Lebar kolom menyesuaikan isi.
  - Kolom Selisih/Perubahan: kenaikan disorot.
- **Tata letak baru (dipilih otomatis):**
  - Proses: panah chevron, dari "Tahap 1: …".
  - Piramida dan corong: dari judul berisi kata piramida/corong.
  - Siklus.
  - Rekomendasi bernomor: dari judul berisi rekomendasi/langkah/yang perlu, atau 5–6 butir "Label: …".
  - Baris rincian.
  - Bisa juga dipaksa dengan `Layout: proses|piramida|corong|siklus|aksi|baris`.
- **Sumber data:** baris `Sumber: …` (per deck atau per slide) tampil di kaki slide.
- Panduan AI diperbarui: judul berupa insight berangka, alur laporan KPI → grafik + rincian → temuan → rekomendasi.
- Perbaikan:
  - Teks yang seharusnya rata tengah vertikal kini benar.
  - Ukuran huruf agenda seragam.
  - Butir "nilai | keterangan" tepat di bawah tabel tidak lagi terbaca sebagai baris tabel.

## [1.26.0] - 2026-12-31

**OCR lampiran di latar belakang: upload langsung selesai.**

- Upload gambar dan PDF hasil scan tidak lagi menunggu OCR. File langsung siap (±0,05 detik), dan chip lampiran menampilkan "membaca teks (OCR)…" sampai OCR selesai. PDF berteks dan file Office tetap diekstrak langsung karena cepat.
- Pesan boleh dikirim sebelum OCR selesai: server menunggu teksnya siap (status "Membaca teks lampiran (OCR)…"), sehingga AI tetap menerima isi lampiran.
- Andal bila pekerja gagal: yang belum diambil pekerja dikerjakan langsung saat pesan dikirim, pekerja yang macet lebih dari 5 menit diambil alih, dan cron `chatai:reconcile` menyelesaikan yang tertinggal.
- Endpoint baru `attachment_status`, perintah `php spark chatai:extract [id]`, migrasi `000026`.
- `.env`: `chatai.backgroundExtract = false` untuk kembali ke OCR langsung.
- Perbaikan tampilan: tombol hapus lampiran tidak lagi ikut berputar saat mengunggah.

## [1.25.5] - 2026-12-30

**Upload gambar/PDF scan lebih cepat.**

- OCR PDF hasil scan memproses beberapa halaman sekaligus sesuai jumlah inti CPU (1 thread per proses tesseract). PDF scan 3 halaman: 10,1 → 5,7 detik di server uji 4 inti; di HP 8 inti selisihnya lebih besar.
- `chatai:verify` menampilkan lama OCR dan jumlah inti CPU, dan memberi peringatan bila OCR lambat.
- README: panduan server kecil/Termux. Jalankan `PHP_CLI_SERVER_WORKERS=4 php spark serve` agar upload atau chat yang sedang diproses tidak membuat seluruh aplikasi menunggu.

## [1.25.4] - 2026-12-30

**Upload "Respons server bukan JSON (HTTP 500)".**

- Penjaga fatal error baru (`app/Bootstrap/fatal_guard.php`) dimuat sebelum framework. Saat PHP kehabisan memori atau waktu, penangan error framework bisa ikut gagal sehingga server hanya mengirim halaman 500 HTML. Kini request API selalu dijawab JSON dengan pesan jelas dan kode referensi, dan tercatat sebagai `[api-fatal]` di log. Pesan error PHP juga tidak lagi dicetak ke respons API.
- Upload lampiran dan pembuatan dokumen memperpanjang batas waktu ke 300 detik (server bawaan PHP/`spark serve` membatasi 30 detik; OCR di HP bisa lebih lama).
- Bila server perantara tetap mengirim halaman non-JSON, pesan error menampilkan cuplikan isinya agar penyebabnya terlihat.

## [1.25.3] - 2026-12-30

**Upload file error 500 di server memori kecil (Termux).**

- Proses berat (upload & ekstraksi lampiran, pembuatan dokumen, verifikasi, uji restore) otomatis menaikkan `memory_limit` PHP ke 512M bila batas server lebih kecil (bawaan Termux 128M). Atur lewat `.env`: `chatai.heavyMemoryLimit = 512M`.
- Ekstraksi Excel hanya memuat 2.000 baris × 100 kolom pertama, jadi sheet dengan area sangat luas tidak lagi menghabiskan memori.
- Error fatal pada request API (kehabisan memori, batas waktu) kini dijawab dengan pesan jelas dan **kode referensi**, dan tercatat di log sebagai `[api-fatal]`. Sebelumnya hanya tampil "Terjadi kesalahan (HTTP 500)".

## [1.25.2] - 2026-12-30

**Perbaikan untuk server dengan memori PHP 128 MB (mis. Termux/Android).**

- **Verifikasi sistem** (Audit & operasi → Jalankan verifikasi, `php spark chatai:verify`) error 500 / "Allowed memory size of 134217728 bytes exhausted": uji zip bomb membuat teks 60 MB di memori. Kini data uji ditulis bertahap ke disk lalu dikompres dari file, jadi memori tetap kecil.
- **Uji restore & backup** lebih hemat memori: verifikasi struktur membaca backup per potongan 1 MB, dan dumper PHP membatasi satu `INSERT` ±1 MB sehingga import uji restore tidak memuat pernyataan raksasa.
- CI menjalankan `chatai:verify` dengan `memory_limit=128M` agar regresi serupa ketahuan sebelum rilis.

## [1.25.1] - 2026-12-30

**Langkah pasca-update otomatis.** Tidak perlu lagi menjalankan `php spark migrate`, seeder, atau bersihkan cache secara terpisah.

- Perintah baru **`php spark chatai:upgrade`**: migrasi database, lengkapi data bawaan (seeder), catat checksum migrasi, dan bersihkan cache dalam satu langkah (`--skip-backup`, `--if-needed`). Bila ada migrasi baru, database di-backup dulu.
- **Updater Dashboard** kini memanggil `chatai:upgrade` (sebelumnya hanya migrasi), jadi seeder dan pembersihan cache ikut berjalan setiap update.
- **Otomatis setelah update manual** (`git pull`, salin zip, dsb.): request web pertama setelah file aplikasi berubah menjalankan `chatai:upgrade` sendiri (sekali saja, dikunci agar tidak berjalan ganda, dilewati saat mode pemeliharaan updater). Kegagalan dicatat di log dan Audit & operasi, lalu dicoba lagi setelah 5 menit. Matikan dengan `chatai.autoUpgrade = false` di `.env`.
- Bila kode lebih baru dari database, server kini menjawab **503 "migrasi tertunda"** dengan petunjuk, bukan error 500 umum.

## [1.25.0] - 2026-12-30

**Profil wajib, foto profil, verifikasi email, dan zona waktu WIB.** Jalankan `php spark migrate --all` (migrasi `000025`).

- **Profil wajib setelah mendaftar** (email maupun Google): jenis kelamin, negara tempat tinggal, provinsi, dan kabupaten/kota. Indonesia memakai daftar resmi Kemendagri 2025 (38 provinsi, 514 kab/kota, pilihan bertingkat); negara lain (249 negara) mengisi provinsi/negara bagian dan kota secara bebas. Sebelum lengkap, pengguna melihat layar **Lengkapi profil** dan aksi utama (chat, unggah, beli, API key, dll.) ditolak server dengan status 428. Akun admin tidak terkena. Data bisa diubah di Akun → Profil.
- **Foto profil**: unggah JPG/PNG/WebP maks. 5 MB; gambar diperiksa isi aslinya, orientasi EXIF dibetulkan, dipotong persegi dan disimpan ulang sebagai WebP 256 px di folder akun (`profile/`), sehingga metadata (lokasi GPS dll.) terbuang. Foto hanya bisa dilihat pemiliknya, anggota workspace yang sama, dan staf. Tampil di chat, Pengaturan akun, daftar anggota workspace, dan dashboard admin.
- **Email hanya bisa diganti admin**: pengguna melihat email sebagai baca-saja. Admin mengganti email di Dashboard → Pengguna (ikon amplop) dengan konfirmasi kata sandi admin; status verifikasi diulang, tautan lama dibatalkan, pemberitahuan dikirim ke email lama & baru, dan tercatat di audit log. Admin juga bisa **memverifikasi email secara manual**.
- **Verifikasi email wajib untuk daftar manual**: setelah mendaftar dengan email & kata sandi, akun baru belum bisa masuk sampai tautan verifikasi di email dibuka (layar "Cek email Anda" + kirim ulang tautan, jawaban sama untuk email tak terdaftar agar tidak bisa ditebak). Daftar/masuk dengan Google otomatis terverifikasi. Berlaku bila layanan email sudah dikonfigurasi; bisa dimatikan di Pengaturan sistem (`auth.require_email_verification`). Akun lama tidak terkunci.
- **Zona waktu WIB (GMT+7)** untuk semua waktu bisnis: batas bulan kuota & laporan token, grafik harian, tanggal di aplikasi (tertulis "WIB"), kwitansi PDF, email pengingat, pesan voucher, input jadwal voucher/pengumuman, dan tanggal yang diberikan ke AI. Database tetap menyimpan UTC.
- **Siklus token paket Free dimulai saat pemakaian pertama**: kuota Free tidak lagi direset tiap tanggal 1, tetapi tiap 1 bulan sejak token/lampiran pertama dipakai (tanggal 29–31 menyesuaikan akhir bulan). Workspace lama dijangkarkan ke pemakaian pertamanya. Paket berbayar tetap bulan kalender WIB. Dashboard, kotak kuota chat, dan Toko menampilkan tanggal reset.
- Tes baru: `tests/app/ProfilePeriodTest.php`, 19 cek tambahan di `modules_test.py`, alur verifikasi email di `flows_test.py`.

## [1.24.0] - 2026-12-29

**Fitur produk baru + pembuat Excel dan Word yang lebih pintar.** Jalankan `php spark migrate --all` (migrasi `000024`).

- **Excel (XLSX) lebih pintar** (`app/Libraries/Workbook.php`): angka, Rupiah, persen, dan tanggal (format Indonesia maupun Inggris) dikenali dan diberi format sel asli per kolom; nomor telepon/kode berawalan 0 tetap teks. **Kolom hasil** (Qty × Harga, selisih, rasio, jumlah) dikenali lalu diganti **rumus hidup**, baris **Total/Rata-rata** menjadi `SUM`/`AVERAGE`, dan rumus dari AI hanya boleh memakai fungsi daftar putih (tanpa `HYPERLINK`/`WEBSERVICE`/`INDIRECT`/DDE/tautan workbook lain). Header beku + filter, baris berselang, lebar kolom & bungkus teks otomatis, pengaturan cetak (muat 1 halaman lebar, header berulang, nomor halaman). **Grafik Excel asli** lewat baris `Grafik: kolom|batang|garis|area|pai|donat|tumpuk` sebelum tabel. `## Nama` membuat sheet baru; isi tanpa sheet dipecah otomatis (tabel ke sheet sendiri, teks ke sheet **Ringkasan**). 8 tema warna (`Tema: hijau`).
- **Word (DOCX) lebih pintar** (`app/Libraries/WordDocument.php`): blok judul dengan garis aksen warna tema, **daftar isi otomatis** untuk dokumen ≥ 4 bagian, header judul dokumen & footer "Halaman X dari Y", tabel penuh lebar (header berulang, angka rata kanan, baris berselang, baris Total tebal), **kotak info** (`> [!NOTE]`/`[!TIP]`/`[!WARNING]`/`[!IMPORTANT]` atau `> **Penting:** …`), **grafik Word asli** dari tabel + `Grafik: …`, daftar bertingkat, blok kode, pemisah halaman. Prompt skill **Office** diperbarui (diganti otomatis bila belum diubah admin).
- **Kuota penyimpanan per paket + masa simpan**: fitur paket `storage_mb` (Free 200 MB, Pro 5 GB, Business tanpa batas) dan `file_retention_days` (Free 90, Pro 365 hari). Unggahan/dokumen baru ditolak bila penuh (413), notifikasi saat ≥90%, meter di **Berkas saya**. Cron `chatai:retention` menghapus lampiran & dokumen AI yang melewati masa simpan (file basis pengetahuan proyek tidak ikut).
- **Personalisasi AI & memori** (Akun → Personalisasi AI): instruksi khusus "tentang saya" dan "gaya jawaban" ditambahkan ke setiap percakapan; **memori** lintas percakapan — tulis "Ingat bahwa …" di chat (disimpan otomatis + notifikasi) atau kelola manual (ubah/hapus/hapus semua). Bisa dimatikan pengguna atau admin.
- **Template prompt**: simpan perintah yang sering dipakai (tombol bookmark di kotak pesan, ketik `/` di awal pesan, atau "Simpan sebagai template" dari pesan sendiri); bagian `[kurung siku]` langsung terpilih untuk diisi.
- **Proyek percakapan + basis pengetahuan (RAG)**: kelompokkan percakapan ke proyek (warna, deskripsi, instruksi proyek). Unggah PDF/Word/Excel/PowerPoint/TXT/MD/CSV ke proyek; isinya dipecah dan dicari (FULLTEXT) lalu kutipan yang relevan disertakan otomatis saat bertanya di proyek. Uji pencarian, pindahkan percakapan antarproyek. Fitur paket `projects` (Free 3, Pro 50).
- **Peran staf granular**: selain Admin kini ada **Staf dukungan** (tiket, pengguna, pengumuman), **Staf keuangan** (pembayaran, billing, toko, laporan), dan **Moderator** (audit konten, pengumuman). Menu dashboard dan aksi API dibatasi per peran di server (`app/Libraries/Roles.php`).
- **Pengumuman + pusat notifikasi**: admin membuat pengumuman (level, audiens semua/free/berbayar/staf, jadwal tayang, tautan, kirim email opsional bertahap lewat cron). Pengguna melihat banner di chat dan ikon lonceng berisi notifikasi (balasan tiket, pembayaran diterima/ditolak, penyimpanan, webhook dinonaktifkan) dengan tanda belum dibaca.
- **Template email**: subjek & isi semua email otomatis (verifikasi, reset sandi, sandi diganti, undangan, pembayaran, balasan tiket, pengumuman) plus bingkai bersama dapat disunting dengan variabel `{{…}}`, pratinjau langsung, kirim uji, dan kembalikan bawaan (Dashboard → Template email).
- **Persetujuan cookie** di landing page dan aplikasi (teks dapat diubah, bisa dimatikan di Pengaturan sistem → Privasi & fitur AI).
- **Input suara & bacakan jawaban**: tombol mikrofon (dikte bahasa Indonesia, Web Speech API) dan tombol "Bacakan" per jawaban. `Permissions-Policy` kini mengizinkan `microphone=(self)`.
- **Webhook untuk pengguna API** (API & developer → Webhook): event `invoice.paid`, `subscription.updated`, `credit.low`, `api_key.created`, `api_key.revoked`; POST JSON bertanda tangan HMAC-SHA256 (`X-Webhook-Signature: t=…,v1=…`), coba ulang bertahap hingga 6 kali, riwayat pengiriman & kirim ulang, rotasi rahasia, nonaktif otomatis setelah 20 kegagalan. Fitur paket `webhooks` (Pro 5, Business 20). Pengiriman diproses cron `chatai:reconcile`.
- Tes baru: `tests/api/modules_test.py` (74 cek, ikut CI) dan `tests/unit/ModulesTest.php`.

## [1.23.0] - 2026-12-28

**Pembuat PPTX profesional.** Mesin presentasi ditulis ulang (`app/Libraries/Presentation.php`).

- **Grafik asli PowerPoint** (bukan gambar): kolom, batang, garis, area, pai, donat, dan bertumpuk. Data grafik ikut tersimpan sebagai lembar Excel di dalam file, jadi angkanya bisa diedit langsung di PowerPoint. Legenda, label nilai, garis bantu, dan format angka sudah ditata. Tabel angka otomatis menjadi grafik; jenisnya dipilih dari isi (donat untuk komposisi, garis untuk tren waktu, kolom untuk lainnya). Panel "Insight" muncul di samping grafik bila ada poin.
- **Tata letak otomatis per slide** menurut isi: sampul, agenda, pembatas bagian, poin, kartu (3–4 pilar), angka kunci/KPI, linimasa (hingga 8 tahap), perbandingan kolom, kutipan, tabel (kolom angka rata kanan, baris total disorot), grafik, dan penutup.
- **8 tema warna** (indigo, biru, hijau, teal, merah, oranye, ungu, gelap); dipilih otomatis dari topik atau lewat baris `Tema: ...`.
- Ukuran huruf menyesuaikan panjang isi; slide yang terlalu padat dipecah otomatis menjadi "(lanjutan)". Teks tidak keluar dari slide. Catatan pembicara (`> Catatan:`), nomor halaman, dan footer ditambahkan.
- Instruksi AI untuk format PPTX dan prompt skill **Presentasi** diperbarui: AI kini diarahkan memakai variasi tata letak, minimal satu slide KPI dan satu grafik bila ada data. Prompt bawaan di database diganti otomatis oleh migrasi, kecuali sudah diubah admin.
- Tes baru `tests/unit/PresentationTest.php` (pengurai, pemilihan tata letak, angka format Indonesia/Inggris, data grafik, validitas file PPTX beserta grafik dan data tertanamnya).

## [1.22.1] - 2026-12-27

Hasil audit menyeluruh.

- **Keamanan dependensi**: `phpoffice/phpspreadsheet` 4.5.0 memiliki 13 celah (1 kritis, 9 tinggi: SSRF, XXE, DoS). Diganti ke cabang 3.10.11 yang sudah ditambal (cabang 5.x belum bisa dipakai karena `phppresentation` membatasi ke ≤4). `composer audit` kini bersih.
- **Pembacaan Excel unggahan** dikunci ke pembaca XLSX/XLS sesuai ekstensi yang lolos validasi; file tidak lagi bisa diarahkan ke pembaca ODS/Gnumeric/HTML/SpreadsheetML yang rawan.
- **Perbaikan**: pilihan *Enkripsi SMTP: tanpa enkripsi* tidak pernah berlaku (selalu kembali ke TLS), sehingga server SMTP lokal/relay tanpa TLS tidak bisa dipakai.
- **Tampilan ponsel**: halaman Workspace dan Admin → Pembayaran tidak lagi melebar ke samping; tab pilihan bisa digeser.
- **Tes otomatis baru** `tests/api/flows_test.py` (134 cek, ikut CI): verifikasi email & reset sandi lewat SMTP tiruan, ganti sandi, 2FA + kode pemulihan, sesi perangkat, riwayat login, ekspor & hapus akun, workspace & undangan, judul/berbagi/umpan balik/streaming percakapan, invoice, tiket, serta aksi admin (pengguna, langganan, paket, skill, bukti bayar, provider, harga, kunci API, audit konten, backup, verifikasi). Cakupan aksi API naik dari ±66 menjadi 144 dari 146.
- Smoke test aman dijalankan berulang di database yang sama (kunci API uji lama dicabut otomatis).

## [1.22.0] - 2026-12-27

- **Folder pribadi per akun**: setiap pengguna punya folder sendiri (`writable/uploads/users/u{ID}/attachments` untuk lampiran, `.../documents` untuk dokumen & gambar hasil AI), sehingga file antar-akun tidak lagi tercampur dalam satu folder. File lama dipindahkan otomatis saat migrasi; selama belum terpindah, file tetap terbaca dari lokasi lama.
- **Halaman Berkas saya** (menu akun → Berkas saya): daftar semua file milik akun beserta ukuran, tanggal, dan percakapan asalnya; filter Diunggah / Dokumen AI / Gambar AI; pencarian; **unduh** dan **hapus** (satuan atau beberapa sekaligus); ringkasan pemakaian penyimpanan.
- Dokumen & gambar hasil AI kini diberi nama dari judul percakapan (mis. `laporan-penjualan-q3.pdf`), bukan `dokumen.pdf`.
- Hapus akun ikut menghapus seluruh folder pribadinya. Akun lain tidak bisa melihat, mengunduh, atau menghapus file milik akun lain.
- Tes otomatis memakai folder file terpisah agar tidak pernah menyentuh folder akun sungguhan.

## [1.21.0] - 2026-12-26

- **Audit konten (khusus admin)** di Dashboard → Audit konten: lihat isi chat dan prompt API **per pengguna** maupun **keseluruhan**, untuk menelusuri dugaan penyalahgunaan seperti kejahatan siber.
  - **Penanda otomatis**: prompt chat & API yang cocok dengan kata kunci indikasi kejahatan siber (phishing, ransomware, carding, keylogger, bypass OTP, SQL injection, dll.; daftar dapat diganti admin) ditandai tanpa memblokir pengguna, dengan status Terbuka/Ditinjau/Eskalasi/Diabaikan beserta catatan. Notifikasi dikirim ke admin (webhook/email/Telegram/WhatsApp), paling banyak sekali per pengguna per jam, tanpa isi prompt. Tombol pindai ulang 90 hari.
  - **Per pengguna**: penanda, semua percakapan (baca isi lengkap), arsip yang dihapus/diedit, prompt API, login terakhir, dan permintaan yang diblokir moderasi. **Ekspor bukti** (JSON).
  - **Pencarian** di seluruh isi chat, jawaban AI, prompt API, dan arsip, dengan filter tanggal.
  - **Arsip audit**: percakapan yang dihapus, diedit, atau ikut terhapus bersama akun disalin dan disimpan 90 hari (dapat diatur; 0 = nonaktif).
  - **Isi prompt & jawaban API** disimpan bersama riwayat permintaan (dapat dimatikan).
  - **Pengaman**: halaman hanya untuk admin, wajib membuka sesi audit dengan kata sandi + alasan (berlaku 60 menit), dan setiap akses (pengguna, percakapan, pencarian, ekspor, perubahan status) tercatat di audit log.
- Kebijakan Privasi bawaan diperbarui: pemeriksaan otomatis, peninjauan oleh admin, dan masa simpan arsip.

## [1.20.1] - 2026-12-25

- **Diagnosis IP asli** di Pengaturan sistem → Jaringan, IP & domain: daftar header proxy yang benar-benar diterima server (CF-Connecting-IP, X-Forwarded-For, CF-Ray, dll.), kesimpulan penyebab bila IP asli tidak terbaca (header dihapus Cloudflare/web server, proxy belum dipercaya, mode "Tanpa proxy"), serta tombol perbaikan sekali klik dan tombol periksa ulang.

## [1.20.0] - 2026-12-25

- **IP asli pengunjung di belakang Cloudflare Tunnel / Nginx**: aplikasi membaca `CF-Connecting-IP` atau `X-Forwarded-For` hanya bila koneksi datang dari proxy tepercaya (jaringan lokal seperti cloudflared, rentang IP Cloudflare, atau daftar admin). Header palsu dari luar diabaikan. Batas percobaan login, rate limit, audit log, dan sesi perangkat kini mencatat IP yang benar. Pengaturan baru **Jaringan, IP & domain** menampilkan IP yang terbaca.
- **API key lama `mai-` bisa dimatikan** dari Pengaturan sistem → Layanan API (jumlah kunci lama yang masih aktif ditampilkan).
- **Riwayat permintaan API** per kunci untuk pelanggan (termasuk request gagal: status, kode & pesan galat, model, token, biaya, durasi, IP, Request ID), dengan filter kunci & status. Admin melihat riwayat semua pengguna. Disimpan 30 hari (dapat diatur).
- **Grafik pemakaian harian** (7/30/90 hari; biaya, token, atau request) beserta ringkasan dan tabel per model.
- **Pengaturan per API key**: ubah kunci yang sudah ada, batas biaya per bulan (mode saldo), dan daftar IP/CIDR yang diizinkan.
- **Endpoint baru `/v1/responses`** (OpenAI Responses API: teks, gambar, function tools, JSON schema, streaming event `response.*`) dan **`/v1/completions`** (format lama `text_completion`, stream & non-stream). Teruji dengan SDK resmi OpenAI.
- **Backup ke luar server**: setiap backup otomatis disalin ke bucket S3-compatible (Cloudflare R2, AWS S3, Backblaze B2, MinIO) atau dikirim ke Telegram, dengan tombol uji.
- **Notifikasi Telegram & WhatsApp (Fonnte)** untuk gangguan sistem, bukti bayar baru, tiket, dan pembaruan; dapat dipilih jenis notifikasinya.
- **Domain tambahan** lewat `.env` `app.extraHostnames`: tautan email, Panduan API, dan login Google mengikuti domain yang sedang dibuka.

## [1.19.0] - 2026-12-24

- **Awalan API key baru `symdig-`**: kunci yang dibuat mulai versi ini berbentuk `symdig-` + 48 karakter hex. Kunci lama berawalan `mai-` **tetap berfungsi**, jadi aplikasi pelanggan yang sudah terpasang tidak perlu diubah. Panduan API ikut memakai awalan baru.
- **Desain baru halaman masuk & daftar** (`/auth`, `/auth/daftar`, lupa sandi, 2FA, reset sandi) yang sama dengan halaman publik: panel kiri navy dengan grid, jaringan saraf beranimasi, garis pindai, kursor terminal, dan demo chat yang "berpikir" lalu menjawab; kartu form dengan tab tersegmentasi, tombol biru menyala, huruf Space Grotesk / Inter / JetBrains Mono, mode terang & gelap. Tautan **Beranda** dan **Panduan API** ditambahkan. Animasi berhenti bila perangkat memakai *kurangi gerakan*.
- Font Schibsted Grotesk yang tidak dipakai lagi dihapus.

## [1.18.1] - 2026-12-24

- **Halaman publik Panduan API** di `/docs/api` (alias `/panduan-api`): cara memakai API `/v1` di **VS Code** (Cline, Roo Code, Kilo Code, Continue), **OpenCode**, **Hermes Agent**, **Cursor**, **Aider**, aplikasi chat (Open WebUI, Chatbox, Cherry Studio, LobeChat/LibreChat, n8n, dan lainnya), serta SDK Python & Node.js. Base URL dan nama model diisi otomatis dari data aplikasi; setiap blok kode punya tombol **Salin**; ada tabel cara mengatasi error 401/403/404/429/502.
- Tautan Panduan API ditambahkan di hero, bagian developer, dan footer landing page, serta di tab halaman legal/status.

## [1.18.0] - 2026-12-24

- **Desain baru halaman publik bernuansa teknologi & AI** (landing page, `/syarat`, `/privasi`, `/refund`, `/status`): dasar navy gelap atau slate terang, aksen biru elektrik dan cyan, grid titik, huruf Space Grotesk / Inter / JetBrains Mono (disimpan sendiri di `public/assets/fonts/`, lisensi OFL, aman untuk CSP).
- **Mode terang & gelap** dengan tombol matahari/bulan di menu atas. Pilihan disimpan dan sama dengan tema di aplikasi; bawaan mengikuti perangkat.
- **Animasi**: jaringan saraf berdenyut di belakang demo chat, garis pindai di hero, kursor terminal berkedip, demo chat yang "berpikir" lalu menjawab, bingkai menyala pada demo dan paket unggulan, pita kemampuan berjalan, respons streaming API yang muncul bertahap. Semua animasi berhenti bila perangkat memakai pengaturan *kurangi gerakan*.
- Landing page: lencana status di hero dan status Chat AI di tabel model diambil dari halaman Status (bukan angka tetap); baris angka berisi jumlah model, tarif token termurah, API `/v1`, dan harga paket termurah; bagian **Untuk developer** dengan contoh kode curl/python/node yang memakai URL dan nama model sebenarnya.
- Data skill dan format file tidak lagi ditampilkan di landing page.

## [1.17.0] - 2026-12-24

- **Markup harga otomatis**: harga jual model = modal provider × (1 + markup). Bawaan **20%** (Pengaturan sistem → Layanan API → *Markup harga jual*). Tombol **Markup** di Dashboard → Model menerapkan markup ke semua model yang punya harga modal.
- **Tarif Tokenku otomatis**: provider dengan URL `https://tokenku.cloud/v1` mengambil modal tiap model dari katalog publik Tokenku saat sinkron provider (atau lewat tombol Markup). Modal = tarif token saldo per 1 juta token × pengali model ÷ kurs isi saldo normal (3.000 token saldo per Rp1). Contoh pengali 2× → modal Rp666,67, jual Rp800 per 1 juta token. Model "Auto" memakai pengali tertinggi dari kisarannya.
- Bila katalog tarif gagal dibaca, harga dihitung dari modal yang tersimpan dan admin mendapat peringatan.

## [1.16.1] - 2026-12-24

- Halaman masuk & daftar (`/auth`, `/auth/daftar`, lupa sandi, 2FA, reset sandi) memakai gaya yang sama dengan halaman publik: panel kiri gelap dengan daftar fitur bergaris, form di atas dasar batu, tab bergaris, tombol bata, huruf Schibsted Grotesk; mode gelap ikut tombol tema. Tautan Syarat, Privasi, dan Status di kaki panel.

## [1.16.0] - 2026-12-24

- **Desain baru halaman publik** (landing page, `/syarat`, `/privasi`, `/refund`, `/status`): gaya "kantor perencanaan" dengan dasar warna batu, tinta hitam, dan aksen bata; tata letak bergaris seperti tabel; huruf Schibsted Grotesk yang disimpan sendiri di `public/assets/fonts/` (lisensi OFL, tanpa CDN, aman untuk CSP).
- Landing page: hero dengan jendela demo chat besar, baris angka (skill, model, format, harga mulai), fitur dalam daftar tab vertikal, skill dalam grid bergaris, **daftar model menjadi tabel** (bisa disaring, dicari, diurutkan termurah; di ponsel menjadi baris berlabel), kalkulator biaya, harga dengan paket unggulan berlatar gelap, FAQ dua kolom, CTA akhir dan footer penuh.
- Semua konten langsung tampil saat dibuka (tanpa animasi muncul saat digulir); mode gelap mengikuti perangkat; mendukung `prefers-reduced-motion` dan mode kontras tinggi.

## [1.15.0] - 2026-12-23

- **Nama model kustom**: admin bisa mengganti nama setiap model (ikon pensil di Dashboard → Model). Pelanggan hanya melihat nama ini di chat, riwayat, landing page, dan API `/v1` (sebagai ID model); ID asli provider disembunyikan dan hanya tampil untuk admin. Nama harus unik; kosongkan untuk kembali ke ID provider. Model baru dari sinkronisasi yang ID-nya bentrok dengan nama yang sudah ada diberi akhiran nama provider.
- **Halaman masuk pindah ke `/auth`** (daftar di `/auth/daftar`). URL lama `/masuk` dan `/daftar` dialihkan permanen (301), tautan verifikasi/reset email dan login Google tetap berfungsi. Tab Masuk/Daftar ikut mengubah URL.
- Baris model di Dashboard → Model lebih ringkas (pilihan jenis & cadangan tidak lagi melebar penuh).

## [1.14.0] - 2026-12-23

- **Halaman legal**: Syarat & Ketentuan, Kebijakan Privasi, dan Kebijakan Refund (`/syarat`, `/privasi`, `/refund`) dengan teks bawaan yang bisa diganti dari Pengaturan sistem. Ditautkan dari landing page dan formulir daftar.
- **Halaman status** publik `/status` (juga JSON): kondisi web, chat AI per provider, API, riset web, dan pembayaran, uptime 24 jam/7 hari, serta pengumuman gangguan dari admin.
- **Tiket bantuan**: menu akun → Bantuan & tiket untuk pelanggan, `/dashboard/tiket` untuk admin, balasan lewat email.
- **Refund invoice** oleh admin (penuh/sebagian, semua gateway): saldo, token, atau masa paket ditarik otomatis; kwitansi diberi cap REFUND.
- **Referral**: tautan `/?ref=KODE` per pengguna, komisi saldo API (persen) atau token bonus saat pembayaran teman lunas, ditarik bila direfund.
- **PPN & faktur**: profil penagihan workspace (nama, NPWP, alamat); kwitansi menampilkan DPP dan PPN bila diaktifkan.
- **API**: function calling (`tools`), `/v1/embeddings`, `/v1/images/generations` (harga per gambar), dan jenis model chat/embedding/gambar di Dashboard → Model.
- **Moderasi konten** untuk chat dan API (daftar bawaan, kata terlarang admin, opsional `/moderations` provider) dengan log penolakan.
- **Anti-robot**: Cloudflare Turnstile opsional, honeypot, dan penolakan email sekali pakai pada login/daftar/lupa sandi.
- Chat dengan pencarian web tidak lagi putus dengan "NetworkError": stream dimulai sebelum pencarian, ping keep-alive tiap 8 detik, dan percakapan dimuat ulang otomatis bila koneksi tetap terputus.

## [1.13.0] - 2026-12-22

- **QRIS otomatis lewat API DANA**: setiap invoice mendapat QRIS dinamis dari DANA Payment Gateway, lalu lunas otomatis tanpa unggah bukti. Paket aktif, dan token atau saldo masuk seketika.
  - Verifikasi pembayaran lewat notifikasi DANA (`/v1.0/debit/notify`, tanda tangan RSA), pengecekan status dari halaman invoice, dan cron `chatai:alert`.
  - QR kedaluwarsa dibuat ulang otomatis. Order DANA ikut dibatalkan saat invoice dibatalkan.
  - Pembayaran dengan nominal berbeda atau untuk invoice yang sudah ditutup dikirim ke kanal alert untuk diperiksa admin.
- Pengaturan sistem → **QRIS otomatis (API DANA)**: kredensial, tombol **Buat pasangan kunci** RSA, URL notifikasi siap salin, dan **Uji koneksi DANA**.
- Transfer bank (mis. **BCA**) tetap tersedia berdampingan, dengan bukti bayar dan konfirmasi admin. Daftar pembayaran admin menandai metode **QRIS DANA (otomatis)**.
- Perintah `php spark chatai:dana-check` dan panduan `docs/DANA.md`.

## [1.12.2] - 2026-12-21

- SearXNG: kolom **Login SearXNG** (Basic Auth `user:sandi`) agar instance SearXNG milik sendiri bisa dikunci dan tidak dipakai orang lain.
- Panduan `docs/SEARXNG.md`: memasang SearXNG di server Linux terpisah (Docker + Caddy dengan HTTPS otomatis dan kata sandi), lalu menyambungkannya ke aplikasi.

## [1.12.1] - 2026-12-21

- Chat: bila pesan meminta pencarian web tetapi pencarian tidak bisa dipakai (mesin pencari belum diatur, gagal, kuota riset habis, atau tanpa hasil), jawaban kini diberi catatan "Jawaban dibuat tanpa sumber web terkini". Admin melihat penyebabnya, pengguna biasa melihat pesan umum.
- Tes integrasi alur chat → pencarian web → sumber di jawaban, termasuk mesin cadangan.

## [1.12.0] - 2026-12-21

- Mesin pencari skill Riset bertambah: **Google** (lewat Serper.dev atau SerpApi), **Bing** (lewat SerpApi), dan **Wikipedia** (gratis, tanpa API key), di samping SearXNG, Tavily, dan Brave.
- SearXNG kini bisa diatur engine-nya (bawaan `google,bing,duckduckgo`): pilihan gratis tanpa API key untuk hasil Google & Bing.
- **Mesin pencari cadangan**: dipakai otomatis bila mesin utama gagal (kunci salah, kuota habis) atau tidak memberi hasil.
- API key terpisah per mesin pencari, pengaturan negara hasil pencarian, dan tombol **Uji pencarian** di Pengaturan sistem → Riset web.

## [1.11.0] - 2026-12-18

- Versi aplikasi: file `VERSION` dan catatan rilis ini, ditampilkan di Dashboard → Pembaruan (versi terpasang → versi baru), menu pengguna, dan footer.
- Nama aplikasi dan slogan dapat diubah dari Pengaturan sistem → Aplikasi (judul halaman, landing page, email, PWA, dokumen, kwitansi).
- Fitur paket baru **Pilih model**: paket Free memakai model otomatis; Pro & Business dapat memilih model. Diatur per paket di Billing.
- Paket tanpa **Akses API** tidak dapat membuat atau memakai API key, termasuk pada mode bayar per token.
- Landing page baru yang interaktif: harga bulanan/tahunan, daftar model beserta harga token, kalkulator biaya, paket token, penjelasan fitur per tab, dan demo chat animasi — semuanya dari data yang diatur admin.

## [1.10.0] - 2026-12-18

- Dasbor member (`/?view=dasbor`): paket, sisa token, grafik pemakaian 30 hari, kuota fitur, percakapan terakhir, tagihan, dan status API.
- Kotak kuota di sidebar chat menampilkan kuota token paket workspace.

## [1.9.0] - 2026-12-18

- Voucher dengan batas waktu dan batas pemakaian, kwitansi PDF, pengingat email, dan tes otomatis (PHPUnit + CI GitHub Actions).

## [1.8.0] - 2026-12-18

- Toko: paket langganan, paket token, dan saldo API.

## [1.7.0] - 2026-12-18

- Pembaruan aplikasi dari GitHub dengan notifikasi dan update sekali klik.

## [1.6.0] - 2026-12-18

- Harga per token per model dan saldo API prabayar.

## [1.5.0] - 2026-12-18

- Layanan API AI kompatibel OpenAI (`/v1`) dengan API key pelanggan.

## [1.4.0] - 2026-12-18

- Skill dan format file dipilih otomatis dari isi pesan.

## [1.3.0] - 2026-12-18

- Login Google, hapus provider, dan edit pesan.

## [1.2.0] - 2026-12-18

- Pembayaran QRIS DANA & transfer bank dengan verifikasi admin.

## [1.1.0] - 2026-12-18

- Chat: stop, buat ulang, edit, pilih model, failover, umpan balik, ekspor.

## [1.0.0] - 2026-12-18

- Rilis pertama: CodeIgniter 4 + JavaScript + MariaDB.
