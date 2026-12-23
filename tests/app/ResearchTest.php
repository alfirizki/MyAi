<?php

use App\Libraries\ApiException;
use App\Libraries\Research;
use App\Libraries\SafeHttp;
use App\Libraries\Settings;
use Tests\Support\DbTestCase;

/**
 * Mesin pencari skill Riset: SearXNG, Wikipedia, Serper (Google), SerpApi (Google & Bing), Tavily, Brave, dan cadangan otomatis.
 * Jaringan diganti SafeHttp::$fake.
 *
 * @internal
 */
final class ResearchTest extends DbTestCase
{
    private array $calls = [];

    protected function tearDown(): void
    {
        SafeHttp::$fake = null;
        parent::tearDown();
    }

    /** @param array<string, array{0:int,1:array|string}> $routes host => [status, body] */
    private function fake(array $routes): void
    {
        $this->calls = [];
        Research::$searxDead = [];
        SafeHttp::$fake = function (string $method, string $url, array $headers, ?string $body) use ($routes): array {
            $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            $host = parse_url($url, PHP_URL_HOST);
            [$status, $resp] = $routes[$host] ?? [404, 'not found'];

            return ['status' => $status, 'body' => is_string($resp) ? $resp : json_encode($resp)];
        };
    }

    private function use(string $provider, string $fallback = 'none', array $extra = []): void
    {
        Research::$searxDead = [];
        Settings::set('research.provider', $provider);
        Settings::set('research.fallback', $fallback);
        foreach ($extra as $k => $v) {
            Settings::set($k, $v);
        }
        Settings::flush();
    }

    public function testNotConfiguredWithoutKeys(): void
    {
        $this->use('serper');
        $this->assertFalse(Research::configured());
        $this->assertSame([], Research::search('apa saja'));
        $this->use('wikipedia');
        $this->assertTrue(Research::configured(), 'Wikipedia tidak butuh API key');
    }

    public function testSerperGoogleResults(): void
    {
        $this->use('serper', 'none', ['research.key_serper' => 'kunci-serper', 'research.country' => 'id']);
        $this->fake(['google.serper.dev' => [200, ['organic' => [
            ['title' => 'Hasil <b>satu</b>', 'link' => 'https://a.example/1', 'snippet' => 'Harga emas Antam hari ini'],
            ['title' => 'Duplikat', 'link' => 'https://a.example/1', 'snippet' => 'x'],
            ['title' => 'Bukan web', 'link' => 'javascript:alert(1)', 'snippet' => 'x'],
            ['title' => 'Hasil dua', 'link' => 'https://b.example/2', 'snippet' => 'Harga emas perhiasan'],
        ]]]]);
        $r = Research::search('harga emas hari ini');
        $this->assertSame(['https://a.example/1', 'https://b.example/2'], array_column($r, 'url'));
        $this->assertSame('Hasil satu', $r[0]['title']);
        $this->assertSame('serper', Research::$lastProvider);
        $this->assertContains('X-API-KEY: kunci-serper', $this->calls[0]['headers']);
        $this->assertSame('id', json_decode($this->calls[0]['body'], true)['gl']);
    }

    public function testSerpApiGoogleAndBing(): void
    {
        $this->use('serpapi_bing', 'none', ['research.key_serpapi' => 'kunci-serpapi']);
        $this->fake(['serpapi.com' => [200, ['organic_results' => [['title' => 'Bing satu', 'link' => 'https://bing.example/1', 'snippet' => 'cuaca jakarta cerah']]]]]);
        $this->assertSame('Bing satu', Research::search('cuaca jakarta')[0]['title']);
        parse_str((string) parse_url($this->calls[0]['url'], PHP_URL_QUERY), $q);
        $this->assertSame('bing', $q['engine']);
        $this->assertSame('ID', $q['cc']);

        $this->use('serpapi_google');
        Research::search('cuaca jakarta');
        parse_str((string) parse_url($this->calls[1]['url'], PHP_URL_QUERY), $q);
        $this->assertSame('google', $q['engine']);
    }

    public function testSearxngUsesGoogleBingEngines(): void
    {
        $this->use('searxng', 'none', ['research.url' => 'https://cari.example', 'research.searxng_engines' => 'google,bing,duckduckgo']);
        $this->fake(['cari.example' => [200, ['results' => [['title' => 'S1', 'url' => 'https://s.example/1', 'content' => 'kurs dollar hari ini']]]]]);
        $this->assertCount(1, Research::search('kurs dollar'));
        parse_str((string) parse_url($this->calls[0]['url'], PHP_URL_QUERY), $q);
        $this->assertSame('google,bing,duckduckgo', $q['engines']);
        $this->assertSame('json', $q['format']);
        $this->assertContains('Accept: application/json', $this->calls[0]['headers']);
        $this->assertNotEmpty(preg_grep('/^Accept-Language: id-ID/', $this->calls[0]['headers']), 'header seperti peramban agar lolos limiter SearXNG');
        $this->assertEmpty(preg_grep('/^Authorization:/', $this->calls[0]['headers']), 'tanpa login: tanpa header Authorization');

        Settings::set('research.searxng_auth', 'chatai:sandi-rahasia');
        Settings::flush();
        Research::search('kurs dollar');
        $this->assertContains('Authorization: Basic ' . base64_encode('chatai:sandi-rahasia'), $this->calls[1]['headers']);
    }

