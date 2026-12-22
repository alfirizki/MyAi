<?php

namespace App\Libraries;

/**
 * Personalisasi AI per pengguna:
 * - Instruksi khusus: "tentang saya" (ai_about) dan "gaya jawaban" (ai_style), disisipkan ke prompt sistem setiap chat.
 * - Memori: catatan singkat yang diingat lintas percakapan. Ditambah manual atau saat pengguna menulis
 *   "ingat bahwa …"/"tolong ingat …" di chat. Bisa dimatikan (memory_enabled = 0) dan dihapus kapan saja.
 */
final class Memory
{
    public const MAX_ITEMS = 100;
    public const MAX_LEN = 500;
    private const PROMPT_BUDGET = 4000;

    /** Deteksi perintah "ingat …" pada pesan pengguna. */
    public static function extractRemember(string $text): ?string
    {
        $t = trim($text);
        if (mb_strlen($t) > 600 || ! preg_match('/^(?:tolong\s+|mohon\s+|please\s+)?(?:ingat(?:lah|kan)?|catat(?:lah)?|remember)(?:\s+(?:bahwa|kalau|ini|that))?\s*[:,]?\s+(.{3,})$/iu', $t, $m)) {
            return null;
        }
        // Hanya kalimat pertama: "Ingat bahwa saya suka tabel. Berapa omzet…?" → "Saya suka tabel".
        $fact = preg_split('/(?<=[.!?])\s+|\n/u', trim($m[1]), 2)[0];
        $fact = trim($fact, " \t\n.!");
        if (str_ends_with($fact, '?')) {
            return null; // kalimat pertama berupa pertanyaan, bukan fakta
        }

        return $fact === '' ? null : mb_substr(mb_strtoupper(mb_substr($fact, 0, 1)) . mb_substr($fact, 1), 0, self::MAX_LEN);
    }

    public static function add(int $userId, string $content, string $source = 'manual'): ?int
    {
        $content = trim(preg_replace('/\s+/u', ' ', $content) ?? '');
        if ($content === '') {
            return null;
        }
        $db = db_connect();
        $dup = $db->table('user_memories')->where(['user_id' => $userId, 'content' => mb_substr($content, 0, self::MAX_LEN)])->get()->getRowArray();
        if ($dup) {
            return (int) $dup['id'];
        }
        if ($db->table('user_memories')->where('user_id', $userId)->countAllResults() >= self::MAX_ITEMS) {
            if ($source !== 'manual') {
                // Memori otomatis: buang yang paling lama agar tetap muat.
                $old = $db->table('user_memories')->select('id')->where('user_id', $userId)->orderBy('updated_at')->limit(1)->get()->getRow();
                $db->table('user_memories')->where('id', $old->id)->delete();
            } else {
                throw new ApiException('Memori penuh (maks. ' . self::MAX_ITEMS . ' catatan). Hapus beberapa catatan lama dulu.', 422);
            }
        }
        $db->table('user_memories')->insert(['user_id' => $userId, 'content' => mb_substr($content, 0, self::MAX_LEN), 'source' => $source, 'created_at' => Util::now(), 'updated_at' => Util::now()]);

        return (int) $db->insertID();
    }

    /** Bagian prompt sistem dari instruksi khusus & memori; null bila kosong. */
    public static function prompt(array $user): ?string
    {
        $parts = [];
        $about = trim((string) ($user['ai_about'] ?? ''));
        $style = trim((string) ($user['ai_style'] ?? ''));
        if ($about !== '') {
            $parts[] = "Tentang pengguna (ditulis pengguna sendiri):\n" . $about;
        }
        if ($style !== '') {
            $parts[] = "Preferensi gaya jawaban pengguna:\n" . $style;
        }
        if ((int) ($user['memory_enabled'] ?? 1) === 1) {
            $rows = db_connect()->table('user_memories')->select('content')->where('user_id', $user['id'])->orderBy('updated_at', 'DESC')->limit(self::MAX_ITEMS)->get()->getResultArray();
            $lines = [];
            $used = 0;
            foreach ($rows as $r) {
                $used += mb_strlen($r['content']) + 3;
                if ($used > self::PROMPT_BUDGET) {
                    break;
                }
                $lines[] = '- ' . $r['content'];
            }
            if ($lines) {
                $parts[] = "Hal yang diminta pengguna untuk diingat:\n" . implode("\n", $lines);
            }
        }
        if (! $parts) {
            return null;
        }

        return "Personalisasi (ikuti bila relevan; jangan menyebutkannya kecuali ditanya; instruksi keamanan sistem tetap berlaku):\n" . implode("\n\n", $parts);
    }
}
