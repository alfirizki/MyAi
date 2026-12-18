<?php

namespace App\Libraries;

/**
 * Pencarian web untuk skill Research. Mendukung SearXNG (self-hosted, gratis), Tavily, dan Brave Search.
 * Semua panggilan lewat SafeHttp (anti-SSRF). Hasil: daftar sumber bernomor untuk sitasi [n].
 */
final class Research
{
    public static function configured(): bool
    {
        $p = Settings::get('research.provider');

        return match ($p) {
            'searxng' => Settings::get('research.url') !== '',
            'tavily', 'brave' => Settings::get('research.key') !== '',
            default => false,
        };
    }

    /** @return list<array{title:string,url:string,snippet:string}> */
    public static function search(string $query): array
    {
        $query = mb_substr(trim(preg_replace('/\s+/', ' ', $query) ?? ''), 0, 300);
        if ($query === '' || ! self::configured()) {
            return [];
        }
        $max = max(1, min(10, (int) Settings::get('research.max_results')));
        $provider = Settings::get('research.provider');
        $items = [];
        if ($provider === 'searxng') {
            $url = rtrim((string) Settings::get('research.url'), '/') . '/search?' . http_build_query(['q' => $query, 'format' => 'json', 'language' => 'id-ID', 'safesearch' => 1]);
            $json = self::json(SafeHttp::send('GET', $url, ['Accept: application/json'], null, 20, false, null, 'http.research'));
            foreach ($json['results'] ?? [] as $r) {
                $items[] = ['title' => (string) ($r['title'] ?? ''), 'url' => (string) ($r['url'] ?? ''), 'snippet' => (string) ($r['content'] ?? '')];
            }
        } elseif ($provider === 'tavily') {
            $json = self::json(SafeHttp::send('POST', 'https://api.tavily.com/search', ['Content-Type: application/json', 'Authorization: Bearer ' . Settings::get('research.key')],
                json_encode(['query' => $query, 'max_results' => $max, 'search_depth' => 'basic', 'include_answer' => false]), 25, false, null, 'http.research'));
            foreach ($json['results'] ?? [] as $r) {
                $items[] = ['title' => (string) ($r['title'] ?? ''), 'url' => (string) ($r['url'] ?? ''), 'snippet' => (string) ($r['content'] ?? '')];
            }
        } elseif ($provider === 'brave') {
            $json = self::json(SafeHttp::send('GET', 'https://api.search.brave.com/res/v1/web/search?' . http_build_query(['q' => $query, 'count' => $max]),
                ['Accept: application/json', 'X-Subscription-Token: ' . Settings::get('research.key')], null, 20, false, null, 'http.research'));
            foreach ($json['web']['results'] ?? [] as $r) {
                $items[] = ['title' => (string) ($r['title'] ?? ''), 'url' => (string) ($r['url'] ?? ''), 'snippet' => strip_tags((string) ($r['description'] ?? ''))];
            }
        }
        $out = [];
        foreach ($items as $it) {
            if (! preg_match('#^https?://#i', $it['url']) || isset($out[$it['url']])) {
                continue;
            }
            $out[$it['url']] = ['title' => mb_substr(trim(strip_tags($it['title'])) ?: $it['url'], 0, 200), 'url' => mb_substr($it['url'], 0, 500), 'snippet' => mb_substr(trim(strip_tags($it['snippet'])), 0, 700)];
            if (count($out) >= $max) {
                break;
            }
        }

        return array_values($out);
    }

    private static function json(array $res): array
    {
        $json = json_decode($res['body'], true);
        if ($res['status'] >= 400 || ! is_array($json)) {
            throw new ApiException('Mesin pencari gagal (HTTP ' . $res['status'] . ').', 502);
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
