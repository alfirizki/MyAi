<?php

namespace App\Libraries;

/**
 * Audit konten khusus admin: penanda prompt berindikasi kejahatan siber, arsip percakapan yang dihapus,
 * dan teks prompt/jawaban API. Penanda TIDAK memblokir permintaan (pemblokiran tetap di Moderation);
 * tujuannya agar admin dapat meninjau, mencatat keputusan, dan mengekspor bukti.
 */
final class ContentAudit
{
    public const TEXT_LIMIT = 32000;

    /** Daftar bawaan: frasa yang spesifik untuk niat jahat agar penanda tidak terlalu banyak salah sasaran. */
    public const DEFAULT_KEYWORDS = [
        'ransomware', 'keylogger', 'infostealer', 'stealer log', 'remote access trojan', 'rat builder', 'botnet', 'ddos', 'booter', 'stresser',
        'phishing', 'phising', 'scampage', 'scam page', 'halaman login palsu', 'fake login page', 'carding', 'cc checker', 'bin checker', 'cvv dump',
        'credential stuffing', 'combolist', 'combo list', 'brute force login', 'bypass otp', 'bypass 2fa', 'bypass captcha', 'sql injection', 'sqlmap',
        'reverse shell', 'webshell', 'web shell', 'backdoor', 'deface', 'crypter', 'fud malware', 'malware', 'trojan', 'rootkit', 'spyware',
        'exploit kit', 'zero day exploit', 'hack akun', 'hack whatsapp', 'hack instagram', 'hack facebook', 'retas akun', 'meretas akun', 'bobol akun',
        'bobol bank', 'bobol database', 'sadap whatsapp', 'menyadap', 'dump database', 'jual data pribadi', 'doxing', 'sim swap', 'skimming',
        'ambil alih akun', 'curi password', 'mencuri password', 'steal password', 'steal cookies', 'session hijacking', 'cookie grabber', 'token grabber',
    ];

    /** @return list<string> */
    public static function keywords(): array
    {
        $custom = preg_split('/\R/', (string) Settings::get('audit.keywords')) ?: [];
        $list = array_values(array_filter(array_map(static fn ($k) => mb_strtolower(trim($k)), $custom), static fn ($k) => $k !== '' && mb_strlen($k) <= 80));

        return $list ?: self::DEFAULT_KEYWORDS;
    }

