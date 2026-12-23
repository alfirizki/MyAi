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

    /** Engine SearXNG cadangan bila engine bawaan instance gagal (nama yang tidak ada diabaikan SearXNG). */
    public const SEARX_FALLBACK = 'bing,yahoo,keenable,brave,mojeek,startpage,qwant,yandex,wikipedia';

    /** Percobaan SearXNG yang kosong karena engine gagal, selama satu permintaan chat. */
    public static array $searxDead = [];

    /** Catatan langkah pencarian terakhir (untuk diagnosis admin saat hasil kosong). */
    public static array $trail = [];

    public static function trace(string $line): void
    {
        if (count(self::$trail) < 30) {
            self::$trail[] = $line;
        }
    }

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
        // Mencari tahu orang/lembaga/tempat tertentu ("siapa itu …", profil, gelar akademik, nama diri berhuruf kapital):
        // pengetahuan model sering tidak memuatnya, jadi cari di web.
        if (self::isLookup($text)) {
            return 1;
        }
        if (($timeHit || $hasYear) && $q) {
            return 1;
        }

        return 0;
    }

    /** Pertanyaan tentang entitas tertentu (orang, lembaga, produk, tempat) yang perlu dicari di web. */
    public static function isLookup(string $text): bool
    {
        $t = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? '') . ' ';
        // "siapa itu X", "siapakah X", "kenal X", "profil/biodata/biografi X", "who is X"
        if (preg_match('/(?<!\p{L})(siapa ?itu|siapakah|siapa sih|siapa sebenarnya|kenal(?:kah)?(?: dengan| sama)?|tahu(?:kah)? (?:tentang|soal)|profil|biodata|biografi|riwayat hidup|rekam jejak|who is|who are|who was)(?!\p{L})\s*\S+/u', $t)) {
            return true;
        }
        // gelar akademik/profesi → hampir pasti nama orang (S.ST., M.Kes, S.Kom, Dr., Prof., S.H., M.M., Ir., dr.)
        $degree = '/(?<![\p{L}.])(s\.? ?st|s\.? ?tr|m\.? ?kes|s\.? ?kep|s\.? ?keb|ns|am\.? ?keb|s\.? ?kom|m\.? ?kom|s\.? ?pd|m\.? ?pd|s\.? ?h|m\.? ?h|s\.? ?e|m\.? ?m|s\.? ?t|m\.? ?t|s\.? ?si|m\.? ?si|s\.? ?sos|s\.? ?ag|s\.? ?psi|s\.? ?ked|sp\.? ?[a-z]{1,3}|ph\.? ?d|mba|dr|drg|prof|ir|hj?)\.(?!\p{L})/u';
        if (preg_match_all($degree, $t) >= 1 && preg_match('/,\s*\p{L}/u', $text) || preg_match_all($degree, $t) >= 2) {
            return true;
        }
        // "siapa/apa/di mana" + nama diri berhuruf kapital (≥2 kata), mis. "apa itu Institut Kesehatan Helvetia?"
        if (preg_match('/(?<!\p{L})(siapa|apa itu|apakah itu|di ?mana|dimana|alamat|lokasi|kapan)(?!\p{L})/iu', $text)
            && preg_match('/(?<![.!?]\s)(?<!^)\b\p{Lu}[\p{L}\d]+(?:\s+\p{Lu}[\p{L}\d]+)+/u', $text)) {
            return true;
        }

        return false;
    }

    /** Pertanyaan pengguna → kueri mesin pencari: buang kata perintah/basa-basi agar hasil lebih tepat. */
    public static function query(string $text): string
    {
        $q = preg_replace('/\s+/u', ' ', $text) ?? '';
        $q = preg_replace('/(?<!\p{L})(tolong|mohon|coba|dong|deh|ya|yaa|nih|sih|kak|min|bro|gan|please|pls|carikan|cariin|cari(?:kan)? (?:di|lewat) (?:internet|web|google)|cari|search|googling|kasih tahu|beritahu(?:kan)?|aku|saya|mau|ingin|pengen|tahu|info(?:rmasi)? tentang|jelaskan|tentang|dengan sumber|beserta sumber(?:nya)?|sertakan sumber(?:nya)?)(?!\p{L})/iu', ' ', $q) ?? $q;
        // Kata tanya & pengisi membuat mesin pencari mencocokkan kata "siapa"/"apa" (hasil kamus), bukan topiknya.
        $q = preg_replace('/(?<!\p{L})(siapakah|siapa|apakah|apa saja|apa|berapakah|berapa|kapankah|kapan|dimanakah|di ?mana|bagaimanakah|bagaimana|gimana|mengapa|kenapa|nama|namanya|yang|adalah|ialah|itu|sih|kah|who is|who|what is|what|how much)(?!\p{L})/iu', ' ', $q) ?? $q;
        // Gelar akademik/profesi mengacaukan pencarian nama ("SST., M.Kes" → kata "kes"): buang.
        $q = preg_replace('/(?<![\p{L}])(s\.? ?st|s\.? ?tr|m\.? ?kes|s\.? ?kep|s\.? ?keb|am\.? ?keb|s\.? ?kom|m\.? ?kom|s\.? ?pd|m\.? ?pd|s\.? ?h|m\.? ?h|s\.? ?e|m\.? ?m|s\.? ?t|m\.? ?t|s\.? ?si|m\.? ?si|s\.? ?sos|s\.? ?ag|s\.? ?psi|s\.? ?ked|ph\.? ?d|mba|drg|prof)\.?(?=[\s,?!.]|$)/iu', ' ', $q) ?? $q;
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
        $stop = ['siapa', 'siapakah', 'apa', 'apakah', 'berapa', 'kapan', 'dimana', 'mana', 'bagaimana', 'gimana', 'mengapa', 'kenapa', 'nama', 'sekarang', 'saat', 'kini', 'adalah', 'tolong', 'dong', 'hari', 'ini', 'itu', 'yang', 'dan', 'atau', 'di', 'ke', 'dari', 'untuk', 'pada', 'dengan', 'terbaru', 'terkini', 'update', 'berita', 'kabar', 'info', 'informasi', 'data', 'tahun', 'bulan', 'minggu', 'the', 'and', 'for', 'of', 'in'];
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
        $cacheKey = 'research_' . md5(implode(',', $chain) . '|' . Settings::get('research.searxng_engines') . '|' . $max . '|' . mb_strtolower($query));
        if (ENVIRONMENT !== 'testing' && is_array($hit = cache($cacheKey))) {
            self::$lastProvider = $hit['p'];

            return $hit['r'];
        }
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
                self::trace(self::LABELS[$provider] . ' "' . $query . '": ' . count($raw) . ' hasil, ' . count($out) . ' nyambung');
                if ($raw && ! $out) {
                    log_message('info', '[research] {p}: {n} hasil tidak nyambung dengan "{q}", coba mesin berikutnya', ['p' => $provider, 'n' => count($raw), 'q' => $query]);
                }
            } catch (\Throwable $e) {
                self::trace(self::LABELS[$provider] . ' "' . $query . '": gagal — ' . mb_substr($e->getMessage(), 0, 160));
                if (! ($implicit && $provider === 'wikipedia')) {
                    $error ??= $e; // galat mesin yang diatur admin lebih berguna daripada galat cadangan Wikipedia
                }
                log_message('warning', '[research] {p} gagal: {e}', ['p' => $provider, 'e' => $e->getMessage()]);

                continue;
            }
            if ($out) {
                self::$lastProvider = $provider;
                if (ENVIRONMENT !== 'testing') {
                    cache()->save($cacheKey, ['p' => $provider, 'r' => $out], 600); // pertanyaan sama dalam 10 menit tidak mencari ulang
                }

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
                // Percobaan bertahap sampai ada hasil yang nyambung:
                // 1) sesuai pengaturan, 2) tanpa engine paksa (engine bawaan instance), 3) bahasa "auto" seperti di browser.
                // language=id-ID membuat sebagian engine (keenable, yahoo, …) tidak mengembalikan apa-apa.
                $useful = static fn (array $j): bool => (bool) self::relevant(array_map(static fn ($r) => ['title' => (string) ($r['title'] ?? ''), 'url' => (string) ($r['url'] ?? ''), 'snippet' => (string) ($r['content'] ?? '')], (array) ($j['results'] ?? [])), $query);
                $attempts = [$params];
                if (isset($params['engines'])) {
                    $attempts[] = array_diff_key($params, ['engines' => 1]);
                }
                $attempts[] = ['language' => 'auto'] + array_diff_key($params, ['engines' => 1]);
                // 4) engine cadangan: engine bawaan instance (mis. google cse/duckduckgo) sering ditangguhkan atau kehabisan waktu
                //    di IP server, sementara engine lain (yang mungkin hanya aktif di preferensi browser) tetap jalan.
                $attempts[] = ['language' => 'auto', 'engines' => self::SEARX_FALLBACK] + array_diff_key($params, ['engines' => 1]);
                $json = [];
                foreach ($attempts as $n => $try) {
                    $sig = ($try['engines'] ?? '*') . '|' . $try['language'];
                    if (isset(self::$searxDead[$sig]) && $n < count($attempts) - 1) {
                        continue; // percobaan ini sudah kosong untuk kueri sebelumnya: jangan membebani engine yang sedang ditangguhkan
                    }
                    $json = self::searxJson(SafeHttp::send('GET', $base . '/search?' . http_build_query($try), $headers, null, 20, false, null, 'http.research'));
                    $dead = array_map(static fn ($e) => is_array($e) ? implode(' ', array_map('strval', $e)) : (string) $e, (array) ($json['unresponsive_engines'] ?? []));
                    self::trace('SearXNG ' . (isset($try['engines']) ? 'engine ' . $try['engines'] : 'engine bawaan') . ', bahasa ' . $try['language'] . ': '
                        . count((array) ($json['results'] ?? [])) . ' hasil' . ($dead ? ' (tidak merespons: ' . mb_substr(implode(', ', $dead), 0, 120) . ')' : ''));
                    if ($useful($json)) {
                        break;
                    }
                    if (! ($json['results'] ?? []) && $dead) {
                        self::$searxDead[$sig] = true;
                    }
                }
                foreach ($json['results'] ?? [] as $r) {
                    $items[] = [$r['title'] ?? '', $r['url'] ?? '', $r['content'] ?? '', $r['publishedDate'] ?? ''];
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
                    $items[] = [$r['title'] ?? '', $r['link'] ?? '', $r['snippet'] ?? '', $r['date'] ?? ''];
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

        return array_map(static fn ($i) => ['title' => (string) $i[0], 'url' => (string) $i[1], 'snippet' => (string) $i[2], 'date' => is_string($i[3] ?? null) ? $i[3] : ''], $items);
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
            $ts = ($it['date'] ?? '') !== '' ? strtotime((string) $it['date']) : false;
            if ($ts && $ts > 946684800 && $ts < time() + 86400 * 2) {
                $out[$it['url']]['date'] = gmdate('Y-m-d', $ts);
            }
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

    /**
     * Kueri pencarian yang disusun AI dari percakapan: melengkapi rujukan ("umurnya" → nama orang dari pesan sebelumnya),
     * menambah tahun untuk kondisi terkini, dan memecah pertanyaan majemuk. Gagal/nonaktif → kueri kata kunci biasa.
     *
     * @param list<array{role:string,content:mixed}> $history pesan sebelumnya (tanpa system)
     * @param callable(array $messages):string|null $ask pemanggil model (null = tanpa AI)
     * @return list<string>
     */
    public static function plan(string $text, array $history, ?callable $ask): array
    {
        $fallback = [self::query($text)];
        if ($ask === null || ! Settings::get('research.smart_query') || trim($text) === '') {
            return $fallback;
        }
        $ctx = [];
        foreach (array_slice($history, -4) as $m) {
            $c = is_string($m['content'] ?? null) ? $m['content'] : '';
            // buang konteks hasil web lama agar prompt tetap kecil
            $c = preg_replace('/^Hasil pencarian web.*?\n---\nPertanyaan: /su', '', $c) ?? $c;
            if (trim($c) !== '') {
                $ctx[] = ($m['role'] === 'assistant' ? 'Asisten: ' : 'Pengguna: ') . mb_substr(trim(preg_replace('/\s+/u', ' ', $c) ?? ''), 0, 400);
            }
        }
        $today = Period::wib(Util::now(), false);
        $messages = [
            ['role' => 'system', 'content' => "Anda penyusun kueri mesin pencari. Hari ini: {$today}.\n"
                . "Tulis 1 sampai 3 kueri pencarian web yang singkat (2–8 kata) untuk menemukan jawaban pertanyaan terakhir pengguna.\n"
                . "- Lengkapi rujukan yang hilang dari percakapan (mis. \"umurnya\" → nama orangnya).\n"
                . "- Untuk kondisi saat ini (jabatan, harga, jadwal, berita), sertakan tahun berjalan.\n"
                . "- Pecah pertanyaan yang menanyakan beberapa hal menjadi kueri terpisah.\n"
                . "- Pakai bahasa yang paling banyak sumbernya: Indonesia untuk topik Indonesia; topik global boleh satu kueri bahasa Inggris.\n"
                . "- Tanpa kata tanya, tanpa tanda kutip, tanpa operator, tanpa gelar akademik (S.ST., M.Kes, Dr., …).\n"
                . "- Untuk pertanyaan tentang orang/lembaga: kueri pertama cukup nama lengkapnya saja (tanpa tambahan seperti profil/biografi); kueri berikutnya boleh nama + instansi/bidang bila diketahui dari percakapan.\n"
                . 'Balas HANYA JSON: {"queries":["kueri 1","kueri 2"]}'],
            ['role' => 'user', 'content' => ($ctx ? "Percakapan sebelumnya:\n" . implode("\n", $ctx) . "\n\n" : '') . 'Pertanyaan terakhir: ' . mb_substr($text, 0, 600)],
        ];
        try {
            $raw = $ask($messages);
        } catch (\Throwable $e) {
            log_message('info', '[research] penyusun kueri AI gagal: {e}', ['e' => $e->getMessage()]);

            return $fallback;
        }
        $json = preg_match('/\{.*\}/su', (string) $raw, $m) ? json_decode($m[0], true) : null;
        $out = [];
        foreach ((array) ($json['queries'] ?? []) as $q) {
            $q = is_string($q) ? trim(preg_replace('/[\x00-\x1f"]+/u', ' ', $q) ?? '') : '';
            if (mb_strlen($q) >= 3 && mb_strlen($q) <= 120 && ! in_array(mb_strtolower($q), array_map('mb_strtolower', $out), true)) {
                $out[] = $q;
            }
        }

        if ($out && self::isLookup($text) && ! in_array(mb_strtolower($fallback[0]), array_map('mb_strtolower', $out), true)) {
            array_unshift($out, $fallback[0]); // nama polos selalu dicari lebih dulu
        }

        return $out ? array_slice($out, 0, 3) : $fallback;
    }

    /**
     * Pencarian beberapa kueri → gabung, buang duplikat, urutkan menurut relevansi, sumber tepercaya, dan kebaruan.
     *
     * @param list<string> $queries
     * @return list<array{title:string,url:string,snippet:string}>
     */
    public static function searchMany(string $question, array $queries): array
    {
        $queries = array_values(array_unique(array_filter(array_map('trim', $queries))));
        if (! $queries) {
            return self::search($question);
        }
        $max = max(1, min(10, (int) Settings::get('research.max_results')));
        $all = [];
        $error = null;
        $provider = null;
        foreach (array_slice($queries, 0, 3) as $qi => $q) {
            try {
                foreach (self::search($q) as $pos => $it) {
                    $provider ??= self::$lastProvider;
                    if (! isset($all[$it['url']])) {
                        $all[$it['url']] = $it + ['_hits' => 0, '_pos' => $pos + $qi * 0.5];
                    }
                    $all[$it['url']]['_hits']++;
                }
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }
        self::$lastProvider = $provider;
        if (! $all) {
            if ($error) {
                throw $error instanceof ApiException ? $error : new ApiException('Mesin pencari gagal.', 502);
            }

            return [];
        }
        $ranked = self::rank(array_values($all), $question . ' ' . implode(' ', $queries), self::freshness($question) > 0);

        return array_map(static fn ($r) => array_diff_key($r, ['_hits' => 1, '_pos' => 1, '_score' => 1]), array_slice($ranked, 0, $max));
    }

    /** Permintaan riset mendalam: laporan/kajian/analisis, bukan sekadar pertanyaan singkat. */
    public static function isDeep(string $text): bool
    {
        return (bool) preg_match('/(?<!\p{L})(riset mendalam|riset lengkap|riset menyeluruh|deep research|deep dive|laporan riset|kajian(?: mendalam| lengkap)?|studi literatur|tinjauan pustaka|literature review|analisis mendalam|analisa mendalam|analisis lengkap|telaah|bandingkan secara lengkap|riset pasar|market research|analisis kompetitor|analisis pesaing)(?!\p{L})/iu', $text);
    }

    /**
     * Riset mendalam bertahap (terinspirasi teknik GPT Researcher, STORM, deep-research, node-DeepResearch, MindSearch):
     * 1) rencana: sub-pertanyaan dari beberapa sudut pandang + kueri, 2) putaran pencarian & membaca halaman,
     * 3) refleksi: AI menilai celah informasi dan menyusun kueri lanjutan, 4) ulangi sesuai jumlah putaran.
     * Dibatasi jumlah kueri, halaman, dan waktu agar aman di server kecil.
     *
     * @param callable(array $messages):string $ask pemanggil model
     * @param callable(string):void|null $status pelapor kemajuan
     * @return array{sources:list<array>,extracts:array<string,string>,queries:list<string>,plan:list<string>,gaps:list<string>}
     */
    public static function deep(string $question, array $history, callable $ask, ?callable $status = null): array
    {
        $say = static function (string $m) use ($status): void {
            if ($status) {
                $status($m);
            }
        };
        $rounds = max(1, min(3, (int) Settings::get('research.deep_rounds')));
        $max = max(6, min(12, (int) Settings::get('research.max_results') * 2));
        $deadline = microtime(true) + 75;
        $today = Period::wib(Util::now(), false);

        // 1) Rencana riset (perspektif ala STORM, sub-pertanyaan ala GPT Researcher/MindSearch)
        $say('Merencanakan riset…');
        $plan = [];
        $queries = [];
        try {
            $raw = $ask([
                ['role' => 'system', 'content' => "Anda perencana riset. Hari ini: {$today}.\n"
                    . "Pecah permintaan pengguna menjadi 3–5 sub-pertanyaan yang bersama-sama memberi gambaran utuh dan objektif, dari sudut pandang berbeda "
                    . "(mis. data/angka terbaru, latar belakang, pemain/pihak terkait, regulasi, risiko/kritik, tren ke depan — pilih yang relevan).\n"
                    . "Untuk tiap sub-pertanyaan tulis 1 kueri mesin pencari singkat (2–8 kata, tanpa kata tanya, sertakan tahun bila soal kondisi terkini).\n"
                    . 'Balas HANYA JSON: {"plan":[{"q":"sub-pertanyaan","search":"kueri"}]}'],
                ['role' => 'user', 'content' => self::historyText($history) . 'Permintaan riset: ' . mb_substr($question, 0, 800)],
            ]);
            $json = preg_match('/\{.*\}/su', (string) $raw, $m) ? json_decode($m[0], true) : null;
            foreach ((array) ($json['plan'] ?? []) as $p) {
                $sq = is_array($p) ? trim((string) ($p['q'] ?? '')) : '';
                $kq = is_array($p) ? self::cleanQuery((string) ($p['search'] ?? '')) : '';
                if ($sq !== '' && $kq !== '') {
                    $plan[] = mb_substr($sq, 0, 200);
                    $queries[] = $kq;
                }
            }
        } catch (\Throwable $e) {
            log_message('info', '[research] rencana riset gagal: {e}', ['e' => $e->getMessage()]);
        }
        if (! $queries) {
            $queries = self::plan($question, $history, $ask);
        }
        $queries = array_slice(array_values(array_unique($queries)), 0, 5);

        $all = [];
        $extracts = [];
        $used = [];
        $gaps = [];
        $keys = $question . ' ' . implode(' ', $plan);
        for ($round = 1; $round <= $rounds && $queries && microtime(true) < $deadline; $round++) {
            // 2) Putaran pencarian (lebar) + membaca halaman teratas yang belum dibaca
            $say('Putaran ' . $round . ': mencari ' . implode(' · ', $queries));
            foreach ($queries as $qi => $q) {
                if (microtime(true) > $deadline) {
                    break;
                }
                $used[] = $q;
                try {
                    foreach (self::search($q) as $pos => $it) {
                        $all[$it['url']] ??= $it + ['_hits' => 0, '_pos' => $pos + $qi * 0.3 + ($round - 1) * 0.5];
                        $all[$it['url']]['_hits']++;
                    }
                } catch (\Throwable $e) {
                    self::trace('gagal: ' . $e->getMessage());
                }
            }
            $ranked = self::rank(array_values($all), $keys . ' ' . implode(' ', $used), self::freshness($question) > 0);
            $toRead = array_values(array_filter(array_slice($ranked, 0, $round === 1 ? 4 : 6), static fn ($r) => ! isset($extracts[$r['url']])));
            if ($toRead && microtime(true) < $deadline - 5) {
                $say('Membaca ' . count($toRead) . ' halaman sumber…');
                $extracts += self::readPages(array_slice($toRead, 0, $round === 1 ? 4 : 2), $keys, $round === 1 ? 4 : 2);
            }
            if ($round === $rounds || microtime(true) > $deadline - 15) {
                break;
            }
            // 3) Refleksi ala node-DeepResearch/deep-research: apa yang belum terjawab → kueri lanjutan
            $say('Menilai celah informasi…');
            $notes = [];
            foreach (array_slice($ranked, 0, 8) as $i => $r) {
                $notes[] = '- ' . $r['title'] . ': ' . mb_substr($extracts[$r['url']] ?? $r['snippet'], 0, 350);
            }
            $queries = [];
            try {
                $raw = $ask([
                    ['role' => 'system', 'content' => "Anda peninjau riset. Hari ini: {$today}.\nBandingkan sub-pertanyaan dengan temuan sementara. "
                        . "Sebutkan maksimal 3 celah (hal penting yang belum terjawab, data yang bertentangan, atau perlu sumber primer) dan kueri pencarian baru untuk menutupnya. "
                        . "Jangan ulangi kueri yang sudah dipakai. Bila sudah cukup, kosongkan daftar.\n"
                        . 'Balas HANYA JSON: {"gaps":["..."],"queries":["..."]}'],
                    ['role' => 'user', 'content' => 'Permintaan: ' . mb_substr($question, 0, 500) . "\nSub-pertanyaan:\n- " . implode("\n- ", $plan ?: [$question])
                        . "\nKueri yang sudah dipakai: " . implode('; ', $used) . "\nTemuan sementara:\n" . implode("\n", $notes)],
                ]);
                $json = preg_match('/\{.*\}/su', (string) $raw, $m) ? json_decode($m[0], true) : null;
                foreach (array_slice((array) ($json['gaps'] ?? []), 0, 3) as $g) {
                    if (is_string($g) && trim($g) !== '') {
                        $gaps[] = mb_substr(trim($g), 0, 200);
                    }
                }
                foreach (array_slice((array) ($json['queries'] ?? []), 0, 3) as $q) {
                    $q = is_string($q) ? self::cleanQuery($q) : '';
                    if ($q !== '' && ! in_array(mb_strtolower($q), array_map('mb_strtolower', $used), true)) {
                        $queries[] = $q;
                    }
                }
            } catch (\Throwable $e) {
                log_message('info', '[research] refleksi gagal: {e}', ['e' => $e->getMessage()]);
            }
        }
        $ranked = self::rank(array_values($all), $keys . ' ' . implode(' ', $used), self::freshness($question) > 0);
        $sources = array_map(static fn ($r) => array_diff_key($r, ['_hits' => 1, '_pos' => 1, '_score' => 1]), array_slice($ranked, 0, $max));
        $keep = array_flip(array_column($sources, 'url'));

        return ['sources' => $sources, 'extracts' => array_intersect_key($extracts, $keep), 'queries' => $used, 'plan' => $plan, 'gaps' => $gaps];
    }

    /** Instruksi penulisan laporan riset mendalam (kerangka ala STORM: rencana → kerangka → tulis dengan sitasi). */
    public static function deepBrief(array $plan, array $gaps): string
    {
        return "Mode riset mendalam. Tulis laporan riset dalam bahasa pengguna.\n"
            . ($plan ? "Sub-pertanyaan yang diteliti:\n- " . implode("\n- ", $plan) . "\n" : '')
            . ($gaps ? "Celah yang sempat dicari ulang:\n- " . implode("\n- ", $gaps) . "\n" : '')
            . "Susun: Ringkasan eksekutif (3–5 poin) → satu bagian per sub-pertanyaan dengan angka, tanggal, dan sitasi [n] → analisis lintas sumber "
            . "→ data yang bertentangan → keterbatasan riset → implikasi/rekomendasi → Sumber. Jangan menulis klaim tanpa sitasi bila sumber tersedia.";
    }

    private static function cleanQuery(string $q): string
    {
        $q = trim(preg_replace('/[\x00-\x1f"]+/u', ' ', $q) ?? '');

        return mb_strlen($q) >= 3 && mb_strlen($q) <= 120 ? $q : '';
    }

    private static function historyText(array $history): string
    {
        $ctx = [];
        foreach (array_slice($history, -4) as $m) {
            $c = is_string($m['content'] ?? null) ? $m['content'] : '';
            $c = preg_replace('/^Hasil pencarian web.*?\n---\nPertanyaan: /su', '', $c) ?? $c;
            if (trim($c) !== '') {
                $ctx[] = ($m['role'] === 'assistant' ? 'Asisten: ' : 'Pengguna: ') . mb_substr(trim(preg_replace('/\s+/u', ' ', $c) ?? ''), 0, 400);
            }
        }

        return $ctx ? "Percakapan sebelumnya:\n" . implode("\n", $ctx) . "\n\n" : '';
    }

    /** Domain yang umumnya tepercaya untuk fakta/berita (bonus peringkat, bukan penyaring). */
    private const TRUSTED = '/(\.go\.id|\.ac\.id|\.gov|\.edu|wikipedia\.org|kompas\.(com|id)|detik\.com|tempo\.co|antaranews\.com|cnnindonesia\.com|cnbcindonesia\.com|liputan6\.com|tribunnews\.com|kumparan\.com|katadata\.co\.id|bisnis\.com|kontan\.co\.id|republika\.co\.id|okezone\.com|idntimes\.com|bbc\.(com|co\.uk)|reuters\.com|apnews\.com|bloomberg\.com|theguardian\.com|nytimes\.com|cnn\.com|bi\.go\.id|bps\.go\.id|bmkg\.go\.id|logammulia\.com)$/i';

    /** @return list<array> diurutkan dari skor tertinggi */
    public static function rank(array $items, string $question, bool $fresh): array
    {
        $keys = self::keywords($question);
        $now = time();
        foreach ($items as &$it) {
            $hay = mb_strtolower($it['title'] . ' ' . $it['snippet'] . ' ' . rawurldecode($it['url']));
            $hit = 0;
            foreach ($keys as $k) {
                $hit += str_contains($hay, $k) ? 1 : 0;
            }
            $score = $keys ? 4 * $hit / count($keys) : 0;
            $score += 1.2 * max(0, ($it['_hits'] ?? 1) - 1);                       // muncul di beberapa kueri
            $score += max(0, 1.5 - 0.15 * ($it['_pos'] ?? 5));                       // urutan dari mesin pencari
            $host = (string) parse_url($it['url'], PHP_URL_HOST);
            $score += preg_match(self::TRUSTED, $host) ? 1.5 : 0;
            if (! empty($it['date']) && ($ts = strtotime($it['date']))) {
                $days = ($now - $ts) / 86400;
                $score += $fresh ? ($days <= 7 ? 2 : ($days <= 31 ? 1 : ($days > 730 ? -1 : 0))) : 0;
            }
            $it['_score'] = round($score, 3);
        }
        unset($it);
        usort($items, static fn ($a, $b) => $b['_score'] <=> $a['_score']);

        return $items;
    }

    /**
     * Baca isi beberapa halaman teratas dan ambil paragraf yang paling relevan, supaya AI tidak hanya mengandalkan
     * cuplikan pendek mesin pencari. Dibatasi ukuran (600 KB/halaman) dan total waktu agar aman di server kecil.
     *
     * @return array<string,string> url → cuplikan isi
     */
    public static function readPages(array $sources, string $question, ?int $limit = null): array
    {
        $limit ??= max(0, min(5, (int) Settings::get('research.read_pages')));
        if ($limit === 0 || ! $sources) {
            return [];
        }
        $keys = self::keywords($question);
        $deadline = microtime(true) + 14;
        $out = [];
        foreach (array_slice($sources, 0, $limit) as $s) {
            $left = (int) floor($deadline - microtime(true));
            if ($left < 2) {
                break;
            }
            if (preg_match('#\.(pdf|docx?|xlsx?|pptx?|zip|jpe?g|png|gif|mp4|mp3)(\?|$)#i', $s['url'])) {
                continue;
            }
            try {
                $text = self::pageText(self::download($s['url'], min(7, $left)));
            } catch (\Throwable $e) {
                log_message('info', '[research] gagal membaca {u}: {e}', ['u' => $s['url'], 'e' => $e->getMessage()]);

                continue;
            }
            if (($pick = self::bestParagraphs($text, $keys, 1400)) !== '') {
                $out[$s['url']] = $pick;
            }
        }

        return $out;
    }

    private static function download(string $url, int $timeout): string
    {
        $buf = '';
        $limit = 600 * 1024;
        $stop = new \RuntimeException('cukup');
        try {
            $res = SafeHttp::send('GET', $url, ['Accept: text/html,application/xhtml+xml', 'Accept-Language: id-ID,id;q=0.9,en;q=0.8', 'Accept-Encoding: gzip, deflate',
                'User-Agent: Mozilla/5.0 (compatible; ChatAI-Research/1.0; +self-hosted)'], null, $timeout, false, static function (string $chunk) use (&$buf, $limit, $stop): void {
                    $buf .= $chunk;
                    if (strlen($buf) >= $limit) {
                        throw $stop;
                    }
                }, 'http.research_page');
        } catch (\RuntimeException $e) {
            if ($e !== $stop) {
                throw $e;
            }

            return $buf;
        }
        if ($res['status'] >= 300) {
            throw new ApiException('HTTP ' . $res['status'], 502);
        }

        return $buf !== '' ? $buf : (string) $res['body'];
    }

    /** HTML → teks paragraf (tanpa skrip, menu, kaki halaman). */
    public static function pageText(string $html): string
    {
        if (! preg_match('/<(html|body|p|div)\b/i', substr($html, 0, 4000))) {
            return '';
        }
        if (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($html, 0, 3000), $m) && ! preg_match('/utf-?8/i', $m[1])) {
            $html = @mb_convert_encoding($html, 'UTF-8', $m[1]) ?: $html;
        }
        $html = preg_replace('#<(script|style|noscript|svg|nav|header|footer|aside|form|iframe|template)\b.*?</\1>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<!--.*?-->#s', ' ', $html) ?? $html;
        $html = preg_replace('#</?(p|div|li|h[1-6]|tr|br|section|article|blockquote|td|th|dd|dt)\b[^>]*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach (preg_split('/\n+/u', $text) ?: [] as $l) {
            $l = trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l) ?? '');
            if (mb_strlen($l) >= 40) {
                $lines[] = $l;
            }
        }

        return implode("\n", $lines);
    }

    /** Paragraf dengan kata inti terbanyak, dikembalikan sesuai urutan aslinya. */
    public static function bestParagraphs(string $text, array $keys, int $budget): string
    {
        if ($text === '') {
            return '';
        }
        $paras = preg_split('/\n/u', $text) ?: [];
        $scored = [];
        foreach ($paras as $i => $p) {
            $low = mb_strtolower($p);
            $hit = 0;
            foreach ($keys as $k) {
                $hit += substr_count($low, $k) > 0 ? 1 : 0;
            }
            if ($hit > 0 || ! $keys) {
                $scored[$i] = $hit + min(1, mb_strlen($p) / 400);
            }
        }
        arsort($scored);
        $chosen = [];
        $used = 0;
        foreach (array_keys($scored) as $i) {
            $p = mb_substr($paras[$i], 0, 600);
            if ($used + mb_strlen($p) > $budget && $chosen) {
                break;
            }
            $chosen[$i] = $p;
            $used += mb_strlen($p);
        }
        ksort($chosen);

        return implode(' … ', $chosen);
    }

    public static function context(array $sources, array $extracts = []): string
    {
        if (! $sources) {
            return '';
        }
        $lines = [];
        foreach ($sources as $i => $s) {
            $line = '[' . ($i + 1) . '] ' . $s['title'] . "\nURL: " . $s['url'] . (! empty($s['date']) ? "\nTanggal: " . $s['date'] : '') . "\n" . $s['snippet'];
            if (! empty($extracts[$s['url']])) {
                $line .= "\nIsi halaman (cuplikan relevan): " . $extracts[$s['url']];
            }
            $lines[] = $line;
        }

        return 'Hasil pencarian web (diambil ' . \App\Libraries\Period::wib(\App\Libraries\Util::now()) . '). Untuk fakta terkini, utamakan sumber ini dibanding pengetahuan bawaan model, '
            . "sebutkan sumbernya dengan [n], dan katakan terus terang bila sumber tidak memuat jawabannya:\n\n" . implode("\n\n", $lines);
    }
}
