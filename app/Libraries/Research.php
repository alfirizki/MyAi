<?php

namespace App\Libraries;

/**
 * Pencarian web untuk skill Research.
 *
 * Mesin pencari:
 * - searxng        : SearXNG self-hosted, gratis tanpa API key; mengambil hasil dari Google, Bing, DuckDuckGo, dll.
 * - wikipedia      : API Wikipedia, gratis tanpa API key (ensiklopedia saja, bukan seluruh web).
 * - serper         : hasil Google lewat Serper.dev (kuota gratis saat daftar).
 * - serpapi_google : hasil Google lewat SerpApi (paket gratis bulanan).
 * - serpapi_bing   : hasil Bing lewat SerpApi.
 * - tavily         : Tavily (kredit gratis bulanan).
 * - brave          : Brave Search API.
 *
 * API resmi Bing Search sudah ditutup Microsoft (Agustus 2025) dan Google Custom Search JSON API tidak menerima
 * pengguna baru (berhenti 1 Januari 2027), jadi hasil Google/Bing diambil lewat SearXNG, Serper, atau SerpApi.
 * Mesin cadangan dipakai otomatis bila mesin utama gagal atau tidak memberi hasil.
 * Semua panggilan lewat SafeHttp (anti-SSRF). Hasil: daftar sumber bernomor untuk sitasi [n].
 */
final class Research
{
    public const PROVIDERS = ['none', 'searxng', 'wikipedia', 'serper', 'serpapi_google', 'serpapi_bing', 'tavily', 'brave'];

    public const LABELS = [
        'none'           => 'Nonaktif',
        'searxng'        => 'SearXNG (Google + Bing + DuckDuckGo)',
        'wikipedia'      => 'Wikipedia',
        'serper'         => 'Google (Serper.dev)',
        'serpapi_google' => 'Google (SerpApi)',
        'serpapi_bing'   => 'Bing (SerpApi)',
        'tavily'         => 'Tavily',
        'brave'          => 'Brave Search',
    ];

    /** Nama mesin yang dipakai pada pencarian terakhir (untuk log/uji). */
    public static ?string $lastProvider = null;

    public static function configured(): bool
    {
        return self::chain() !== [];
    }

    public static function ready(string $provider): bool
    {
        return match ($provider) {
            'searxng' => (string) Settings::get('research.url') !== '',
            'wikipedia' => true,
            'serper' => (string) Settings::get('research.key_serper') !== '',
            'serpapi_google', 'serpapi_bing' => (string) Settings::get('research.key_serpapi') !== '',
            'tavily' => (string) Settings::get('research.key') !== '',
            'brave' => self::braveKey() !== '',
            default => false,
        };
    }

