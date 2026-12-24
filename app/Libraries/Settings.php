<?php

namespace App\Libraries;

/**
 * Pengaturan sistem yang dapat diubah admin dari UI (tabel `settings`).
 * Nilai rahasia dienkripsi (CI4 Encrypter) dan tidak pernah dikirim kembali ke browser.
 * Nilai di sini menimpa .env bila diisi.
 */
final class Settings
{
    /** Batas panjang khusus untuk teks yang tampil di judul, header, dan email. */
    /** Teks panjang multi-baris (Markdown halaman legal). */
    public const LONG_TEXT = ['legal.terms' => 30000, 'legal.privacy' => 30000, 'legal.refund' => 30000];

    public const MAX_LENGTH = ['privacy.cookie_text' => 300, 'app.name' => 40, 'app.tagline' => 160, 'research.country' => 2, 'research.searxng_engines' => 200];

    /** key => [label, type(text|secret|bool|int|select), default, options?] */
    public const SCHEMA = [
        'app.name'                    => ['Nama aplikasi', 'text', ''],
        'app.tagline'                 => ['Slogan (judul landing page & meta deskripsi)', 'text', ''],
        'app.registration_open'       => ['Registrasi publik dibuka', 'bool', true],
        'auth.require_email_verification' => ['Wajib verifikasi email sebelum login untuk pendaftaran manual (Google otomatis terverifikasi; aktif hanya bila layanan email sudah dikonfigurasi)', 'bool', true],
        'app.support_email'           => ['Email kontak (ditampilkan di landing page)', 'text', ''],
        'auth.google_client_id'       => ['Google OAuth Client ID', 'text', ''],
        'auth.google_client_secret'   => ['Google OAuth Client Secret', 'secret', ''],
        'mail.host'                   => ['SMTP host', 'text', ''],
        'mail.port'                   => ['SMTP port', 'int', 587],
        'mail.crypto'                 => ['Enkripsi SMTP', 'select', 'tls', ['tls', 'ssl', '']],
        'mail.user'                   => ['SMTP username', 'text', ''],
        'mail.pass'                   => ['SMTP password', 'secret', ''],
        'mail.from_email'             => ['Email pengirim', 'text', ''],
        'mail.from_name'              => ['Nama pengirim', 'text', ''],
        'billing.gateway'             => ['Metode pembayaran', 'select', 'manual', ['manual', 'midtrans', 'none']],
        'billing.qris_payload'        => ['QRIS statis (unggah gambar QR DANA atau tempel teksnya)', 'textarea', ''],
        'billing.dana_enabled'        => ['QRIS otomatis lewat API DANA (lunas otomatis tanpa bukti bayar)', 'bool', false],
        'billing.dana_env'            => ['Lingkungan DANA', 'select', 'sandbox', ['sandbox', 'production']],
        'billing.dana_merchant_id'    => ['DANA Merchant ID', 'text', ''],
        'billing.dana_client_id'      => ['DANA Client ID (X-PARTNER-ID)', 'text', ''],
        'billing.dana_store_id'       => ['DANA Store ID / Shop ID (externalStoreId, wajib untuk QRIS)', 'text', ''],
        'billing.dana_mcc'            => ['Merchant Category Code (MCC) dari DANA', 'text', '5734'],
        'billing.dana_private_key'    => ['Kunci privat merchant (RSA, untuk signature)', 'secret', ''],
        'billing.dana_merchant_public_key' => ['Kunci publik merchant (unggah ke dashboard DANA)', 'textarea', ''],
        'billing.dana_public_key'     => ['Kunci publik DANA (dari dashboard DANA, untuk verifikasi notifikasi)', 'textarea', ''],
        'billing.dana_qr_minutes'     => ['Masa berlaku QRIS DANA (menit)', 'int', 60],
        'security.turnstile_site_key' => ['Cloudflare Turnstile — Site key', 'text', ''],
        'security.turnstile_secret'   => ['Cloudflare Turnstile — Secret key', 'secret', ''],
        'security.proxy_mode'         => ['Sumber IP asli pengunjung', 'select', 'auto', ['auto', 'cloudflare', 'forwarded', 'none']],
        'security.trusted_proxies'    => ['Proxy tepercaya tambahan (IP/CIDR, satu per baris)', 'textarea', ''],
        'security.blocked_email_domains' => ['Domain email yang ditolak saat daftar (selain daftar email sekali pakai bawaan)', 'textarea', ''],
        'moderation.enabled'          => ['Moderasi konten aktif (chat & API)', 'bool', true],
        'moderation.blocklist'        => ['Kata/frasa terlarang tambahan (satu per baris)', 'textarea', ''],
        'moderation.provider_check'   => ['Cek juga lewat endpoint /moderations provider', 'bool', false],
        'moderation.model'            => ['Model moderasi provider', 'text', 'omni-moderation-latest'],
        'moderation.provider_id'      => ['Provider moderasi (ID; 0 = provider model default)', 'int', 0],
        'audit.keywords'              => ['Kata kunci indikasi kejahatan siber (satu per baris; kosong = daftar bawaan)', 'textarea', ''],
        'audit.archive_days'          => ['Simpan salinan percakapan yang dihapus pengguna (hari; 0 = tidak disimpan)', 'int', 90],
        'audit.flag_alert'            => ['Kirim notifikasi saat ada prompt yang ditandai', 'bool', true],
        'audit.flag_days'             => ['Simpan penanda audit (hari)', 'int', 365],
        'api.store_prompts'           => ['Simpan isi prompt & jawaban API untuk audit', 'bool', true],
        'referral.enabled'            => ['Program referral aktif', 'bool', false],
        'referral.reward_type'        => ['Bentuk komisi referral', 'select', 'credit', ['credit', 'tokens']],
        'referral.percent'            => ['Komisi saldo API (% dari pembayaran)', 'int', 10],
        'referral.max_reward'         => ['Komisi maksimal per pembayaran (Rp; 0 = tanpa batas)', 'int', 0],
        'referral.tokens'             => ['Komisi token per pembayaran (bila bentuk = token)', 'int', 50000],
        'referral.first_only'         => ['Komisi hanya untuk pembayaran pertama pengguna yang diajak', 'bool', true],
        'billing.tax_enabled'         => ['Tampilkan PPN di kwitansi/faktur (harga dianggap sudah termasuk PPN)', 'bool', false],
        'billing.tax_rate'            => ['Tarif PPN (%)', 'int', 11],
        'billing.seller_npwp'         => ['NPWP penjual', 'text', ''],
        'legal.terms'                 => ['Syarat & Ketentuan (Markdown; kosong = teks bawaan)', 'textarea', ''],
        'legal.privacy'               => ['Kebijakan Privasi (Markdown; kosong = teks bawaan)', 'textarea', ''],
        'legal.refund'                => ['Kebijakan Refund (Markdown; kosong = teks bawaan)', 'textarea', ''],
        'status.level'                => ['Status layanan saat ini', 'select', 'none', ['none', 'minor', 'major', 'maintenance']],
        'status.notice'               => ['Pengumuman di halaman status (insiden / pemeliharaan)', 'textarea', ''],
        'billing.bank_accounts'       => ['Rekening transfer — satu per baris: Bank | Nomor | Atas nama', 'textarea', ''],
        'billing.unique_code'         => ['Tambahkan kode unik 3 digit pada nominal (mudah dicocokkan)', 'bool', true],
        'billing.payment_hours'       => ['Batas waktu pembayaran manual (jam)', 'int', 48],
        'billing.manual_instructions' => ['Catatan pembayaran untuk pelanggan', 'textarea', ''],
        'billing.midtrans_server_key' => ['Midtrans server key', 'secret', ''],
        'billing.midtrans_client_key' => ['Midtrans client key', 'text', ''],
        'billing.midtrans_production' => ['Midtrans mode produksi (bukan sandbox)', 'bool', false],
        'billing.yearly_discount_pct' => ['Diskon langganan tahunan (%)', 'int', 15],
        'billing.business_name'       => ['Nama usaha (di kwitansi)', 'text', ''],
        'billing.business_address'    => ['Alamat / kontak usaha (di kwitansi)', 'textarea', ''],
        'billing.reminders'           => ['Kirim email pengingat (paket & token hampir habis, paket berakhir)', 'bool', true],
        'billing.reminder_days'       => ['Kirim pengingat berapa hari sebelum berakhir', 'int', 3],
        'research.provider'           => ['Mesin pencari utama', 'select', 'none', Research::PROVIDERS],
        'research.fallback'           => ['Mesin pencari cadangan (dipakai bila yang utama gagal atau kosong)', 'select', 'none', Research::PROVIDERS],
        'research.url'                => ['URL SearXNG (mis. https://search.contoh.id)', 'text', ''],
        'research.searxng_auth'       => ['Login SearXNG (Basic Auth, format user:sandi; opsional)', 'secret', ''],
        'research.smart_query'        => ['Kueri pencarian disusun AI (paham konteks percakapan)', 'bool', true],
        'research.read_pages'         => ['Jumlah halaman teratas yang dibaca isinya (0 = hanya cuplikan)', 'int', 3],
        'research.deep_enabled'       => ['Riset mendalam (beberapa putaran pencarian untuk permintaan riset/kajian)', 'bool', true],
        'research.deep_rounds'        => ['Putaran riset mendalam (1–3)', 'int', 2],
        'office.spec_engine'          => ['Mesin dokumen JSON untuk Excel, Word, dan PowerPoint', 'bool', true],
        'office.spec_repairs'         => ['Putaran perbaikan otomatis dokumen (0–3)', 'int', 2],
        'office.max_tokens'           => ['Batas token jawaban saat membuat dokumen Office', 'int', 12000],
        'research.searxng_engines'    => ['Engine SearXNG (dipisah koma; kosong = bawaan instance, disarankan)', 'text', ''],
        'research.key'                => ['API key Tavily', 'secret', ''],
        'research.key_serper'         => ['API key Serper.dev (hasil Google)', 'secret', ''],
        'research.key_serpapi'        => ['API key SerpApi (hasil Google & Bing)', 'secret', ''],
        'research.key_brave'          => ['API key Brave Search', 'secret', ''],
        'research.country'            => ['Negara hasil pencarian (kode 2 huruf)', 'text', 'id'],
        'research.max_results'        => ['Jumlah sumber per riset', 'int', 6],
        'image.model'                 => ['Model gambar (upstream, mis. gpt-image-1 / dall-e-3)', 'text', ''],
        'image.provider_id'           => ['Provider untuk gambar (ID; kosong = provider model utama)', 'int', 0],
        'image.size'                  => ['Ukuran gambar', 'select', '1024x1024', ['1024x1024', '1024x1536', '1536x1024', '512x512']],
        'api.enabled'                 => ['Layanan API publik (/v1, OpenAI-compatible) aktif', 'bool', true],
        'api.rpm'                     => ['Batas request per menit per API key (bawaan)', 'int', 60],
        'api.concurrency'             => ['Maks request paralel per API key', 'int', 4],
        'api.max_keys'                => ['Maks API key aktif per pengguna', 'int', 10],
        'api.max_output_tokens'       => ['Maks token keluaran per request API', 'int', 4096],
        'api.billing_mode'            => ['Cara penagihan API', 'select', 'quota', ['quota', 'credit']],
        'billing.markup_percent'      => ['Markup harga jual dari modal provider (%)', 'int', 20],
        'billing.markup_auto'         => ['Hitung harga jual otomatis dari modal saat sinkron tarif provider', 'bool', true],
        'api.accept_legacy_keys'      => ['Terima API key lama berawalan mai-', 'bool', true],
        'api.log_days'                => ['Simpan riwayat permintaan API (hari)', 'int', 30],
        'api.topup_min'               => ['Top up saldo minimum (Rp)', 'int', 10000],
        'api.topup_max'               => ['Top up saldo maksimum per invoice (Rp)', 'int', 10000000],
        'api.low_balance_rp'          => ['Kirim webhook credit.low bila saldo API di bawah (Rp)', 'int', 10000],
        'privacy.cookie_banner'       => ['Tampilkan banner persetujuan cookie', 'bool', true],
        'privacy.cookie_text'         => ['Teks banner cookie (kosong = teks bawaan)', 'text', ''],
        'ai.memory_enabled'           => ['Fitur memori & instruksi khusus AI aktif', 'bool', true],
        'ai.voice_enabled'            => ['Input suara & "Bacakan" di chat aktif', 'bool', true],
        'update.github_token'         => ['Token GitHub untuk pembaruan (fine-grained, Contents: Read-only)', 'secret', ''],
        'update.auto_check'           => ['Cek pembaruan otomatis (tiap 6 jam saat admin membuka dashboard)', 'bool', true],
        'alerts.webhook_url'          => ['Webhook alert (Slack/Discord/Telegram-compatible JSON)', 'secret', ''],
        'alerts.email'                => ['Email penerima alert', 'text', ''],
        'alerts.telegram_bot_token'   => ['Token bot Telegram (dari @BotFather)', 'secret', ''],
        'alerts.telegram_chat_id'     => ['Chat ID Telegram penerima (pribadi/grup)', 'text', ''],
        'alerts.whatsapp_token'       => ['Token WhatsApp Fonnte (fonnte.com)', 'secret', ''],
        'alerts.whatsapp_target'      => ['Nomor WhatsApp penerima (mis. 08123456789; pisah koma)', 'text', ''],
        'alerts.events'               => ['Kirim notifikasi untuk', 'select', 'all', ['all', 'ops', 'business']],
        'backup.remote'               => ['Salin backup ke luar server', 'select', 'none', ['none', 's3', 'telegram']],
        'backup.s3_endpoint'          => ['Endpoint S3 (R2/S3/B2/MinIO, mis. https://<akun>.r2.cloudflarestorage.com)', 'text', ''],
        'backup.s3_region'            => ['Region S3', 'text', 'auto'],
        'backup.s3_bucket'            => ['Nama bucket', 'text', ''],
        'backup.s3_prefix'            => ['Folder di bucket', 'text', 'chatai-backup/'],
        'backup.s3_access_key'        => ['Access key ID', 'text', ''],
        'backup.s3_secret_key'        => ['Secret access key', 'secret', ''],
        'metrics.token'               => ['Token endpoint /metrics (Prometheus)', 'secret', ''],
    ];

