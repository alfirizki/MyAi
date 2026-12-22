<?php

use App\Libraries\EmailTemplates;
use App\Libraries\Knowledge;
use App\Libraries\Memory;
use App\Libraries\Roles;
use App\Libraries\Webhooks;
use App\Libraries\WordDocument;
use App\Libraries\Workbook;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * 1.24.0: Excel/Word pintar, memori, basis pengetahuan, webhook, peran staf, template email.
 *
 * @internal
 */
final class ModulesTest extends CIUnitTestCase
{
    public function testWorkbookCellTypes(): void
    {
        $this->assertSame(1250000.0, (float) Workbook::cell('Rp 1.250.000')['v']);
        $this->assertSame('0812345678', Workbook::cell('0812345678')['v'], 'nomor telepon tetap teks');
        $this->assertTrue(Workbook::cell('=SUM(B2:B4)')['formula']);
        $this->assertNull(Workbook::cell('—')['v']);
        $pct = Workbook::cell('12,5%');
        $this->assertEqualsWithDelta(0.125, (float) $pct['v'], 1e-9);
    }

    public function testSafeFormulaBlocksDangerousFunctions(): void
    {
        $this->assertNotNull(Workbook::safeFormula('=SUM(B2:B10)/COUNT(B2:B10)'));
        $this->assertNull(Workbook::safeFormula('=WEBSERVICE("https://contoh.test")'));
        $this->assertNull(Workbook::safeFormula('=cmd|\' /C calc\'!A0'));
        $this->assertNull(Workbook::safeFormula('=SUM((B2:B4)'));
        $this->assertNull(Workbook::safeFormula('SUM(B2)'));
    }

    public function testWorkbookBuildsSheetsFormulasAndCharts(): void
    {
        $md = "# Penjualan 2026\n\n## Per bulan\nGrafik: kolom\n| Bulan | Unit | Harga | Omzet |\n|---|---|---|---|\n| Jan | 120 | Rp 15.000 | Rp 1.800.000 |\n| Feb | 150 | Rp 15.000 | Rp 2.250.000 |\n| Mar | 170 | Rp 15.500 | Rp 2.635.000 |\n";
        $path = tempnam(sys_get_temp_dir(), 'wb') . '.xlsx';
        Workbook::build($path, $md, 'Penjualan 2026');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $xml = '';
        foreach ($names as $n) {
            if (str_starts_with($n, 'xl/worksheets/sheet')) {
                $xml .= $zip->getFromName($n);
            }
        }
        $zip->close();
        @unlink($path);
        $this->assertNotEmpty(preg_grep('#^xl/charts/chart\d+\.xml$#', $names), 'grafik dibuat otomatis');
        $this->assertStringContainsString('<f>', $xml, 'baris total memakai rumus');
    }

    public function testWordDocumentBuildsValidDocx(): void
    {
        $md = "# Laporan Kuartal\n\nRingkasan singkat.\n\n> [!PENTING] Target tercapai 112%.\n\n## Data\nGrafik: batang\n| Kuartal | Omzet |\n|---|---|\n| Q1 | 120 |\n| Q2 | 150 |\n\n- Poin satu\n- Poin **dua**\n";
        $path = tempnam(sys_get_temp_dir(), 'wd') . '.docx';
        WordDocument::build($path, $md, 'Laporan Kuartal');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $doc = (string) $zip->getFromName('word/document.xml');
        $hasChart = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $hasChart = $hasChart || str_starts_with((string) $zip->getNameIndex($i), 'word/charts/');
        }
        $zip->close();
        @unlink($path);
        $this->assertNotFalse(simplexml_load_string($doc), 'document.xml valid');
        $this->assertStringContainsString('Laporan Kuartal', $doc);
        $this->assertTrue($hasChart, 'tabel + "Grafik:" menjadi grafik');
    }

    public function testKnowledgeChunkingOverlapsAndTerms(): void
    {
        $text = str_repeat('Kalimat pengujian basis pengetahuan proyek. ', 120);
        $chunks = Knowledge::chunk($text);
        $this->assertGreaterThan(3, count($chunks));
        foreach ($chunks as $c) {
            $this->assertLessThanOrEqual(1400, mb_strlen($c));
        }
        $terms = Knowledge::terms('Berapa omzet bolu pandan di bulan Mei?');
        $this->assertContains('omzet', $terms);
        $this->assertContains('pandan', $terms);
        $this->assertNotContains('di', $terms);
    }

    public function testMemoryExtractsOnlyFirstSentence(): void
    {
        $this->assertSame('Saya lebih suka tabel', Memory::extractRemember('Ingat bahwa saya lebih suka tabel. Berapa omzet bulan Mei?'));
        $this->assertSame('Nama toko saya Kue Sari', Memory::extractRemember('tolong ingat: nama toko saya Kue Sari'));
        $this->assertNull(Memory::extractRemember('Apa kabar?'));
        $this->assertNull(Memory::extractRemember('Ingat ini? apa itu'));
    }

    public function testWebhookSignatureAndUrlRules(): void
    {
        $sig = Webhooks::sign('rahasia', 1700000000, '{"a":1}');
        $this->assertSame('t=1700000000,v1=' . hash_hmac('sha256', '1700000000.{"a":1}', 'rahasia'), $sig);
        foreach (['http://contoh.test/hook', 'https://user:pw@contoh.test/hook', 'https://127.0.0.1/hook', 'https://localhost/hook'] as $bad) {
            try {
                Webhooks::assertUrl($bad);
                $this->fail('URL harus ditolak: ' . $bad);
            } catch (\App\Libraries\ApiException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }
    }

    public function testStaffRolesAreScoped(): void
    {
        $support = ['role' => 'support'];
        $finance = ['role' => 'finance'];
        $this->assertTrue(Roles::can($support, 'admin_support_reply'));
        $this->assertFalse(Roles::can($support, 'admin_provider_save'));
        $this->assertTrue(Roles::can($finance, 'admin_payment_approve'));
        $this->assertFalse(Roles::can($finance, 'admin_support_reply'));
        $this->assertFalse(Roles::can(['role' => 'user'], 'admin_list'));
        $this->assertTrue(Roles::can(['role' => 'admin'], 'admin_provider_save'));
        $this->assertNull(Roles::pages(['role' => 'admin']));
        $this->assertContains('tickets', Roles::pages($support));
    }

    public function testEmailTemplateDefaultsHaveRequiredPlaceholders(): void
    {
        $d = EmailTemplates::DEFAULTS;
        $this->assertStringContainsString('{{content}}', $d['layout'][2]);
        $this->assertStringContainsString('{{link}}', $d['verify_email'][2]);
        $this->assertStringContainsString('{{link}}', $d['password_reset'][2]);
        $this->assertStringContainsString('{{token}}', $d['workspace_invite'][2]);
    }
}