    /** Urutan mesin yang siap dipakai: utama lalu cadangan. @return list<string> */
    public static function chain(): array
    {
        $out = [];
        foreach ([(string) Settings::get('research.provider'), (string) Settings::get('research.fallback')] as $p) {
            if ($p !== 'none' && in_array($p, self::PROVIDERS, true) && ! in_array($p, $out, true) && self::ready($p)) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /** @return list<array{title:string,url:string,snippet:string}> */
    public static function search(string $query): array
    {
        self::$lastProvider = null;
        $query = mb_substr(trim(preg_replace('/\s+/', ' ', $query) ?? ''), 0, 300);
        $chain = self::chain();
        if ($query === '' || ! $chain) {
            return [];
        }
        $max = max(1, min(10, (int) Settings::get('research.max_results')));
        $error = null;
        foreach ($chain as $provider) {
            try {
                $out = self::normalize(self::fetch($provider, $query, $max), $max);
            } catch (\Throwable $e) {
                $error = $e;
                log_message('warning', '[research] {p} gagal: {e}', ['p' => $provider, 'e' => $e->getMessage()]);

                continue;
            }
            if ($out) {
                self::$lastProvider = $provider;

                return $out;
            }
        }
        if ($error) {
            throw $error instanceof ApiException ? $error : new ApiException('Mesin pencari gagal.', 502);
        }

        return [];
    }

    /** Satu mesin saja, tanpa cadangan (dipakai tombol uji admin). */
    public static function searchWith(string $provider, string $query): array
    {
        if (! in_array($provider, self::PROVIDERS, true) || $provider === 'none') {
            throw new ApiException('Mesin pencari tidak dikenal.', 422);
        }
        if (! self::ready($provider)) {
            throw new ApiException(self::LABELS[$provider] . ' belum diatur: isi URL atau API key-nya, klik Simpan, lalu uji lagi.', 422);
        }
        $max = max(1, min(10, (int) Settings::get('research.max_results')));

        return self::normalize(self::fetch($provider, mb_substr(trim($query), 0, 300), $max), $max);
    }

    /** @return list<array{title:string,url:string,snippet:string}> */
    private static function fetch(string $provider, string $query, int $max): array
    {
        $country = strtolower((string) Settings::get('research.country')) ?: 'id';
        if (! preg_match('/^[a-z]{2}$/', $country)) {
            $country = 'id';
        }
        $items = [];
        switch ($provider) {
            case 'searxng':
                $params = ['q' => $query, 'format' => 'json', 'language' => $country === 'id' ? 'id-ID' : 'all', 'safesearch' => 1];
                $engines = preg_replace('/[^a-z0-9_ ,-]/', '', strtolower((string) Settings::get('research.searxng_engines')));
                if ($engines !== '') {
                    $params['engines'] = $engines;
                }
                $headers = ['Accept: application/json'];
                $auth = (string) Settings::get('research.searxng_auth');
                if ($auth !== '' && str_contains($auth, ':')) {
                    $headers[] = 'Authorization: Basic ' . base64_encode($auth);
                }
                $json = self::json(SafeHttp::send('GET', rtrim((string) Settings::get('research.url'), '/') . '/search?' . http_build_query($params),
                    $headers, null, 20, false, null, 'http.research'), 'SearXNG');
                foreach ($json['results'] ?? [] as $r) {
                    $items[] = [$r['title'] ?? '', $r['url'] ?? '', $r['content'] ?? ''];
                }
                break;

            case 'wikipedia':
                $lang = $country === 'id' ? 'id' : 'en';
                $json = self::json(SafeHttp::send('GET', 'https://' . $lang . '.wikipedia.org/w/api.php?' . http_build_query([
                    'action' => 'query', 'list' => 'search', 'srsearch' => $query, 'srlimit' => $max, 'format' => 'json', 'utf8' => 1,
                ]), ['Accept: application/json', 'User-Agent: ChatAI-Research/1.0 (self-hosted)'], null, 15, false, null, 'http.research'), 'Wikipedia');
                foreach ($json['query']['search'] ?? [] as $r) {
                    $title = (string) ($r['title'] ?? '');
                    $items[] = [$title . ' — Wikipedia', 'https://' . $lang . '.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $title)), html_entity_decode((string) ($r['snippet'] ?? ''), ENT_QUOTES)];
                }
                break;

            case 'serper':
                $json = self::json(SafeHttp::send('POST', 'https://google.serper.dev/search',
                    ['Content-Type: application/json', 'X-API-KEY: ' . Settings::get('research.key_serper')],
                    json_encode(['q' => $query, 'gl' => $country, 'hl' => $country === 'id' ? 'id' : 'en', 'num' => $max]), 20, false, null, 'http.research'), 'Serper');
                $box = $json['answerBox'] ?? null;
                if (is_array($box) && ! empty($box['link'])) {
                    $items[] = [$box['title'] ?? '', $box['link'], $box['answer'] ?? ($box['snippet'] ?? '')];
                }
                foreach ($json['organic'] ?? [] as $r) {
                    $items[] = [$r['title'] ?? '', $r['link'] ?? '', $r['snippet'] ?? ''];
                }
                break;

            case 'serpapi_google':
            case 'serpapi_bing':
                $params = $provider === 'serpapi_google'
                    ? ['engine' => 'google', 'q' => $query, 'gl' => $country, 'hl' => $country === 'id' ? 'id' : 'en', 'num' => $max]
                    : ['engine' => 'bing', 'q' => $query, 'cc' => strtoupper($country), 'count' => $max];
                $json = self::json(SafeHttp::send('GET', 'https://serpapi.com/search.json?' . http_build_query($params + ['api_key' => (string) Settings::get('research.key_serpapi')]),
                    ['Accept: application/json'], null, 25, false, null, 'http.research'), 'SerpApi');
                if (isset($json['error']) && empty($json['organic_results'])) {
                    if (stripos((string) $json['error'], "hasn't returned any results") !== false) {
                        break;
                    }
                    throw new ApiException('SerpApi: ' . mb_substr((string) $json['error'], 0, 160), 502);
                }
                foreach ($json['organic_results'] ?? [] as $r) {
                    $items[] = [$r['title'] ?? '', $r['link'] ?? '', $r['snippet'] ?? ''];
                }
                break;

            case 'tavily':
                $json = self::json(SafeHttp::send('POST', 'https://api.tavily.com/search', ['Content-Type: application/json', 'Authorization: Bearer ' . Settings::get('research.key')],
                    json_encode(['query' => $query, 'max_results' => $max, 'search_depth' => 'basic', 'include_answer' => false]), 25, false, null, 'http.research'), 'Tavily');
                foreach ($json['results'] ?? [] as $r) {
                    $items[] = [$r['title'] ?? '', $r['url'] ?? '', $r['content'] ?? ''];
                }
                break;

            case 'brave':
                $json = self::json(SafeHttp::send('GET', 'https://api.search.brave.com/res/v1/web/search?' . http_build_query(['q' => $query, 'count' => $max, 'country' => $country]),
                    ['Accept: application/json', 'X-Subscription-Token: ' . self::braveKey()], null, 20, false, null, 'http.research'), 'Brave');
                foreach ($json['web']['results'] ?? [] as $r) {
                    $items[] = [$r['title'] ?? '', $r['url'] ?? '', $r['description'] ?? ''];
                }
                break;
        }

        return array_map(static fn ($i) => ['title' => (string) $i[0], 'url' => (string) $i[1], 'snippet' => (string) $i[2]], $items);
    }

    private static function normalize(array $items, int $max): array
    {
        $out = [];
        foreach ($items as $it) {
            if (! preg_match('#^https?://#i', $it['url']) || isset($out[$it['url']])) {
                continue;
            }
            $out[$it['url']] = [
                'title'   => mb_substr(trim(strip_tags($it['title'])) ?: $it['url'], 0, 200),
                'url'     => mb_substr($it['url'], 0, 500),
                'snippet' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($it['snippet'])) ?? ''), 0, 700),
            ];
            if (count($out) >= $max) {
                break;
            }
        }

        return array_values($out);
    }

