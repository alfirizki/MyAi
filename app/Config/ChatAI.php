<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Konfigurasi khusus layanan Chat AI. Semua properti dapat ditimpa lewat .env
 * dengan awalan "chatai." (mis. chatai.inflightTtlSeconds = 300).
 */
class ChatAI extends BaseConfig
{
    public string $appName = 'Chat AI';

    /** Panjang minimal kata sandi. */
    public int $minPasswordLength = 12;

    /** Lampiran. */
    public int $attachmentMaxFiles = 5;
    public int $attachmentMaxBytes = 10 * 1024 * 1024;
    public int $attachmentMaxTotalBytes = 25 * 1024 * 1024;
    public array $attachmentExtensions = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];
    /** Batas teks hasil ekstraksi yang dikirim ke model per lampiran. */
    public int $attachmentTextLimit = 60000;
    /** Halaman maksimal untuk OCR PDF hasil scan. */
    public int $ocrMaxPages = 10;
    public string $ocrLanguages = 'ind+eng';

    /** Batas zip bomb untuk dokumen Office (OOXML). */
    public int $zipMaxEntries = 3000;
    public int $zipMaxUncompressedBytes = 150 * 1024 * 1024;
    public int $zipMaxRatio = 150;
    /** Batas dimensi gambar (decompression bomb). */
    public int $imageMaxPixels = 60_000_000;

    /** Chat & kuota. */
    public int $chatMaxChars = 20000;
    public int $chatHistoryMessages = 20;
    public int $chatMaxOutputTokens = 4096;
    public int $inflightTtlSeconds = 180;
    public int $providerTimeoutSeconds = 120;

    /** HANYA untuk pengembangan: izinkan http:// dan host privat untuk provider. */
    public bool $allowPrivateProviderHosts = false;

    /**
     * Pembaruan aplikasi dari GitHub (Dashboard → Pembaruan, php spark chatai:update).
     * Repo & branch sengaja hanya bisa diubah di .env (chatai.updateRepo), bukan dari dashboard.
     * Token GitHub (read-only) diisi di Pengaturan sistem; updateToken di .env sebagai alternatif.
     */
    public string $updateRepo = 'alfirizki/MyAi';
    public string $updateBranch = 'main';
    public string $updateToken = '';
    /** false = update hanya lewat CLI (php spark chatai:update); dashboard tetap menampilkan notifikasi. */
    public bool $updateFromWeb = true;
    /** Ubah HANYA untuk pengujian lokal. */
    public string $updateApiBase = 'https://api.github.com';
    public string $updateGitUrl = '';

    /** Billing. */
    public string $billingGateway = 'not-configured';
    public string $paymentWebhookSecret = '';

    /** Backup MariaDB (spark chatai:backup). */
    public int $backupRetention = 14;
    public string $backupPath = WRITEPATH . 'backups';

    /** Database kosong khusus uji restore (mis. chatai_restore_test, user DB perlu akses penuh). Kosong = verifikasi struktural. */
    public string $restoreTestDatabase = '';

    /** Endpoint token Google OAuth. Ubah HANYA untuk pengujian lokal (mis. tools/mock-provider.php). */
    public string $googleTokenUrl = 'https://oauth2.googleapis.com/token';

    /** Penyimpanan file privat (di luar public/). */
    public string $attachmentPath = WRITEPATH . 'uploads/attachments';
    public string $documentPath = WRITEPATH . 'uploads/documents';
    /** Folder pribadi per akun: {userFilesPath}/u{ID}/attachments|documents (lihat App\Libraries\UserStorage). */
    public string $userFilesPath = WRITEPATH . 'uploads/users';

    /** Masa berlaku token. */
    public int $resetTokenTtl = 3600;
    public int $verifyTokenTtl = 86400;
    public int $inviteMaxTtl = 7 * 86400;
    public int $shareMaxTtl = 30 * 86400;

    /** Retensi log (spark chatai:retention). */
    public int $loginHistoryRetentionDays = 180;
    public int $logRetentionDays = 30;

    /**
     * Rate limit: [jumlah, detik].
     * Untuk lebih dari satu server, set Config\Cache ke handler redis agar limit dibagi.
     */
    /** db = MariaDB (dibagi antar server, default) | cache = CI4 Throttler (pakai cache.handler = redis). */
    public string $rateLimitBackend = 'db';

    /** Ambang request lambat (ms) untuk metrik & alert. */
    public int $slowRequestMs = 5000;

    public array $rateLimits = [
        'login'          => [10, 60],
        'register'       => [5, 3600],
        'password_reset' => [5, 3600],
        'totp'           => [10, 300],
        'chat'           => [20, 60],
        'upload'         => [30, 60],
        'provider_sync'  => [10, 60],
        'share'          => [20, 3600],
        'image'          => [10, 300],
        'research'       => [20, 300],
        'checkout'       => [10, 3600],
        'admin_ops'      => [6, 300],
        'update_check'   => [20, 300],
        'test_email'     => [5, 600],
        'voucher'        => [20, 600],
        'webhook_test'   => [10, 300],
    ];
}
