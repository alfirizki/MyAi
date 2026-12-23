<?php

use App\Libraries\AutoUpgrade;
use Tests\Support\DbTestCase;

/**
 * 1.25.1: langkah pasca-update otomatis (migrasi + seeder + cache) setelah file aplikasi berubah.
 *
 * @internal
 */
final class AutoUpgradeTest extends DbTestCase
{
    private string $state;
    private ?string $saved = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = WRITEPATH . 'upgrade/state.json';
        $this->saved = is_file($this->state) ? file_get_contents($this->state) : null;
    }

    protected function tearDown(): void
    {
        $this->saved === null ? @unlink($this->state) : file_put_contents($this->state, $this->saved);
        parent::tearDown();
    }

    public function testSignatureCombinesVersionAndLatestMigration(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+\|\d{4}-\d{2}-\d{2}-\d{6}$/', AutoUpgrade::signature());
        $this->assertStringStartsWith(trim(file_get_contents(ROOTPATH . 'VERSION')) . '|', AutoUpgrade::signature());
    }

    public function testRunsOnceAfterCodeChangesThenSkips(): void
    {
        @mkdir(dirname($this->state), 0750, true);
        file_put_contents($this->state, json_encode(['signature' => '0.0.0|2000-01-01-000000']));
        $this->assertTrue(AutoUpgrade::needed(), 'kode berubah → perlu dijalankan');

        $r = AutoUpgrade::run(false, false, 'test');
        $this->assertTrue($r['ran'] && $r['ok'], json_encode($r));
        $this->assertContains('Data bawaan dilengkapi (seeder)', $r['steps']);
        $this->assertFalse(AutoUpgrade::needed());
        $this->assertTrue(AutoUpgrade::status()['applied']);

        $this->assertFalse(AutoUpgrade::run(false, false, 'test')['ran'], 'request berikutnya tidak menjalankan ulang');
    }
}