    /** Brave: kunci khusus, atau kunci lama `research.key` dari versi sebelumnya. */
    private static function braveKey(): string
    {
        $key = (string) Settings::get('research.key_brave');
        if ($key === '' && Settings::get('research.provider') === 'brave') {
            $key = (string) Settings::get('research.key');
        }

        return $key;
    }

    private static function json(array $res, string $name): array
    {
        $json = json_decode($res['body'], true);
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new ApiException($name . ' menolak API key (HTTP ' . $res['status'] . ').', 502);
        }
        if ($res['status'] === 429) {
            throw new ApiException($name . ': kuota/batas permintaan habis (HTTP 429).', 502);
        }
        if ($res['status'] >= 400 || ! is_array($json)) {
            throw new ApiException($name . ' gagal (HTTP ' . $res['status'] . ').', 502);
        }

        return $json;
    }

    public static function context(array $sources): string
    {
        if (! $sources) {
            return '';
        }
        $lines = [];
        foreach ($sources as $i => $s) {
            $lines[] = '[' . ($i + 1) . '] ' . $s['title'] . "\nURL: " . $s['url'] . "\n" . $s['snippet'];
        }

        return "Hasil pencarian web (" . gmdate('Y-m-d') . "):\n\n" . implode("\n\n", $lines);
    }
}
