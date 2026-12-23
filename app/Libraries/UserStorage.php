<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Penyimpanan file per akun: setiap pengguna punya folder pribadinya sendiri, sehingga file antar-akun tidak tercampur.
 *
 *   writable/uploads/users/u{ID}/attachments/   ← lampiran yang diunggah pengguna
 *   writable/uploads/users/u{ID}/documents/     ← dokumen & gambar hasil AI
 *   writable/uploads/users/u{ID}/knowledge/     ← file basis pengetahuan proyek
 *
 * Folder berada di luar public/ (tidak bisa diakses langsung lewat URL); file hanya diunduh lewat API setelah
 * kepemilikan dicek. File lama di folder bersama (uploads/attachments, uploads/documents) dipindahkan oleh
 * migrateLegacy(); sampai saat itu path() tetap menemukan file di lokasi lama.
 */
final class UserStorage
{
    public const KINDS = ['attachments', 'documents', 'knowledge', 'profile'];

    public static function root(): string
    {
        return rtrim(config(ChatAI::class)->userFilesPath, '/\\');
    }

    public static function folderName(int $userId): string
    {
        return 'u' . max(0, $userId);
    }

    /** Folder pribadi akun untuk jenis file tertentu (dibuat bila belum ada). */
    public static function dir(int $userId, string $kind): string
    {
        self::assertKind($kind);
        $dir = self::root() . DIRECTORY_SEPARATOR . self::folderName($userId) . DIRECTORY_SEPARATOR . $kind;
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }

        return $dir;
    }

    /** Path file milik pengguna; jatuh ke lokasi lama bila file belum dipindahkan. */
    public static function path(int $userId, string $kind, string $stored): string
    {
        self::assertKind($kind);
        $name = basename($stored);
        $path = self::root() . DIRECTORY_SEPARATOR . self::folderName($userId) . DIRECTORY_SEPARATOR . $kind . DIRECTORY_SEPARATOR . $name;
        if (! is_file($path)) {
            $legacy = self::legacyPath($kind, $name);
            if (is_file($legacy)) {
                return $legacy;
            }
        }

        return $path;
    }

    /** Nama file yang mudah dikenali dari judul percakapan, mis. "laporan-penjualan-q3". */
    public static function fileName(?string $title, string $fallback): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $title) ?: ''), '-'));
        $slug = substr($slug, 0, 48);

        return trim($slug, '-') !== '' ? trim($slug, '-') : $fallback;
    }

    public static function legacyPath(string $kind, string $stored): string
    {
        $cfg = config(ChatAI::class);

        return ($kind === 'attachments' ? $cfg->attachmentPath : $cfg->documentPath) . DIRECTORY_SEPARATOR . basename($stored);
    }

    public static function delete(int $userId, string $kind, string $stored): void
    {
        $path = self::path($userId, $kind, $stored);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** Hapus seluruh folder pribadi akun (saat akun dihapus). */
    public static function deleteUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        $base = self::root() . DIRECTORY_SEPARATOR . self::folderName($userId);
        foreach (self::KINDS as $kind) {
            foreach (glob($base . DIRECTORY_SEPARATOR . $kind . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($base . DIRECTORY_SEPARATOR . $kind);
        }
        @rmdir($base);
    }

    /** Total pemakaian penyimpanan akun (byte) menurut database. @return array{attachments:int, documents:int, knowledge:int, total:int, files:int} */
    public static function usage(int $userId): array
    {
        $db = db_connect();
        $a = $db->table('attachments')->select('COUNT(*) AS n, COALESCE(SUM(size),0) AS b')->where('user_id', $userId)->get()->getRow();
        $d = $db->table('generated_documents')->select('COUNT(*) AS n, COALESCE(SUM(size),0) AS b')->where('user_id', $userId)->get()->getRow();
        $k = $db->tableExists('project_files') ? $db->table('project_files')->select('COUNT(*) AS n, COALESCE(SUM(size),0) AS b')->where('user_id', $userId)->get()->getRow() : (object) ['n' => 0, 'b' => 0];

        return ['attachments' => (int) $a->b, 'documents' => (int) $d->b, 'knowledge' => (int) $k->b, 'total' => (int) $a->b + (int) $d->b + (int) $k->b,
            'files' => (int) $a->n + (int) $d->n + (int) $k->n];
    }

    /**
     * Pindahkan file lama dari folder bersama ke folder pribadi pemiliknya. Aman dijalankan berulang.
     * @return array{moved:int, missing:int, failed:int}
     */
    public static function migrateLegacy(): array
    {
        $out = ['moved' => 0, 'missing' => 0, 'failed' => 0];
        $db = db_connect();
        foreach (['attachments' => 'attachments', 'generated_documents' => 'documents'] as $table => $kind) {
            $lastId = 0;
            do {
                $rows = $db->table($table)->select('id, user_id, stored_name')->where('id >', $lastId)->orderBy('id')->limit(500)->get()->getResultArray();
                foreach ($rows as $r) {
                    $lastId = (int) $r['id'];
                    $legacy = self::legacyPath($kind, $r['stored_name']);
                    if (! is_file($legacy)) {
                        if (! is_file(self::path((int) $r['user_id'], $kind, $r['stored_name']))) {
                            $out['missing']++;
                        }
                        continue;
                    }
                    $target = self::dir((int) $r['user_id'], $kind) . DIRECTORY_SEPARATOR . basename($r['stored_name']);
                    if (@rename($legacy, $target) || (@copy($legacy, $target) && @unlink($legacy))) {
                        @chmod($target, 0640);
                        $out['moved']++;
                    } else {
                        $out['failed']++;
                    }
                }
            } while (count($rows) === 500);
        }

        return $out;
    }

    private static function assertKind(string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Jenis folder tidak dikenal: ' . $kind);
        }
    }
}
