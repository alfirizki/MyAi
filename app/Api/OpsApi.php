<?php

namespace App\Api;

use App\Libraries\Alerts;
use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Backup;
use App\Libraries\Mailer;
use App\Libraries\Metrics;
use App\Libraries\Ops;
use App\Libraries\RateLimiter;
use App\Libraries\SelfTest;
use App\Libraries\Settings;
use App\Libraries\Util;
use Config\ChatAI;

/** Operasi produksi dari dashboard admin: pengaturan sistem, metrik, backup, uji restore, verifikasi, alert, kesiapan. */
class OpsApi extends BaseApi
{
    public function settingsGet(): array
    {
        $this->user();

        return ['settings' => Settings::forAdmin(), 'mail' => Mailer::status() + ['source' => Mailer::config()['source']],
            'notify_url_midtrans' => rtrim(base_url(), '/') . '/webhooks/midtrans', 'notify_url_dana' => \App\Libraries\Dana::notifyUrl(), 'google_redirect_uri' => \App\Libraries\GoogleAuth::redirectUri(), 'restore_test_database' => config(ChatAI::class)->restoreTestDatabase,
            'ip_info' => \App\Libraries\Util::ipInfo() + ['headers' => \App\Libraries\Util::proxyHeaders()], 'legacy_keys' => \App\Libraries\ApiKeys::legacyActiveCount(),
            'hosts' => ['base' => rtrim(config('App')->baseURL, '/'), 'extra' => config('App')->allowedHostnames, 'current' => rtrim(base_url(), '/')]];
    }

    /** Uji mesin pencari dari Pengaturan sistem (satu mesin, tanpa cadangan). */
    public function researchTest(): array
    {
        $this->user();
        $provider = $this->str('provider', 30);
        $query = trim($this->str('query', 200)) ?: 'berita teknologi terbaru';
        $start = microtime(true);
        $sources = \App\Libraries\Research::searchWith($provider, $query);

        return ['provider' => $provider, 'label' => \App\Libraries\Research::LABELS[$provider] ?? $provider, 'query' => $query,
            'count' => count($sources), 'ms' => (int) round((microtime(true) - $start) * 1000), 'sources' => array_slice($sources, 0, 5)];
    }

    /** Buat pasangan kunci RSA merchant untuk DANA: privat disimpan terenkripsi, publik untuk diunggah ke dashboard DANA. */
    public function danaKeygen(): array
    {
        $admin = $this->user();
        if (Settings::get('billing.dana_private_key') !== '' && ! $this->bool('replace')) {
            throw new ApiException('Kunci privat DANA sudah ada. Membuat kunci baru mengharuskan Anda mengunggah ulang kunci publik ke dashboard DANA.', 409, ['field' => 'replace']);
        }
        [$private, $public] = \App\Libraries\Dana::generateKeyPair();
        Settings::set('billing.dana_private_key', $private, (int) $admin['id']);
        Settings::set('billing.dana_merchant_public_key', $public, (int) $admin['id']);
        Audit::log((int) $admin['id'], 'billing.dana_keygen', 'settings', null, []);

        return ['ok' => true, 'public_key' => $public, 'settings' => Settings::forAdmin()];
    }

    /**
     * Uji koneksi & tanda tangan ke DANA tanpa membuat transaksi: cek status referensi yang tidak ada.
     * "Transaksi tidak ditemukan" berarti kunci, Client ID, dan Merchant ID diterima DANA.
     */
    public function danaTest(): array
    {
        $admin = $this->user();
        RateLimiter::limit('dana_test', (string) $admin['id'], 10, 600);
        if (! \App\Libraries\Dana::configured()) {
            throw new ApiException('Lengkapi dan simpan dulu: aktifkan QRIS DANA, Merchant ID, Client ID, Shop ID, dan kunci privat.', 422);
        }
        $start = microtime(true);
        $res = \App\Libraries\Dana::call(\App\Libraries\Dana::PATH_QUERY, [
            'originalPartnerReferenceNo' => 'TEST-' . strtoupper(Util::token(4)), 'serviceCode' => '54', 'merchantId' => (string) Settings::get('billing.dana_merchant_id'),
        ]);
        $code = (string) ($res['responseCode'] ?? '');
        $ok = $code === '2005500' || str_starts_with($code, '404');

        return ['ok' => $ok, 'code' => $code, 'message' => mb_substr((string) ($res['responseMessage'] ?? ''), 0, 200),
            'env' => Settings::get('billing.dana_env'), 'ms' => (int) round((microtime(true) - $start) * 1000)];
    }