    private static ?array $cache = null;

    private static function load(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            try {
                foreach (db_connect()->table('settings')->get()->getResultArray() as $row) {
                    self::$cache[$row['key']] = $row;
                }
            } catch (\Throwable) {
                // tabel belum dimigrasi
            }
        }

        return self::$cache;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = self::load()[$key] ?? null;
        $schema = self::SCHEMA[$key] ?? null;
        // Pilihan kosong yang memang tersedia (mis. "Enkripsi SMTP: tanpa enkripsi") adalah nilai yang disengaja,
        // bukan "belum diisi", jadi jangan diganti nilai bawaan.
        if ($row && $row['value'] === '' && ($schema[1] ?? '') === 'select' && in_array('', $schema[3] ?? [], true)) {
            return '';
        }
        if (! $row || $row['value'] === null || $row['value'] === '') {
            return $default ?? ($schema[2] ?? null);
        }
        $value = (int) $row['is_secret'] === 1 ? (Secrets::decrypt($row['value']) ?? '') : $row['value'];

        return match ($schema[1] ?? 'text') {
            'bool' => $value === '1',
            'int' => (int) $value,
            default => $value,
        };
    }

    public static function set(string $key, mixed $value, ?int $actor = null): void
    {
        $schema = self::SCHEMA[$key] ?? throw new ApiException('Pengaturan tidak dikenal: ' . $key, 422);
        $type = $schema[1];
        if ($type === 'bool') {
            $value = filter_var($value, FILTER_VALIDATE_BOOL) ? '1' : '0';
        } elseif ($type === 'int') {
            $value = (string) max(0, (int) $value);
        } elseif ($type === 'select') {
            $value = (string) $value;
            if (! in_array($value, $schema[3], true)) {
                throw new ApiException('Nilai tidak valid untuk ' . $schema[0] . '.', 422);
            }
        } else {
            $value = trim((string) $value);
            $max = self::LONG_TEXT[$key] ?? self::MAX_LENGTH[$key] ?? 2000;
            if (mb_strlen($value) > $max) {
                throw new ApiException($schema[0] . ' maksimal ' . $max . ' karakter.', 422);
            }
            if (isset(self::MAX_LENGTH[$key]) && preg_match('/[\x00-\x1f\x7f<>]/u', $value)) {
                throw new ApiException($schema[0] . ' tidak boleh berisi baris baru atau tanda < >.', 422);
            }
        }
        $secret = $type === 'secret';
        $stored = $secret && $value !== '' ? Secrets::encrypt($value) : $value;
        $db = db_connect();
        $data = ['value' => $stored, 'is_secret' => $secret ? 1 : 0, 'updated_by' => $actor, 'updated_at' => Util::now()];
        if ($db->table('settings')->where('key', $key)->countAllResults()) {
            $db->table('settings')->where('key', $key)->update($data);
        } else {
            $db->table('settings')->insert($data + ['key' => $key]);
        }
        self::$cache = null;
    }

    /** Untuk UI admin: rahasia hanya ditandai terisi/tidak. */
    public static function forAdmin(): array
    {
        $out = [];
        foreach (self::SCHEMA as $key => $s) {
            $row = self::load()[$key] ?? null;
            $item = ['key' => $key, 'label' => $s[0], 'type' => $s[1], 'options' => $s[3] ?? null, 'updated_at' => $row['updated_at'] ?? null];
            if ($s[1] === 'secret') {
                $item['has_value'] = $row && $row['value'] !== null && $row['value'] !== '';
                $item['value'] = '';
            } else {
                $item['value'] = self::get($key);
            }
            $out[] = $item;
        }

        return $out;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}
