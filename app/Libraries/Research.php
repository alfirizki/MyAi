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

    /**
     * Seberapa butuh pertanyaan ini informasi terkini: 0 = tidak, 1 = lemah (kata waktu + bentuk pertanyaan),
     * 2 = kuat (topik yang selalu berubah: harga, kurs, cuaca, jadwal, skor, berita, "siapa presiden sekarang", tahun berjalan…).
     */
    public static function freshness(string $text): int
    {
        $t = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? '') . ' ';
        if (mb_strlen(trim($t)) < 6 || preg_match('/^\s*(apa kabar|halo|hai|hi|hello|selamat (pagi|siang|sore|malam))\b[\s!.?]*$/u', $t)) {
            return 0;
        }
        $strong = '(?:harga|kurs|nilai tukar|cuaca|prakiraan|ramalan cuaca|jadwal|skor|klasemen|hasil pertandingan|hasil laga|live score|berita|kabar terbaru|headline|trending|viral|gempa|banjir|bencana|pemilu|pilkada|quick count|hasil pemilihan|siapa (?:presiden|wakil presiden|menteri|gubernur|bupati|wali ?kota|ketua|ceo|pemenang|juara|pelatih|kapolri|panglima)|juara|pemenang|rilis|peluncuran|versi terbaru|terkini|terbaru|terupdate|paling baru|baru saja|barusan|news|latest|price|weather|score|stock|saham|ihsg|bitcoin|kripto|crypto|inflasi|suku bunga|bi rate|ump|umr|lowongan|promo|diskon)';
        $time = '(?:hari ini|sekarang|saat ini|kini|kemarin|semalam|tadi (?:pagi|siang|malam)|minggu ini|pekan ini|bulan ini|tahun ini|besok|lusa|minggu depan|bulan depan|tahun depan|today|now|currently|this (?:week|month|year)|yesterday|tonight|tomorrow|real ?time|live)';
        $question = '(?:\?|\b(?:apa|apakah|siapa|berapa|kapan|dimana|di mana|bagaimana|gimana|mengapa|kenapa|ada|info|informasi|cek|cari|carikan|tolong|kasih tahu|beritahu|what|who|how much|when|where|is|are)\b)';
        $year = (int) gmdate('Y');
        $hasYear = (bool) preg_match('/\b(' . ($year - 1) . '|' . $year . '|' . ($year + 1) . ')\b/u', $t);
        $strongHit = (bool) preg_match('/(?<!\p{L})' . $strong . '(?!\p{L})/u', $t);
        $timeHit = (bool) preg_match('/(?<!\p{L})' . $time . '(?!\p{L})/u', $t);
        $q = (bool) preg_match('/' . $question . '/u', $t);
        // kata yang sendirinya berarti "terkini" tidak butuh kata waktu/tanya
        $intrinsic = '(?:terkini|terbaru|terupdate|paling baru|baru saja|barusan|berita|kabar terbaru|headline|trending|viral|latest|news|live score|klasemen|skor|kurs|nilai tukar|cuaca|prakiraan|quick count|ihsg|update (?:harga|berita|skor|kasus|cuaca|kurs|jadwal|info))';
        if (preg_match('/(?<!\p{L})' . $intrinsic . '(?!\p{L})/u', $t) || ($strongHit && ($timeHit || $q || $hasYear))) {
            return 2;
        }
        if (($timeHit || $hasYear) && $q) {
            return 1;
        }

        return 0;
    }

    /** Pertanyaan pengguna → kueri mesin pencari: buang kata perintah/basa-basi agar hasil lebih tepat. */
    public static function query(string $text): string
    {
        $q = preg_replace('/\s+/u', ' ', $text) ?? '';
        $q = preg_replace('/(?<!\p{L})(tolong|mohon|coba|dong|deh|ya|yaa|nih|sih|kak|min|bro|gan|please|pls|carikan|cariin|cari(?:kan)? (?:di|lewat) (?:internet|web|google)|cari|search|googling|kasih tahu|beritahu(?:kan)?|aku|saya|mau|ingin|pengen|tahu|info(?:rmasi)? tentang|jelaskan|tentang|dengan sumber|beserta sumber(?:nya)?|sertakan sumber(?:nya)?)(?!\p{L})/iu', ' ', $q) ?? $q;
        // Kata tanya & pengisi membuat mesin pencari mencocokkan kata "siapa"/"apa" (hasil kamus), bukan topiknya.
        $q = preg_replace('/(?<!\p{L})(siapakah|siapa|apakah|apa saja|apa|berapakah|berapa|kapankah|kapan|dimanakah|di ?mana|bagaimanakah|bagaimana|gimana|mengapa|kenapa|nama|namanya|yang|adalah|ialah|itu|sih|kah|who is|who|what is|what|how much)(?!\p{L})/iu', ' ', $q) ?? $q;
        // "saat ini/sekarang" tidak membantu mesin pencari: ganti dengan tahun berjalan.
        $now = (bool) preg_match('/(?<!\p{L})(saat ini|sekarang|kini|yang sedang menjabat|sedang menjabat|terkini|currently|now)(?!\p{L})/iu', $q);
        $q = preg_replace('/(?<!\p{L})(saat ini|sekarang|kini|yang sedang menjabat|sedang menjabat|currently|now)(?!\p{L})/iu', ' ', $q) ?? $q;
        $q = trim(preg_replace('/\s+/u', ' ', preg_replace('/[?!.,;:]+/u', ' ', $q) ?? $q) ?? $q);
        if ($now && ! preg_match('/\b(19|20)\d{2}\b/', $q) && mb_strlen($q) >= 3) {
            $q .= ' ' . self::wibYear();
        }

        return mb_substr(mb_strlen($q) >= 3 ? $q : trim($text), 0, 300);
    }

    private static function wibYear(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y');
    }

    /** Kata inti kueri (tanpa tahun & kata umum) untuk menyaring hasil yang tidak nyambung. */
    public static function keywords(string $query): array
    {
        $stop = ['hari', 'ini', 'itu', 'yang', 'dan', 'atau', 'di', 'ke', 'dari', 'untuk', 'pada', 'dengan', 'terbaru', 'terkini', 'update', 'berita', 'kabar', 'info', 'informasi', 'data', 'tahun', 'bulan', 'minggu', 'the', 'and', 'for', 'of', 'in'];
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, static fn ($w) => mb_strlen($w) >= 3 && ! preg_match('/^\d+$/', $w) && ! in_array($w, $stop, true))));
    }

    /** Buang hasil yang tidak memuat kata inti kueri (mis. kueri "wakil presiden indonesia" → hasil kamus kata "siapa"). */
    public static function relevant(array $items, string $query): array
    {
        $keys = self::keywords($query);
        if (! $keys) {
            return $items;
        }
        $need = count($keys) >= 3 ? 2 : 1;

        return array_values(array_filter($items, static function ($it) use ($keys, $need) {
            $hay = mb_strtolower($it['title'] . ' ' . $it['snippet'] . ' ' . rawurldecode($it['url']));
            $hit = 0;
            foreach ($keys as $k) {
                $hit += str_contains($hay, $k) ? 1 : 0;
            }

            return $hit >= $need;
        }));
    }

    /** @return list<array{title:string,url:string,snippet:string}> */
    public static function search(string $query): array
    {
        self::$lastProvider = null;
        $query = self::query($query);
        $chain = self::chain();
        if ($query === '' || ! $chain) {
            return [];
        }
        $max = max(1, min(10, (int) Settings::get('research.max_results')));
        $error = null;
        // Wikipedia gratis jadi cadangan terakhir bila semua mesin tidak memberi hasil yang nyambung.
        $implicit = ! in_array('wikipedia', $chain, true);
        if ($implicit) {
            $chain[] = 'wikipedia';
        }
        foreach ($chain as $provider) {
            try {
                $raw = self::normalize(self::fetch($provider, $query, $max * 2), $max * 2);
                $out = array_slice(self::relevant($raw, $query), 0, $max);
                if ($raw && ! $out) {
                    log_message('info', '[research] {p}: {n} hasil tidak nyambung dengan "{q}", coba mesin berikutnya', ['p' => $provider, 'n' => count($raw), 'q' => $query]);
                }
            } catch (\Throwable $e) {
                if (! ($implicit && $provider === 'wikipedia')) {
                    $error ??= $e; // galat mesin yang diatur admin lebih berguna daripada galat cadangan Wikipedia
                }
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
                // Header seperti peramban: limiter/bot detection SearXNG menolak permintaan tanpa Accept-Language/Accept-Encoding.
                $headers = ['Accept: application/json', 'Accept-Language: ' . ($country === 'id' ? 'id-ID,id;q=0.9,en;q=0.8' : 'en-US,en;q=0.9'), 'Accept-Encoding: gzip, deflate',
                    'User-Agent: Mozilla/5.0 (compatible; ChatAI-Research/1.0; +self-hosted)'];
                $auth = (string) Settings::get('research.searxng_auth');
                if ($auth !== '' && str_contains($auth, ':')) {
                    $headers[] = 'Authorization: Basic ' . base64_encode($auth);
                }
                $base = rtrim((string) Settings::get('research.url'), '/');
                $json = self::searxJson(SafeHttp::send('GET', $base . '/search?' . http_build_query($params), $headers, null, 20, false, null, 'http.research'));
                // Engine yang dipaksa (mis. google) sering diblokir di IP server atau hasilnya tidak nyambung:
                // coba lagi dengan engine bawaan instance (yang sama dengan saat SearXNG dibuka di browser).
                $useful = static fn (array $j): bool => (bool) self::relevant(array_map(static fn ($r) => ['title' => (string) ($r['title'] ?? ''), 'url' => (string) ($r['url'] ?? ''), 'snippet' => (string) ($r['content'] ?? '')], (array) ($j['results'] ?? [])), $query);
                if (isset($params['engines']) && ! $useful($json)) {
                    $dead = array_map(static fn ($e) => is_array($e) ? (string) ($e[0] ?? '') : (string) $e, (array) ($json['unresponsive_engines'] ?? []));
                    log_message('info', '[research] SearXNG kosong dengan engine {e} (tidak merespons: {d}); coba engine bawaan', ['e' => $params['engines'], 'd' => implode(', ', $dead)]);
                    unset($params['engines']);
                    $json = self::searxJson(SafeHttp::send('GET', $base . '/search?' . http_build_query($params), $headers, null, 20, false, null, 'http.research'));
                }
                foreach ($json['results'] ?? [] as $r) {
                    $items[] = [$r['title'] ?? '', $r['url'] ?? '', $r['content'] ?? ''];
                }
                break;

            case 'wikipedia':
                $lang = $country === 'id' ? 'id' : 'en';
                $json = self::json(SafeHttp::send('GET', 'https://' . $lang . '.wikipedia.org/w/api.php?' . http_build_query([
                    'action' => 'query', 'list' => 'search', 'srsearch' => trim(preg_replace('/\b(19|20)\d{2}\b/', '', $query) ?? $query) ?: $query, 'srlimit' => $max, 'format' => 'json', 'utf8' => 1,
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

    /** Jawaban SearXNG dengan pesan galat yang menunjuk penyebab sebenarnya (bukan "API key"). */
    private static function searxJson(array $res): array
    {
        $json = json_decode($res['body'], true);
        $html = ! is_array($json) && preg_match('/<html|<!doctype/i', substr($res['body'], 0, 500));
        $cloudflare = (bool) preg_match('/cloudflare|cf-ray|cf_chl|challenge-platform|just a moment/i', substr($res['body'], 0, 20000));
        if ($res['status'] === 401) {
            throw new ApiException('SearXNG meminta login (HTTP 401): isi "Login SearXNG" dengan user:sandi Basic Auth.', 502);
        }
        if ($cloudflare && ($res['status'] >= 400 || $html)) {
            throw new ApiException('SearXNG diblokir Cloudflare (HTTP ' . $res['status'] . '): matikan Bot Fight/Under Attack untuk domain SearXNG, atau buat aturan WAF "Skip" untuk path /search.', 502);
        }
        if ($res['status'] === 403) {
            throw new ApiException('SearXNG menolak format JSON (HTTP 403): di settings.yml tambahkan "json" pada search → formats (formats: [html, json]), lalu restart SearXNG.', 502);
        }
        if ($res['status'] === 429) {
            throw new ApiException('SearXNG membatasi permintaan server ini (HTTP 429, limiter/bot detection): set "limiter: false" di settings.yml, atau masukkan IP server aplikasi ke pass_ip di limiter.toml.', 502);
        }
        if ($res['status'] >= 400) {
            throw new ApiException('SearXNG gagal (HTTP ' . $res['status'] . ').', 502);
        }
        if (! is_array($json)) {
            throw new ApiException('SearXNG tidak mengembalikan JSON' . ($html ? ' (yang diterima halaman HTML: cek URL, login, atau format JSON di settings.yml)' : '') . '.', 502);
        }

        return $json;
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

        return 'Hasil pencarian web (diambil ' . \App\Libraries\Period::wib(\App\Libraries\Util::now()) . '). Untuk fakta terkini, utamakan sumber ini dibanding pengetahuan bawaan model, '
            . "sebutkan sumbernya dengan [n], dan katakan terus terang bila sumber tidak memuat jawabannya:\n\n" . implode("\n\n", $lines);
    }
}