    /** 100 permintaan terakhir yang ditolak moderasi. */
    public function moderationEvents(): array
    {
        $this->user();
        $rows = $this->db->table('moderation_events e')->select('e.created_at, e.source, e.category, e.excerpt, u.email')
            ->join('users u', 'u.id = e.user_id', 'left')->orderBy('e.id', 'DESC')->limit(100)->get()->getResultArray();

        return ['events' => $rows];
    }

    public function settingsSave(): array
    {
        $admin = $this->user();
        $values = $this->input['values'] ?? [];
        $values = is_array($values) ? $values : [];
        if (! $values && empty($this->input['clear'])) {
            throw new ApiException('Tidak ada perubahan.', 422);
        }
        $changed = [];
        foreach ($values as $key => $value) {
            if (! isset(Settings::SCHEMA[$key])) {
                throw new ApiException('Pengaturan tidak dikenal: ' . $key, 422);
            }
            // Rahasia kosong = tidak diubah, kecuali dikirim eksplisit lewat "clear".
            if (Settings::SCHEMA[$key][1] === 'secret' && (string) $value === '') {
                continue;
            }
            if (in_array($key, ['research.url', 'alerts.webhook_url'], true) && (string) $value !== '' && ! str_starts_with((string) $value, 'https://')) {
                throw new ApiException(Settings::SCHEMA[$key][0] . ' harus https://', 422);
            }
            if ($key === 'research.searxng_auth' && (string) $value !== '' && ! preg_match('/^[^:\s]+:\S+$/', (string) $value)) {
                throw new ApiException('Login SearXNG harus berformat user:sandi.', 422);
            }
            if ($key === 'research.country' && ! preg_match('/^[a-zA-Z]{2}$/', trim((string) $value))) {
                throw new ApiException('Negara hasil pencarian harus kode 2 huruf (mis. id, us).', 422);
            }
            if ($key === 'billing.qris_payload' && trim((string) $value) !== '') {
                $info = \App\Libraries\Qris::validate((string) $value);
                if ($info['has_amount']) {
                    throw new ApiException('Gunakan QRIS statis (tanpa nominal), bukan QR dari satu transaksi.', 422);
                }
            }
            if ($key === 'billing.bank_accounts' && trim((string) $value) !== '' && ! (function ($v) { foreach (preg_split('/\R/', $v) as $l) { if (trim($l) !== '' && count(array_filter(array_map('trim', explode('|', $l)))) < 2) { return false; } } return true; })((string) $value)) {
                throw new ApiException('Format rekening: Bank | Nomor | Atas nama (satu rekening per baris).', 422);
            }
            if ($key === 'billing.dana_private_key' && trim((string) $value) !== '' && openssl_pkey_get_private(\App\Libraries\Dana::pem((string) $value, 'PRIVATE')) === false) {
                throw new ApiException('Kunci privat DANA tidak valid (format PEM RSA).', 422);
            }
            if (in_array($key, ['billing.dana_public_key', 'billing.dana_merchant_public_key'], true) && trim((string) $value) !== '' && openssl_pkey_get_public(\App\Libraries\Dana::pem((string) $value, 'PUBLIC')) === false) {
                throw new ApiException(Settings::SCHEMA[$key][0] . ' tidak valid (format PEM RSA).', 422);
            }
            if (in_array($key, ['billing.dana_merchant_id', 'billing.dana_client_id', 'billing.dana_store_id', 'billing.dana_mcc'], true) && (string) $value !== '' && ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', trim((string) $value))) {
                throw new ApiException(Settings::SCHEMA[$key][0] . ' hanya boleh huruf, angka, - dan _.', 422);
            }
            if (in_array($key, ['mail.from_email', 'alerts.email', 'app.support_email'], true) && (string) $value !== '' && ! Util::validEmail((string) $value)) {
                throw new ApiException(Settings::SCHEMA[$key][0] . ' tidak valid.', 422);
            }
            Settings::set($key, $value, (int) $admin['id']);
            $changed[] = $key;
        }
        foreach ((array) ($this->input['clear'] ?? []) as $key) {
            if (isset(Settings::SCHEMA[$key]) && Settings::SCHEMA[$key][1] === 'secret') {
                Settings::set($key, '', (int) $admin['id']);
                $changed[] = $key . ' (dihapus)';
            }
        }
        Audit::log((int) $admin['id'], 'settings_save', 'settings', null, ['keys' => $changed]);
        cache()->delete('status_page');

        return ['ok' => true, 'changed' => $changed, 'settings' => Settings::forAdmin()];
    }