    /** 1.29.1: engine yang dipaksa kosong (mis. google diblokir di IP server) → ulangi dengan engine bawaan instance. */
    public function testSearxngRetriesWithDefaultEngines(): void
    {
        $this->use('searxng', 'none', ['research.url' => 'https://cari.example', 'research.searxng_engines' => 'google,bing']);
        $n = 0;
        SafeHttp::$fake = function (string $method, string $url) use (&$n): array {
            $this->calls[] = ['url' => $url];
            $n++;

            return ['status' => 200, 'body' => json_encode($n === 1
                ? ['results' => [], 'unresponsive_engines' => [['google', 'CAPTCHA'], ['bing', 'timeout']]]
                : ['results' => [['title' => 'Harga emas', 'url' => 'https://b.example/1', 'content' => 'isi']]])];
        };
        $out = Research::search('harga emas hari ini');
        $this->assertCount(1, $out);
        $this->assertCount(2, $this->calls);
        parse_str((string) parse_url($this->calls[1]['url'], PHP_URL_QUERY), $q);
        $this->assertArrayNotHasKey('engines', $q);
    }

    /** 1.30.2: engine yang dipaksa memberi hasil tidak nyambung (halaman kamus) → ulangi dengan engine bawaan instance. */
    public function testSearxngRetriesWhenForcedEnginesIrrelevant(): void
    {
        $this->use('searxng', 'none', ['research.url' => 'https://cari.example', 'research.searxng_engines' => 'google,bing,duckduckgo']);
        $this->calls = [];
        SafeHttp::$fake = function (string $method, string $url): array {
            $this->calls[] = ['url' => $url];
            $forced = str_contains($url, 'engines=');

            return ['status' => 200, 'body' => json_encode(['results' => $forced
                ? [['title' => 'siapa - Wikikamus', 'url' => 'https://id.wiktionary.org/wiki/siapa', 'content' => 'kata tanya']]
                : [['title' => 'Wakil Presiden Indonesia - Wikipedia', 'url' => 'https://id.wikipedia.org/wiki/Wakil_Presiden_Indonesia', 'content' => 'Petahana jabatan ini']]])];
        };
        $out = Research::search('siapa nama wakil presiden indonesia saat ini ?');
        $this->assertCount(2, $this->calls);
        $this->assertStringContainsString('Wakil_Presiden_Indonesia', $out[0]['url']);
        parse_str((string) parse_url($this->calls[0]['url'], PHP_URL_QUERY), $q);
        $this->assertStringStartsWith('wakil presiden indonesia', $q['q'], 'kueri kata kunci, bukan kalimat tanya');
    }

    public function testWikipediaBuildsArticleLinks(): void
    {
        $this->use('wikipedia');
        $this->fake(['id.wikipedia.org' => [200, ['query' => ['search' => [['title' => 'Candi Borobudur', 'snippet' => '<span class="searchmatch">Candi</span> Buddha']]]]]]);
        $r = Research::search('borobudur');
        $this->assertSame('https://id.wikipedia.org/wiki/Candi_Borobudur', $r[0]['url']);
        $this->assertSame('Candi Buddha', $r[0]['snippet']);
    }

    public function testFallbackWhenPrimaryFailsOrEmpty(): void
    {
        $this->use('serper', 'wikipedia', ['research.key_serper' => 'kunci-habis']);
        $wiki = [200, ['query' => ['search' => [['title' => 'Jakarta', 'snippet' => 'ibu kota']]]]];
        $this->fake(['google.serper.dev' => [429, ['message' => 'quota']], 'id.wikipedia.org' => $wiki]);
        $this->assertSame('Jakarta — Wikipedia', Research::search('jakarta')[0]['title']);
        $this->assertSame('wikipedia', Research::$lastProvider);

        $this->fake(['google.serper.dev' => [200, ['organic' => []]], 'id.wikipedia.org' => $wiki]);
        $this->assertCount(1, Research::search('jakarta'));
        $this->assertSame('wikipedia', Research::$lastProvider);
    }

    public function testErrorWhenAllFail(): void
    {
        $this->use('serper', 'none', ['research.key_serper' => 'kunci-salah']);
        $this->fake(['google.serper.dev' => [403, ['message' => 'Unauthorized']]]);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('menolak API key');
        Research::search('apa saja');
    }

    public function testLegacyBraveKeyStillWorks(): void
    {
        $this->use('brave', 'none', ['research.key' => 'kunci-lama-brave']);
        $this->assertTrue(Research::configured());
        $this->fake(['api.search.brave.com' => [200, ['web' => ['results' => [['title' => 'uji', 'url' => 'https://brave.example/', 'description' => 'd']]]]]]);
        Research::search('uji');
        $this->assertContains('X-Subscription-Token: kunci-lama-brave', $this->calls[0]['headers']);
    }

    public function testCountryValidation(): void
    {
        $this->expectException(ApiException::class);
        Settings::set('research.country', 'indonesia');
    }
}
