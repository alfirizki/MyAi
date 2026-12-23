<?php

use App\Libraries\Research;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * 1.29.1: deteksi pertanyaan butuh info terkini, kueri pencarian, dan galat SearXNG yang jelas.
 *
 * @internal
 */
final class ResearchFreshnessTest extends CIUnitTestCase
{
    public function testFreshness(): void
    {
        $year = (int) gmdate('Y');
        $strong = ['berapa harga emas hari ini?', 'siapa presiden indonesia sekarang', 'jadwal timnas minggu ini', 'skor liga inggris tadi malam',
            'kurs dolar ke rupiah hari ini', 'berita terbaru soal gempa', "juara piala dunia {$year}", 'cuaca jakarta besok gimana', 'update harga bbm'];
        foreach ($strong as $q) {
            $this->assertSame(2, Research::freshness($q), $q);
        }
        $this->assertSame(1, Research::freshness('ada acara apa saja di pekanbaru minggu ini?'));
        $this->assertSame(1, Research::freshness("apa saja tren desain {$year}?"));
        foreach (['tolong update kode ini agar lebih cepat', 'jelaskan fotosintesis', 'buatkan puisi tentang ibu', 'hari ini aku sedih banget', 'apa kabar?', 'halo', 'cara membuat nasi goreng',
            'hitung 15% dari 200 ribu', 'siapa penemu bola lampu'] as $q) {
            $this->assertSame(0, Research::freshness($q), $q);
        }
    }

    /** 1.31.1: pertanyaan tentang orang/lembaga tertentu memicu pencarian web. */
    public function testLookupQuestions(): void
    {
        foreach (['siapa itu evis ritawani hasibuan, SST., M.Kes', 'Evis Ritawani Hasibuan, S.ST., M.Kes', 'apa itu Institut Kesehatan Helvetia?',
            'profil Institut Kesehatan Helvetia', 'kenal dr. Tirta?', 'who is Sam Altman', 'siapakah rektor UGM'] as $q) {
            $this->assertTrue(Research::isLookup($q), $q);
            $this->assertGreaterThan(0, Research::freshness($q), $q);
        }
        foreach (['siapa penemu bola lampu', 'apa itu fotosintesis', 'Buatkan puisi tentang ibu', 'cara membuat nasi goreng', 'hari ini aku sedih banget'] as $q) {
            $this->assertFalse(Research::isLookup($q), $q);
        }
    }

    public function testQueryCleanup(): void
    {
        $this->assertSame('harga emas hari ini', Research::query('tolong carikan harga emas hari ini dong?'));
        $this->assertSame('berita terbaru gempa', Research::query('cari di internet berita terbaru tentang gempa ya'));
        $this->assertSame('ya', Research::query('ya'), 'kueri terlalu pendek setelah dibersihkan → teks asli');
        $year = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y');
        $this->assertSame('wakil presiden indonesia ' . $year, Research::query('siapa nama wakil presiden indonesia saat ini ?'));
        $this->assertSame('presiden amerika ' . $year, Research::query('siapakah presiden amerika sekarang'));
    }

    public function testIrrelevantResultsDropped(): void
    {
        $items = [
            ['title' => 'siapa - Wikikamus bahasa Indonesia', 'url' => 'https://id.wiktionary.org/wiki/siapa', 'snippet' => 'kata tanya untuk menanyakan nama orang'],
            ['title' => 'Arti Kata "siapa" Menurut KBBI', 'url' => 'https://kbbi.co.id/arti-kata/siapa', 'snippet' => 'siapa pron kata tanya'],
            ['title' => 'Wakil Presiden Indonesia', 'url' => 'https://id.wikipedia.org/wiki/Wakil_Presiden_Indonesia', 'snippet' => 'Wakil presiden saat ini adalah Gibran Rakabuming Raka'],
        ];
        $out = Research::relevant($items, 'wakil presiden indonesia 2026');
        $this->assertCount(1, $out);
        $this->assertStringContainsString('Wakil_Presiden', $out[0]['url']);
    }

    public function testSearxngErrorsPointToCause(): void
    {
        $m = new ReflectionMethod(Research::class, 'searxJson');
        $cases = [
            [403, '<html>Forbidden</html>', 'format JSON'],
            [429, 'Too Many Requests', 'limiter'],
            [403, '<!DOCTYPE html><title>Just a moment...</title><script src="/cdn-cgi/challenge-platform/x"></script>', 'Cloudflare'],
            [200, '<!DOCTYPE html><html><body>login</body></html>', 'tidak mengembalikan JSON'],
            [401, '', 'Basic Auth'],
        ];
        foreach ($cases as [$status, $body, $needle]) {
            try {
                $m->invoke(null, ['status' => $status, 'body' => $body]);
                $this->fail("HTTP {$status} seharusnya galat");
            } catch (\App\Libraries\ApiException $e) {
                $this->assertStringContainsString($needle, $e->getMessage(), "HTTP {$status}");
            }
        }
        $this->assertSame(['results' => []], $m->invoke(null, ['status' => 200, 'body' => '{"results":[]}']));
    }
}