    public function testEmail(): array
    {
        $admin = $this->user();
        RateLimiter::hit('test_email', (string) $admin['id']);
        $to = Util::normalizeEmail($this->str('to', 190)) ?: $admin['email'];
        if (! Util::validEmail($to)) {
            throw new ApiException('Email tujuan tidak valid.', 422);
        }
        $r = Mailer::send($to, 'Uji email ' . \App\Libraries\Util::appName(), "Email uji dari " . base_url() . " pada " . gmdate('c') . " UTC.\n\nJika Anda menerima ini, SMTP sudah berfungsi.", true);
        Audit::log((int) $admin['id'], 'test_email', null, null, ['to' => $to, 'ok' => $r === true]);
        if ($r !== true) {
            throw new ApiException((string) $r, 502);
        }

        return ['ok' => true, 'message' => 'Email uji terkirim ke ' . $to . '.'];
    }

    public function metrics(): array
    {
        $this->user();
        $minutes = max(5, min(1440, (int) $this->int('minutes', 60)));

        $fb = $this->db->table('messages')->select('SUM(feedback = 1) AS up, SUM(feedback = -1) AS down', false)
            ->where('created_at >=', date('Y-m-d H:i:s', time() - 30 * 86400))->get()->getRowArray();

        return Metrics::summary($minutes) + ['feedback_30d' => ['up' => (int) ($fb['up'] ?? 0), 'down' => (int) ($fb['down'] ?? 0)]];
    }

    public function backupCreate(): array
    {
        $admin = $this->user();
        RateLimiter::hit('admin_ops', (string) $admin['id']);
        $meta = Backup::create('admin');
        Audit::log((int) $admin['id'], 'backup_create', 'backup', null, ['id' => $meta['id'], 'engine' => $meta['engine']]);
        unset($meta['tables']);

        return ['ok' => true, 'backup' => $meta];
    }

    public function restoreTest(): array
    {
        $admin = $this->user();
        RateLimiter::hit('admin_ops', (string) $admin['id']);
        $id = trim($this->str('backup_id', 80)) ?: null;
        $r = Backup::restoreTest($id, 'admin');
        Audit::log((int) $admin['id'], 'restore_test', 'backup', null, ['id' => $r['backup_id'], 'ok' => $r['ok'], 'mode' => $r['mode'] ?? null]);

        return $r;
    }

    public function verify(): array
    {
        $admin = $this->user();
        RateLimiter::hit('admin_ops', (string) $admin['id']);

        return SelfTest::run((bool) $this->bool('provider'), 'admin', (int) $admin['id']);
    }

    public function backupRemoteTest(): array
    {
        $admin = $this->user();
        RateLimiter::hit('admin_ops', (string) $admin['id']);
        $r = \App\Libraries\BackupRemote::test();
        Audit::log((int) $admin['id'], 'backup_remote_test', null, null, ['ok' => $r['ok']]);

        return $r;
    }

    public function alertTest(): array
    {
        $admin = $this->user();
        RateLimiter::hit('admin_ops', (string) $admin['id']);
        $r = Alerts::notify(true);
        Audit::log((int) $admin['id'], 'alert_test', null, null, ['sent' => $r['sent'], 'channels' => $r['channels']]);

        return $r;
    }

