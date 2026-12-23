<?php

namespace App\Libraries;

/**
 * Memilih skill dan format dokumen secara otomatis dari isi pesan, sehingga pengguna
 * cukup menulis permintaannya (tanpa memilih skill/format di formulir).
 *
 * Kata kunci skill (kolom `skills.keywords`, dipisah koma) dicocokkan per kata dengan awalan
 * ("buat gambar" cocok dengan "buatkan saya gambar"): kata-kata frasa harus muncul berurutan
 * dalam jendela pendek. Skor tertinggi menang; seri → urutan skill.
 */
final class SkillRouter
{
    private const FORMAT_WORDS = [
        'pptx' => ['pptx', 'ppt', 'powerpoint', 'power point', 'slide', 'presentasi'],
        'xlsx' => ['xlsx', 'excel', 'spreadsheet', 'lembar kerja'],
        'docx' => ['docx', 'word', 'ms word'],
        'pdf'  => ['pdf'],
        'html' => ['html'],
        'txt'  => ['txt', 'teks biasa'],
    ];

    /** @return list<string> token kecil tanpa tanda baca */
    public static function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);

        return array_values(array_filter(preg_split('/\s+/u', (string) $text)));
    }

    /** Frasa cocok bila tiap katanya (sebagai awalan, min. 3 huruf) muncul berurutan dengan jarak ≤ 3 kata. */
    public static function phraseHit(array $tokens, string $phrase): bool
    {
        $words = self::tokens($phrase);
        if (! $words) {
            return false;
        }
        $n = count($tokens);
        for ($start = 0; $start < $n; $start++) {
            if (! self::wordMatch($tokens[$start], $words[0])) {
                continue;
            }
            $pos = $start;
            $ok = true;
            for ($w = 1; $w < count($words); $w++) {
                $found = false;
                for ($j = $pos + 1; $j <= min($n - 1, $pos + 4); $j++) {
                    if (self::wordMatch($tokens[$j], $words[$w])) {
                        $pos = $j;
                        $found = true;
                        break;
                    }
                }
                if (! $found) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private static function wordMatch(string $token, string $word): bool
    {
        return $token === $word || (mb_strlen($word) >= 3 && str_starts_with($token, $word));
    }

    /**
     * Format keluaran yang diminta eksplisit, mis. "jadikan PDF", "dalam bentuk Excel", "file word", "buat PPT".
     */
    public static function explicitFormat(string $text): string
    {
        $t = ' ' . implode(' ', self::tokens($text)) . ' ';
        $intro = '(?:jadikan|jadi|ubah|convert|konversi|ekspor|export|ke|sebagai|dalam|format|bentuk|versi|file|dokumen|unduh|download|buat|buatkan|bikin|bikinin|susun|susunkan)';
        foreach (self::FORMAT_WORDS as $format => $words) {
            foreach ($words as $w) {
                $w = preg_quote($w, '/');
                // "buat presentasi" / "bikin slide" juga berarti PPTX
                if (preg_match('/ ' . $intro . '(?: (?:file|format|bentuk|dokumen|sebuah|satu|\d+))* ' . $w . '[a-z]* /u', $t)) {
                    return $format;
                }
            }
        }

        return '';
    }

    /**
     * @return array{skill: ?array, format: string, reason: string}
     */
    public static function route(string $text, bool $hasAttachments, int $workspaceId): array
    {
        $tokens = self::tokens($text);
        $skills = db_connect()->table('skills')->where('active', 1)->orderBy('sort_order')->get()->getResultArray();
        $best = null;
        $bestScore = 0;
        $researchBlocked = null;
        foreach ($skills as $s) {
            $score = 0;
            foreach (array_filter(array_map('trim', explode(',', (string) ($s['keywords'] ?? '')))) as $phrase) {
                if (self::phraseHit($tokens, $phrase)) {
                    $score += 1 + substr_count(trim($phrase), ' '); // frasa lebih panjang = lebih spesifik
                }
            }
            if ($score > $bestScore) {
                if (self::usable($s, $workspaceId)) {
                    $best = $s;
                    $bestScore = $score;
                } elseif ($s['capability'] === 'research' && $score >= $bestScore) {
                    $researchBlocked = Research::configured() ? 'Kuota riset web paket Anda bulan ini sudah habis.' : 'Mesin pencari belum diatur admin.';
                }
            }
        }
        // Pertanyaan yang butuh informasi terkini ("harga emas hari ini", "siapa juara liga tadi malam") memakai pencarian web
        // walau tanpa kata kunci riset. Bila skill lain terpilih (mis. PPT), hasil web ditambahkan sebagai konteks (kuat saja).
        $fresh = Research::freshness($text);
        if ($fresh === 0 && Research::isDeep($text)) {
            $fresh = 2; // permintaan riset/kajian mendalam selalu memakai web
        }
        $web = false;
        $reason = null;
        if ($fresh > 0 && ($research = Skills::find('research')) !== null) {
            $wantSkill = ! $best && ($fresh === 2 || ! $hasAttachments);
            $wantWeb = $best && $best['capability'] !== 'research' && $best['capability'] !== 'image' && $fresh === 2;
            if ($wantSkill || $wantWeb) {
                if (self::usable($research, $workspaceId)) {
                    if ($wantSkill) {
                        [$best, $reason] = [$research, 'info terkini'];
                    } else {
                        $web = true;
                    }
                } else {
                    $researchBlocked = Research::configured() ? 'Kuota riset web paket Anda bulan ini sudah habis.' : 'Mesin pencari belum diatur admin.';
                }
            }
        }
        if (! $best && $hasAttachments) {
            $file = Skills::find('file');
            $best = $file && self::usable($file, $workspaceId) ? $file : null;
        }

        $format = self::explicitFormat($text);
        if ($best) {
            $allowed = array_filter(explode(',', (string) $best['allowed_formats']));
            if ($best['capability'] === 'image') {
                $format = '';
            } elseif ($format === '' && $best['default_format']) {
                $format = $best['default_format'];
                // Office: Excel bila yang diminta tabel/spreadsheet.
                if ($best['code'] === 'office' && self::explicitFormat('dalam ' . implode(' ', $tokens)) === 'xlsx') {
                    $format = 'xlsx';
                }
            } elseif ($format === '' && $best['code'] === 'ui-frontend') {
                // Halaman utuh → file HTML yang bisa langsung dipratinjau; komponen kecil cukup kode di chat.
                foreach (['landing page', 'halaman', 'website', 'web page', 'situs', 'homepage', 'portfolio'] as $page) {
                    if (self::phraseHit($tokens, $page)) {
                        $format = 'html';
                        break;
                    }
                }
            } elseif ($format !== '' && $allowed && ! in_array($format, $allowed, true) && $best['code'] !== 'ppt') {
                $format = in_array($format, ['pdf', 'docx', 'txt', 'xlsx', 'pptx', 'html'], true) ? $format : '';
            }
        }

        return ['skill' => $best, 'format' => $format, 'reason' => $reason ?? ($best ? 'skor ' . $bestScore : 'tanpa skill'), 'web' => $web,
            // Pesan meminta pencarian web, tetapi riset tidak bisa dipakai: tampilkan catatan di jawaban.
            'research_blocked' => $best === null || $best['capability'] !== 'research' ? $researchBlocked : null];
    }

    /** Skill berkapabilitas khusus hanya dipilih otomatis bila siap dipakai & masih dalam kuota. */
    private static function usable(array $s, int $workspaceId): bool
    {
        if ($s['capability'] === 'image' && Settings::get('image.model') === '') {
            return false;
        }
        if ($s['capability'] === 'research' && ! Research::configured()) {
            return false;
        }
        if ($s['plan_feature'] && $s['capability'] === 'research') {
            try {
                Entitlements::assert($workspaceId, $s['plan_feature'], Skills::usedThisMonth($workspaceId, $s['code']), 1, 'Skill ' . $s['name']);
            } catch (\Throwable) {
                return false; // kuota riset habis → jawab biasa
            }
        }

        return true;
    }
}
