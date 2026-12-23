<?php

use App\Libraries\Research;
use App\Libraries\SafeHttp;
use App\Libraries\Settings;
use Tests\Support\DbTestCase;

/**
 * 1.31.0: kueri disusun AI dari percakapan, banyak kueri digabung & diurutkan, isi halaman teratas dibaca.
 *
 * @internal
 */
final class ResearchSmartTest extends DbTestCase
{
    protected function tearDown(): void
    {
        SafeHttp::$fake = null;
        parent::tearDown();
    }

    private function searx(array $byQuery, array $pages = []): void
    {
        Settings::set('research.provider', 'searxng');
        Settings::set('research.fallback', 'none');
        Settings::set('research.url', 'https://cari.example');
        Settings::set('research.searxng_engines', '');
        Settings::flush();
        SafeHttp::$fake = function (string $method, string $url) use ($byQuery, $pages): array {
            if (isset($pages[$url])) {
                return ['status' => 200, 'body' => $pages[$url]];
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (str_contains($url, 'wikipedia.org')) {
                return ['status' => 200, 'body' => json_encode(['query' => ['search' => []]])];
            }

            return ['status' => 200, 'body' => json_encode(['results' => $byQuery[$q['q'] ?? ''] ?? []])];
        };
    }

    public function testPlanUsesConversationContext(): void
    {
        Settings::set('research.smart_query', '1');
        Settings::flush();
        $seen = null;
        $ask = function (array $messages) use (&$seen): string {
            $seen = $messages;

            return 'Berikut: {"queries":["Andi Amran Sulaiman umur","Andi Amran Sulaiman tanggal lahir","Andi Amran Sulaiman umur"]}';
        };
        $history = [['role' => 'user', 'content' => 'siapa wakil presiden sekarang?'], ['role' => 'assistant', 'content' => 'Wakil presiden saat ini Andi Amran Sulaiman.']];
        $q = Research::plan('berapa umurnya?', $history, $ask);
        $this->assertSame(['Andi Amran Sulaiman umur', 'Andi Amran Sulaiman tanggal lahir'], $q, 'duplikat dibuang');
        $this->assertStringContainsString('Andi Amran Sulaiman', $seen[1]['content'], 'percakapan sebelumnya dikirim ke penyusun kueri');
    }

    public function testPlanFallsBackWithoutAi(): void
    {
        Settings::set('research.smart_query', '1');
        Settings::flush();
        $this->assertSame(['harga emas hari ini'], Research::plan('berapa harga emas hari ini?', [], static fn () => 'bukan json'));
        $this->assertSame(['harga emas hari ini'], Research::plan('berapa harga emas hari ini?', [], static fn () => throw new RuntimeException('timeout')));
        Settings::set('research.smart_query', '0');
        Settings::flush();
        $called = false;
        Research::plan('harga emas hari ini', [], function () use (&$called) { $called = true; return '{}'; });
        $this->assertFalse($called, 'nonaktif → tanpa panggilan AI');
    }

    public function testSearchManyMergesAndRanks(): void
    {
        $this->searx([
            'wakil presiden indonesia 2026' => [
                ['title' => 'Blog acak wakil presiden', 'url' => 'https://blog.example/a', 'content' => 'opini wakil presiden indonesia'],
                ['title' => 'Wakil Presiden Indonesia', 'url' => 'https://id.wikipedia.org/wiki/Wakil_Presiden_Indonesia', 'content' => 'Wakil presiden indonesia saat ini'],
            ],
            'wakil presiden ri 2026' => [
                ['title' => 'Wakil Presiden Indonesia', 'url' => 'https://id.wikipedia.org/wiki/Wakil_Presiden_Indonesia', 'content' => 'Wakil presiden indonesia saat ini'],
                ['title' => 'Wapres RI', 'url' => 'https://wapresri.go.id/', 'content' => 'Laman resmi Wakil Presiden Republik Indonesia'],
            ],
        ]);
        $out = Research::searchMany('siapa wakil presiden indonesia sekarang', ['wakil presiden indonesia 2026', 'wakil presiden ri 2026']);
        $urls = array_column($out, 'url');
        $this->assertCount(3, $urls, 'duplikat digabung');
        $this->assertSame('https://id.wikipedia.org/wiki/Wakil_Presiden_Indonesia', $urls[0], 'muncul di dua kueri + situs tepercaya → teratas');
        $this->assertSame('https://blog.example/a', end($urls), 'blog tanpa sinyal kepercayaan paling bawah');
        $this->assertArrayNotHasKey('_score', $out[0]);
    }

    public function testFreshResultsRankHigherForTimeSensitiveQuestions(): void
    {
        $old = ['title' => 'Harga emas', 'url' => 'https://a.example/lama', 'snippet' => 'harga emas antam', 'date' => gmdate('Y-m-d', time() - 86400 * 900), '_pos' => 0];
        $new = ['title' => 'Harga emas', 'url' => 'https://b.example/baru', 'snippet' => 'harga emas antam', 'date' => gmdate('Y-m-d', time() - 86400), '_pos' => 1];
        $this->assertSame('https://b.example/baru', Research::rank([$old, $new], 'harga emas hari ini', true)[0]['url']);
        $this->assertSame('https://a.example/lama', Research::rank([$old, $new], 'sejarah harga emas', false)[0]['url'], 'bukan pertanyaan terkini → urutan mesin pencari');
    }

    public function testReadPagesExtractsRelevantParagraphs(): void
    {
        Settings::set('research.read_pages', '2');
        Settings::flush();
        $html = '<html><head><script>var x="wakil presiden palsu";</script><style>p{}</style></head><body><nav>Menu Beranda Berita Wakil Presiden Kontak Kami Lainnya</nav>'
            . '<p>Cuaca hari ini cerah berawan di sebagian besar wilayah, menurut laporan terbaru.</p>'
            . '<p>Andi Amran Sulaiman resmi dilantik sebagai Wakil Presiden Indonesia pada 11 Desember 2026 oleh MPR.</p>'
            . '<footer>Hak cipta wakil presiden 2026 semua hak dilindungi undang-undang</footer></body></html>';
        $this->searx([], ['https://berita.example/wapres' => $html]);
        $src = [['title' => 'Berita', 'url' => 'https://berita.example/wapres', 'snippet' => ''], ['title' => 'PDF', 'url' => 'https://x.example/a.pdf', 'snippet' => '']];
        $ex = Research::readPages($src, 'wakil presiden indonesia dilantik');
        $this->assertArrayHasKey('https://berita.example/wapres', $ex);
        $this->assertStringContainsString('Andi Amran Sulaiman resmi dilantik', $ex['https://berita.example/wapres']);
        $this->assertStringNotContainsString('palsu', $ex['https://berita.example/wapres'], 'skrip dibuang');
        $this->assertStringNotContainsString('Hak cipta', $ex['https://berita.example/wapres'], 'kaki halaman dibuang');
        $this->assertArrayNotHasKey('https://x.example/a.pdf', $ex, 'PDF dilewati');

        $ctx = Research::context($src, $ex);
        $this->assertStringContainsString('Isi halaman (cuplikan relevan): Andi Amran', $ctx);

        Settings::set('research.read_pages', '0');
        Settings::flush();
        $this->assertSame([], Research::readPages($src, 'wakil presiden'));
    }
}