    /** Kata kunci yang cocok (batas kata, tanpa membedakan huruf besar/kecil). @return list<string> */
    public static function match(string $text, ?array $keywords = null): array
    {
        if (trim($text) === '') {
            return [];
        }
        $text = mb_strtolower(mb_substr($text, 0, 200000));
        $hits = [];
        foreach ($keywords ?? self::keywords() as $k) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($k, '/') . '(?![\p{L}\p{N}])/u', $text)) {
                $hits[] = $k;
            }
        }

        return $hits;
    }

    /** Potongan teks di sekitar kata kunci pertama. */
    public static function excerpt(string $text, array $hits, int $len = 560): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $pos = $hits ? mb_stripos($text, $hits[0]) : false;
        $start = $pos === false ? 0 : max(0, $pos - 160);
        $cut = mb_substr($text, $start, $len);

        return ($start > 0 ? '…' : '') . $cut . (mb_strlen($text) > $start + $len ? '…' : '');
    }

    /**
     * Periksa prompt lalu catat penanda bila cocok. Tidak pernah melempar exception (audit tidak boleh mengganggu chat).
     * @param array{conversation_id?:int|null, message_id?:int|null, api_log_id?:int|null} $ref
     */
    public static function inspect(array $user, ?int $workspaceId, string $source, string $text, array $ref): ?int
    {
        try {
            $hits = self::match($text);
            if (! $hits) {
                return null;
            }
            $db = db_connect();
            $exists = $db->table('content_flags')->where('source', $source)
                ->where('message_id', $ref['message_id'] ?? null)->where('api_log_id', $ref['api_log_id'] ?? null)->countAllResults();
            if ($exists) {
                return null;
            }
            $db->table('content_flags')->insert([
                'user_id' => (int) $user['id'], 'user_email' => (string) $user['email'], 'workspace_id' => $workspaceId, 'source' => $source,
                'conversation_id' => $ref['conversation_id'] ?? null, 'message_id' => $ref['message_id'] ?? null, 'api_log_id' => $ref['api_log_id'] ?? null,
                'keywords' => mb_substr(implode(', ', $hits), 0, 300), 'excerpt' => self::excerpt($text, $hits), 'status' => 'open', 'created_at' => Util::now(),
            ]);
            $id = (int) $db->insertID();
            self::notify($user, $source, $hits);

            return $id;
        } catch (\Throwable $e) {
            log_message('error', '[audit] gagal mencatat penanda: {e}', ['e' => $e->getMessage()]);

            return null;
        }
    }

    /** Notifikasi ke admin, paling banyak sekali per pengguna per jam. Isi prompt tidak ikut dikirim. */
    private static function notify(array $user, string $source, array $hits): void
    {
        if (! Settings::get('audit.flag_alert')) {
            return;
        }
        $key = 'audit_flag_alert_' . (int) $user['id'];
        if (cache($key)) {
            return;
        }
        cache()->save($key, 1, 3600);
        Alerts::info('Audit konten: prompt ' . ($source === 'api' ? 'API' : 'chat') . ' dari ' . $user['email'] . ' ditandai (' . implode(', ', array_slice($hits, 0, 5))
            . '). Tinjau di Dashboard → Audit konten.');
    }

    /** Teks yang ditulis pengguna dari body request /v1 (untuk audit). */
    public static function apiPromptText(array $req): string
    {
        $out = [];
        $part = static function ($c): string {
            if (is_string($c)) {
                return $c;
            }
            if (! is_array($c)) {
                return '';
            }
            $t = [];
            foreach ($c as $p) {
                if (is_string($p)) {
                    $t[] = $p;
                } elseif (is_array($p)) {
                    $type = (string) ($p['type'] ?? '');
                    if (isset($p['text']) && is_string($p['text'])) {
                        $t[] = $p['text'];
                    } elseif (str_contains($type, 'image')) {
                        $t[] = '[gambar]';
                    } elseif (str_contains($type, 'file')) {
                        $t[] = '[berkas]';
                    }
                }
            }

            return implode("\n", $t);
        };
        if (isset($req['instructions']) && is_string($req['instructions'])) {
            $out[] = '[instructions] ' . $req['instructions'];
        }
        foreach (is_array($req['messages'] ?? null) ? $req['messages'] : [] as $m) {
            if (is_array($m)) {
                $out[] = '[' . (is_string($m['role'] ?? null) ? $m['role'] : '?') . '] ' . $part($m['content'] ?? '');
            }
        }
        $input = $req['input'] ?? null;
        if (is_string($input)) {
            $out[] = '[user] ' . $input;
        } elseif (is_array($input)) {
            foreach ($input as $item) {
                if (is_string($item)) {
                    $out[] = '[input] ' . $item;
                } elseif (is_array($item)) {
                    $type = (string) ($item['type'] ?? 'message');
                    $out[] = match ($type) {
                        'function_call' => '[function_call] ' . ($item['name'] ?? '') . ' ' . ($item['arguments'] ?? ''),
                        'function_call_output' => '[function_call_output] ' . (is_string($item['output'] ?? null) ? $item['output'] : json_encode($item['output'] ?? null)),
                        default => '[' . (is_string($item['role'] ?? null) ? $item['role'] : $type) . '] ' . $part($item['content'] ?? ''),
                    };
                }
            }
        }
        $prompt = $req['prompt'] ?? null;
        if (is_string($prompt)) {
            $out[] = '[prompt] ' . $prompt;
        } elseif (is_array($prompt)) {
            foreach ($prompt as $p) {
                if (is_string($p)) {
                    $out[] = '[prompt] ' . $p;
                }
            }
        }

        return self::clip(implode("\n", $out));
    }

    /** Hanya bagian yang ditulis pengguna (tanpa system/instructions) untuk pencocokan kata kunci. */
    public static function userOnly(string $promptText): string
    {
        $lines = [];
        $keep = false;
        foreach (preg_split('/\R/', $promptText) ?: [] as $line) {
            if (preg_match('/^\[([a-z_]+)\]/', $line, $m)) {
                $keep = in_array($m[1], ['user', 'input', 'prompt'], true);
            }
            if ($keep) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    public static function clip(string $text): string
    {
        return mb_strlen($text) > self::TEXT_LIMIT ? mb_substr($text, 0, self::TEXT_LIMIT) . "\n…[dipotong]" : $text;
    }

    /**
     * Simpan salinan percakapan (atau sebagian pesannya) sebelum dihapus.
     * @param list<int>|null $messageIds null = seluruh percakapan
     * @param array<int,string> $replaced teks lama pesan yang diubah (id => isi lama)
     */
    public static function archive(int $conversationId, string $reason, ?array $messageIds = null, array $replaced = []): void
    {
        try {
            $days = (int) Settings::get('audit.archive_days');
            if ($days <= 0) {
                return;
            }
            $db = db_connect();
            $conv = $db->table('conversations c')->select('c.*, u.email')->join('users u', 'u.id = c.user_id')->where('c.id', $conversationId)->get()->getRowArray();
            if (! $conv) {
                return;
            }
            $q = $db->table('messages m')->select('m.id, m.role, m.content, m.created_at, m.skill_code, md.name AS model')
                ->join('models md', 'md.id = m.model_id', 'left')->where('m.conversation_id', $conversationId)->orderBy('m.id');
            if ($messageIds !== null) {
                if (! $messageIds && ! $replaced) {
                    return;
                }
                $q->whereIn('m.id', $messageIds ?: [0]);
            }
            $messages = $q->get()->getResultArray();
            foreach ($replaced as $id => $old) {
                $messages[] = ['id' => (int) $id, 'role' => 'user', 'content' => $old, 'created_at' => null, 'note' => 'isi sebelum diedit'];
            }
            if (! $messages) {
                return;
            }
            $ids = array_column($messages, 'id');
            $files = $db->table('attachments')->select('message_id, original_name, mime, size')->whereIn('message_id', $ids ?: [0])->get()->getResultArray();
            $db->table('conversation_archive')->insert([
                'user_id' => (int) $conv['user_id'], 'user_email' => $conv['email'], 'workspace_id' => (int) $conv['workspace_id'],
                'conversation_id' => (int) $conv['id'], 'conversation_uuid' => $conv['uuid'], 'title' => mb_substr((string) $conv['title'], 0, 190),
                'reason' => $reason, 'message_count' => count($messages),
                'payload' => json_encode(['messages' => $messages, 'attachments' => $files], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => Util::now(), 'purge_at' => Util::now($days * 86400),
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[audit] gagal mengarsipkan percakapan: {e}', ['e' => $e->getMessage()]);
        }
    }

    /** Arsipkan semua percakapan pengguna (sebelum akun dihapus). */
    public static function archiveUser(int $userId): void
    {
        if ((int) Settings::get('audit.archive_days') <= 0) {
            return;
        }
        foreach (db_connect()->table('conversations')->select('id')->where('user_id', $userId)->get()->getResultArray() as $c) {
            self::archive((int) $c['id'], 'account_delete');
        }
    }

    /** Hapus arsip yang lewat masa simpan dan penanda lama. @return array{archive:int, flags:int} */
    public static function prune(): array
    {
        $db = db_connect();
        $db->table('conversation_archive')->where('purge_at <', Util::now())->delete();
        $archive = $db->affectedRows();
        $days = max(30, (int) Settings::get('audit.flag_days'));
        $db->table('content_flags')->where('created_at <', Util::now(-$days * 86400))->whereIn('status', ['dismissed', 'reviewed'])->delete();

        return ['archive' => $archive, 'flags' => $db->affectedRows()];
    }
}
