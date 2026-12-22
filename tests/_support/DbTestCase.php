<?php

namespace Tests\Support;

use App\Database\Seeds\ChatAISeeder;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use App\Libraries\Util;
use App\Libraries\Workspaces;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Basis tes yang memakai database MariaDB/MySQL grup "tests" (lihat phpunit.dist.xml / .env).
 * Migrasi App dijalankan ulang sekali per kelas tes, lalu data bawaan di-seed.
 */
abstract class DbTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private static array $seeded = [];

    public static function isolateStorage(): void
    {
        $cfg = config(\Config\ChatAI::class);
        $cfg->userFilesPath = WRITEPATH . 'uploads/phpunit/users';
        $cfg->attachmentPath = WRITEPATH . 'uploads/phpunit/attachments';
        $cfg->documentPath = WRITEPATH . 'uploads/phpunit/documents';
    }

    protected function setUp(): void
    {
        // Tes memakai database terpisah, jadi file juga harus di folder terpisah: user ID tes bisa sama dengan
        // user ID sungguhan, dan menghapus akun tes tidak boleh menyentuh folder akun milik aplikasi.
        self::isolateStorage();
        parent::setUp();
        self::isolateStorage();
        if (! isset(self::$seeded[static::class])) {
            ob_start();
            (new ChatAISeeder(config('Database')))->run();
            ob_end_clean();
            self::$seeded[static::class] = true;
        }
        Settings::flush();
        \App\Libraries\Entitlements::flush();
        Mailer::$outbox = null;
    }

    protected function tearDown(): void
    {
        Mailer::$outbox = null;
        parent::tearDown();
    }

    protected function user(string $prefix = 'u'): array
    {
        $email = $prefix . '-' . Util::token(4) . '@contoh.test';
        db_connect()->table('users')->insert([
            'email' => $email, 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'role' => 'user', 'active' => 1, 'created_at' => Util::now(),
        ]);

        return db_connect()->table('users')->where('email', $email)->get()->getRowArray();
    }

    /** Workspace baru dengan owner baru; mengembalikan [workspace, owner]. */
    protected function workspace(string $plan = 'pro'): array
    {
        $u = $this->user('owner');
        $ws = Workspaces::create((int) $u['id'], 'WS ' . Util::token(3), $plan);

        return [$ws + ['role' => 'owner'], $u];
    }

    protected function planId(string $code): int
    {
        return (int) db_connect()->table('plans')->where('code', $code)->get()->getRow()->id;
    }

    protected function setPlanPrice(string $code, int $price): array
    {
        db_connect()->table('plans')->where('code', $code)->update(['price_minor' => $price]);

        return db_connect()->table('plans')->where('code', $code)->get()->getRowArray();
    }

    protected function setTokenLimit(string $code, ?int $limit): void
    {
        db_connect()->table('plan_features')->where(['plan_id' => $this->planId($code), 'feature_key' => 'tokens'])->update(['quota_limit' => $limit]);
    }

    protected function voucher(array $over = []): array
    {
        $row = $over + [
            'code' => 'T' . strtoupper(Util::token(4)), 'type' => 'percent', 'value' => 20, 'max_discount' => null, 'min_amount' => 0,
            'applies_to' => 'all', 'starts_at' => null, 'ends_at' => null, 'max_uses' => null, 'max_per_workspace' => 1, 'active' => 1, 'created_at' => Util::now(),
        ];
        db_connect()->table('vouchers')->insert($row);

        return db_connect()->table('vouchers')->where('code', $row['code'])->get()->getRowArray();
    }

    protected function pack(): array
    {
        return db_connect()->table('token_packs')->where('code', 'token-1m')->get()->getRowArray();
    }

    protected function invoice(string $number): array
    {
        return db_connect()->table('invoices')->where('invoice_number', $number)->get()->getRowArray();
    }

    /** Catat pemakaian token (status available) untuk workspace. */
    protected function usage(int $wsId, int $userId, int $tokens, string $source = 'chat'): int
    {
        db_connect()->table('token_usage')->insert([
            'user_id' => $userId, 'workspace_id' => $wsId, 'source' => $source, 'status' => 'available', 'reserved_tokens' => $tokens,
            'prompt_tokens' => $tokens, 'completion_tokens' => 0, 'total_tokens' => $tokens, 'created_at' => Util::now(), 'completed_at' => Util::now(),
        ]);

        return (int) db_connect()->insertID();
    }
}
