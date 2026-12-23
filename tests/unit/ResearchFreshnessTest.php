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

    public function testQueryCleanup(): void
    {
        $this->assertSame('harga emas hari ini', Research::query('tolong carikan harga emas hari ini dong?'));
        $this->assertSame('berita terbaru gempa', Research::query('cari di internet berita terbaru tentang gempa ya'));
        $this->assertSame('ya', Research::query('ya'), 'kueri terlalu pendek setelah dibersihkan → teks asli');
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
