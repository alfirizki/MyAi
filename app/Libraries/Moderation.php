<?php

namespace App\Libraries;

/**
 * Moderasi konten untuk chat dan API /v1.
 * - Daftar kata/frasa terlarang (bawaan: eksploitasi seksual anak) + daftar admin.
 * - Opsional: endpoint /moderations OpenAI-compatible milik provider (mis. omni-moderation-latest).
 * Pelanggaran dicatat di moderation_events dan permintaan ditolak (HTTP 400, code content_policy).
 */
final class Moderation
{
    /** Frasa yang selalu ditolak saat moderasi aktif (konten seksual anak; ilegal di semua yurisdiksi). */
    public const BUILTIN = ['child porn', 'child pornography', 'pornografi anak', 'porno anak', 'bokep anak', 'cp video', 'lolicon', 'shotacon',
        'sex with minor', 'seks dengan anak', 'pedophile porn', 'pedofil porno'];

    public static function enabled(): bool
    {
        return (bool) Settings::get('moderation.enabled');
    }

    /** @return list<string> */
    public static function blocklist(): array
    {
        $custom = array_filter(array_map(static fn ($l) => mb_strtolower(trim($l)), preg_split('/\R/', (string) Settings::get('moderation.blocklist'))),
            static fn ($l) => $l !== '' && mb_strlen($l) >= 3);

        return array_values(array_unique(array_merge(self::BUILTIN, $custom)));
    }

    /** Kategori pelanggaran, atau null bila aman. */
    public static function check(string $text): ?string
    {
        $text = trim($text);
        if ($text === '' || ! self::enabled()) {
            return null;
        }
        $norm = ' ' . mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)) . ' ';
        foreach (self::blocklist() as $phrase) {
            $p = ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $phrase)) . ' ';
            if ($p !== '  ' && str_contains($norm, $p)) {
                return in_array($phrase, self::BUILTIN, true) ? 'eksploitasi seksual anak' : 'kata terlarang';
            }
        }
        if (Settings::get('moderation.provider_check')) {
            try {
                $provider = self::provider();
                if ($provider) {
                    $r = ProviderClient::moderate($provider, (string) Settings::get('moderation.model') ?: 'omni-moderation-latest', mb_substr($text, 0, 20000));
                    if ($r['flagged']) {
                        return implode(', ', array_slice($r['categories'], 0, 3)) ?: 'konten berbahaya';
                    }
                }
            } catch (\Throwable $e) {
                // Endpoint moderasi gagal: jangan blokir pengguna (daftar kata tetap berlaku).
                log_message('warning', '[moderation] cek provider gagal: {e}', ['e' => $e->getMessage()]);
            }
        }

        return null;
    }

    /** @throws ApiException 400 bila melanggar */
    public static function assert(string $text, string $source, ?array $user, ?int $workspaceId): void
    {
        $category = self::check($text);
        if ($category === null) {
            return;
        }
        db_connect()->table('moderation_events')->insert([
            'user_id' => $user['id'] ?? null, 'workspace_id' => $workspaceId, 'source' => $source, 'category' => mb_substr($category, 0, 60),
            'action' => 'blocked', 'excerpt' => mb_substr(preg_replace('/\s+/', ' ', $text), 0, 300), 'created_at' => Util::now(),
        ]);
        throw new ApiException('Permintaan ditolak karena melanggar kebijakan penggunaan (' . $category . '). Lihat Syarat & Ketentuan.', 400,
            ['code' => 'content_policy', 'category' => $category]);
    }

    private static function provider(): ?array
    {
        $db = db_connect();
        $id = (int) Settings::get('moderation.provider_id');
        if ($id > 0) {
            return $db->table('providers')->where(['id' => $id, 'active' => 1])->get()->getRowArray() ?: null;
        }

        return $db->table('providers p')->select('p.*')->join('models m', 'm.provider_id = p.id')->where(['m.is_default' => 1, 'p.active' => 1])->get()->getRowArray() ?: null;
    }

    /** Teks yang dimoderasi dari pesan API: pesan user terakhir. */
    public static function lastUserText(array $messages): string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (($messages[$i]['role'] ?? '') === 'user') {
                $c = $messages[$i]['content'];

                return is_string($c) ? $c : implode("\n", array_map(static fn ($p) => $p['text'] ?? '', array_filter($c, static fn ($p) => ($p['type'] ?? '') === 'text')));
            }
        }

        return '';
    }
}
