<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\UserStorage;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * "Berkas saya": semua file milik akun (lampiran yang diunggah + dokumen/gambar hasil AI) dari folder pribadinya.
 * Pengguna hanya pernah melihat, mengunduh, dan menghapus file dengan user_id miliknya sendiri.
 */
class FilesApi extends BaseApi
{
    private const PER = 30;

    public function list(): array
    {
        $user = $this->user();
        $uid = (int) $user['id'];
        $type = $this->str('type', 10);
        $q = trim($this->str('q', 120));
        $page = max(1, (int) $this->int('page', 1));
        $like = $q !== '' ? '%' . $this->db->escapeLikeString($q) . '%' : null;

        $parts = [];
        $params = [];
        if (in_array($type, ['', 'all', 'upload'], true)) {
            $parts[] = "SELECT 'upload' AS type, a.id, a.original_name AS name, a.mime, a.size, a.kind, a.created_at, c.uuid AS conv_uuid, c.title AS conv_title
                FROM attachments a LEFT JOIN messages m ON m.id = a.message_id LEFT JOIN conversations c ON c.id = m.conversation_id
                WHERE a.user_id = ?" . ($like ? " AND a.original_name LIKE ? ESCAPE '!'" : '');
            array_push($params, $uid, ...($like ? [$like] : []));
        }
        if (in_array($type, ['', 'all', 'document', 'image'], true)) {
            $kind = $type === 'document' ? " AND d.kind = 'document'" : ($type === 'image' ? " AND d.kind = 'image'" : '');
            $parts[] = "SELECT 'output' AS type, d.id, d.name, d.mime, d.size, d.kind, d.created_at, c.uuid AS conv_uuid, c.title AS conv_title
                FROM generated_documents d JOIN messages m ON m.id = d.message_id JOIN conversations c ON c.id = m.conversation_id
                WHERE d.user_id = ?" . $kind . ($like ? " AND (d.name LIKE ? ESCAPE '!' OR c.title LIKE ? ESCAPE '!')" : '');
            array_push($params, $uid, ...($like ? [$like, $like] : []));
        }
        if (! $parts) {
            throw new ApiException('Jenis berkas tidak dikenal.', 422);
        }
        $sql = implode(' UNION ALL ', $parts) . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?';
        $rows = $this->db->query($sql, [...$params, self::PER + 1, ($page - 1) * self::PER])->getResultArray();

        return [
            'page' => $page, 'has_more' => count($rows) > self::PER, 'usage' => UserStorage::usage($uid), 'folder' => UserStorage::folderName($uid),
            'quota' => \App\Libraries\StorageQuota::status($uid, (int) $this->workspace()['id']),
            'items' => array_map(static fn ($r) => [
                'key' => $r['type'] . '-' . $r['id'], 'type' => $r['type'], 'id' => (int) $r['id'], 'name' => $r['name'], 'mime' => $r['mime'],
                'size' => (int) $r['size'], 'kind' => $r['kind'], 'created_at' => $r['created_at'],
                'ext' => strtolower(pathinfo((string) $r['name'], PATHINFO_EXTENSION)),
                'conversation' => $r['conv_uuid'] ? ['uuid' => $r['conv_uuid'], 'title' => $r['conv_title']] : null,
            ], array_slice($rows, 0, self::PER)),
        ];
    }

    public function download(): ResponseInterface
    {
        $user = $this->user();
        $file = $this->find($user, $this->str('type', 10), (int) $this->int('id', 0));
        $path = UserStorage::path((int) $user['id'], $file['folder'], $file['stored_name']);
        if (! is_file($path)) {
            throw new ApiException('File fisiknya tidak ditemukan di folder akun Anda.', 404);
        }
        $name = preg_replace('/[^\w.\- ]+/u', '_', (string) $file['name']) ?: 'berkas';

        return service('response')->setHeader('Content-Type', $file['mime'] ?: 'application/octet-stream')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode((string) $file['name']))
            ->setHeader('Content-Length', (string) filesize($path))
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setBody((string) file_get_contents($path));
    }

    public function delete(): array
    {
        $user = $this->user();
        $items = $this->input['items'] ?? null;
        if (! is_array($items) || $items === [] || count($items) > 100) {
            throw new ApiException('Pilih 1–100 berkas untuk dihapus.', 422);
        }
        $deleted = [];
        $bytes = 0;
        foreach ($items as $it) {
            if (! is_array($it)) {
                continue;
            }
            $file = $this->find($user, (string) ($it['type'] ?? ''), (int) ($it['id'] ?? 0));
            UserStorage::delete((int) $user['id'], $file['folder'], $file['stored_name']);
            $this->db->table($file['table'])->where('id', $file['id'])->where('user_id', $user['id'])->delete();
            $deleted[] = $file['name'];
            $bytes += (int) $file['size'];
        }
        Audit::log((int) $user['id'], 'file_delete', 'user', (int) $user['id'], ['files' => array_slice($deleted, 0, 50), 'count' => count($deleted), 'bytes' => $bytes]);

        return ['deleted' => count($deleted), 'bytes' => $bytes, 'usage' => UserStorage::usage((int) $user['id'])];
    }

    /** File milik pengguna ini saja; selain itu 404 (tidak membocorkan keberadaan file akun lain). */
    private function find(array $user, string $type, int $id): array
    {
        [$table, $folder, $nameCol] = match ($type) {
            'upload' => ['attachments', 'attachments', 'original_name'],
            'output' => ['generated_documents', 'documents', 'name'],
            default => throw new ApiException('Jenis berkas tidak dikenal.', 422),
        };
        $row = $this->db->table($table)->where('id', $id)->where('user_id', $user['id'])->get()->getRowArray();
        if (! $row) {
            throw new ApiException('Berkas tidak ditemukan.', 404);
        }

        return ['table' => $table, 'folder' => $folder, 'id' => (int) $row['id'], 'name' => $row[$nameCol], 'mime' => $row['mime'], 'size' => (int) $row['size'], 'stored_name' => $row['stored_name']];
    }
}