    /** Papan kesiapan produksi dihitung dari kondisi nyata server. */
    public function readiness(): array
    {
        $this->user();
        $db = $this->db;
        $last = static fn (string $op) => $db->table('ops_events')->where('operation', $op)->orderBy('id', 'DESC')->get()->getRowArray();
        $ago = static fn (?array $e) => $e ? (time() - strtotime($e['created_at'] . ' UTC')) : PHP_INT_MAX;
        $fmtAgo = static function (int $s): string {
            return $s < 3600 ? max(1, intdiv($s, 60)) . ' menit lalu' : ($s < 172800 ? intdiv($s, 3600) . ' jam lalu' : intdiv($s, 86400) . ' hari lalu');
        };
        $S = static fn (string $key, string $status, string $label, string $note, ?string $route = null) => compact('key', 'status', 'label', 'note', 'route');

        $stale = count(\App\Libraries\Quota::staleLocks());
        $cron = is_file(WRITEPATH . 'cron.heartbeat') ? time() - filemtime(WRITEPATH . 'cron.heartbeat') : null;
        $verify = $last('verify');
        $vd = $verify ? json_decode($verify['details_json'], true) : [];
        $backup = array_values(array_filter(Ops::backups(), static fn ($b) => $b['status'] === 'valid'))[0] ?? null;
        $backupAge = $backup ? time() - strtotime((string) $backup['created_at']) : PHP_INT_MAX;
        $rt = $last('restore_test');
        $rtd = $rt ? json_decode($rt['details_json'], true) : [];
        $rtOk = $rt && $rt['status'] === 'succeeded' && $ago($rt) < 35 * 86400;
        $triggers = count($db->query("SHOW TRIGGERS WHERE `Table` = 'audit_logs'")->getResultArray());
        $metricsRows = $db->table('api_metrics')->where('bucket >=', gmdate('Y-m-d H:i:s', time() - 86400))->countAllResults();
        $alertChannel = Settings::get('alerts.webhook_url') !== '' || (Settings::get('alerts.email') !== '' && Mailer::configured());
        $alertRun = $last('alert');
        $midtransOn = Settings::get('billing.gateway') === 'midtrans' && Settings::get('billing.midtrans_server_key') !== '';
        $manualOn = \App\Libraries\ManualPayment::configured();
        $gateway = $midtransOn || $manualOn;
        $mail = Mailer::configured();
        $migBad = count(array_filter(Ops::migrationStatus(), static fn ($m) => $m['state'] !== 'applied'));
        $pwa = is_file(FCPATH . 'sw.js');
        $skills = $db->table('skills')->where('active', 1)->countAllResults();
        $research = \App\Libraries\Research::configured();
        $image = Settings::get('image.model') !== '';

        $cols = [
            ['P1 · Sebelum komersial', 'rocket', [
                $S('reconcile', $stale ? 'partial' : ($cron !== null && $cron < 600 ? 'done' : 'partial'), 'Rekonsiliasi lock kuota stale',
                    $stale ? $stale . ' lock stale menunggu rekonsiliasi' : ($cron !== null && $cron < 600 ? 'Otomatis tiap menit (cron aktif), 0 stale' : '0 stale; pasang cron chatai:reconcile agar otomatis'), '/dashboard/audit'),
                $S('e2e', ! $verify ? 'todo' : ($verify['status'] === 'succeeded' && $ago($verify) < 7 * 86400 ? 'done' : 'partial'), 'Verifikasi end-to-end produksi',
                    ! $verify ? 'Jalankan verifikasi di Audit & operasi' : ($verify['status'] === 'succeeded' ? 'Lulus ' . $fmtAgo($ago($verify)) . ' · ' . ($vd['warnings'] ?? 0) . ' peringatan' : 'Gagal ' . ($vd['failed'] ?? '?') . ' pemeriksaan · ' . $fmtAgo($ago($verify))), '/dashboard/audit'),
                $S('backup', $backupAge < 36 * 3600 && $rtOk ? 'done' : ($backup || $rtOk ? 'partial' : 'todo'), 'Backup & restore teruji',
                    ($backup ? 'Backup ' . $fmtAgo($backupAge) : 'Belum ada backup') . ' · uji restore ' . ($rt ? ($rt['status'] === 'succeeded' ? 'lulus (' . ($rtd['mode'] ?? '') . ') ' . $fmtAgo($ago($rt)) : 'GAGAL') : 'belum'), '/dashboard/audit'),
                $S('audit', $triggers >= 2 ? 'done' : 'partial', 'Audit log admin', $triggers >= 2 ? 'Immutable (trigger DB), dengan correlation ID' : 'Trigger immutable tidak ditemukan', '/dashboard/audit'),
                $S('observability', $metricsRows && $alertChannel && $alertRun ? 'done' : 'partial', 'Observability & alerting',
                    'Metrik per menit + /metrics' . ($alertChannel ? ', alert ' . ($alertRun ? 'aktif' : 'siap (pasang cron chatai:alert)') : '; atur webhook/email alert'), '/dashboard/sistem'),
                $S('billing', $gateway ? 'done' : 'partial', 'Billing & subscription',
                    $manualOn ? 'Pembayaran manual aktif (' . implode(' + ', array_filter([\App\Libraries\ManualPayment::qrisPayload() ? 'QRIS' : null, \App\Libraries\ManualPayment::banks() ? 'transfer bank' : null])) . ') · verifikasi di Dashboard → Pembayaran'
                        : ($midtransOn ? 'Midtrans ' . (Settings::get('billing.midtrans_production') ? 'produksi' : 'sandbox') . ' · checkout & webhook aktif' : 'Paket & entitlement aktif; isi QRIS DANA / rekening bank di Pengaturan sistem'), '/dashboard/sistem'),
                $S('ratelimit', RateLimiter::backend() === 'db' ? 'done' : 'partial', 'Shared rate limit',
                    RateLimiter::backend() === 'db' ? 'Dibagi antar server via MariaDB (tanpa Redis)' : 'Backend cache — pastikan cache.handler = redis', null),
            ]],
            ['P2 · Penguatan layanan', 'shield-halved', [
                $S('email_verify', $mail ? 'done' : 'partial', 'Verifikasi email', $mail ? 'SMTP aktif' : 'Alur siap; isi SMTP di Pengaturan sistem', '/dashboard/sistem'),
                $S('email_reset', $mail ? 'done' : 'partial', 'Reset kata sandi via email', $mail ? 'SMTP aktif' : 'Menunggu SMTP', '/dashboard/sistem'),
                $S('totp', 'done', '2FA Authenticator', 'TOTP + recovery code'),
                $S('sessions', 'done', 'Manajemen sesi & perangkat', 'Cabut per sesi / semua'),
                $S('workspace', 'done', 'Workspace / multi-tenant', 'Role owner/admin/member, undangan'),
                $S('privacy', 'done', 'Ekspor & hapus data', 'Ekspor JSON & hapus akun aktif'),
                $S('migrations', $migBad ? 'partial' : 'done', 'Migration versioning', count(Ops::migrationStatus()) . ' migrasi + checksum' . ($migBad ? ', ' . $migBad . ' bermasalah' : '')),
                $S('streaming', 'done', 'Streaming token', 'Jawaban dialirkan (SSE) dengan fallback'),
            ]],
            ['P3 · Peningkatan kualitas', 'wand-magic-sparkles', [
                $S('search', 'done', 'Pencarian riwayat percakapan', 'Pencarian instan di sidebar'),
                $S('organize', 'done', 'Pin, rename, arsip percakapan', 'Tersimpan di server'),
                $S('share', 'done', 'Bagikan percakapan (token aman)', 'Snapshot bertoken, kedaluwarsa & bisa dicabut'),
                $S('preview', 'done', 'Preview file sebelum unduh', 'PDF, gambar, dokumen Office & HTML'),
                $S('skills', $skills ? (($research && $image) ? 'done' : 'partial') : 'todo', 'Skills AI', $skills . ' skill aktif' . (! $research ? ' · Research tanpa mesin pencari' : '') . (! $image ? ' · model gambar belum diatur' : ''), '/dashboard/skill'),
                $S('ux', 'done', 'Markdown, tema gelap, drag & drop', 'UI baru + landing page'),
                $S('pwa', $pwa ? 'done' : 'todo', 'PWA & notifikasi', $pwa ? 'Bisa di-install, offline shell, notifikasi jawaban' : 'manifest/sw.js tidak ditemukan'),
                $S('mobile', $pwa ? 'done' : 'partial', 'Aplikasi mobile', $pwa ? 'PWA installable di Android/iOS, UI responsif' : 'UI responsif'),
            ]],
        ];
        $all = array_merge(...array_map(static fn ($c) => $c[2], $cols));
        $score = (int) round((count(array_filter($all, static fn ($i) => $i['status'] === 'done')) + 0.5 * count(array_filter($all, static fn ($i) => $i['status'] === 'partial'))) / count($all) * 100);

        return ['score' => $score, 'columns' => array_map(static fn ($c) => ['title' => $c[0], 'icon' => $c[1], 'items' => $c[2]], $cols), 'computed_at' => gmdate('c')];
    }
}
