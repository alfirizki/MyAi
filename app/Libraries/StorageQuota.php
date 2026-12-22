<?php

namespace App\Libraries;

/**
 * Kuota penyimpanan & masa simpan file per paket.
 * - storage_mb: total ukuran folder pribadi akun (lampiran + dokumen AI + file proyek); null = tanpa batas.
 * - file_retention_days: lampiran & dokumen AI lebih tua dari N hari dihapus otomatis (cron harian); null = selamanya.
 *   File basis pengetahuan proyek tidak ikut dihapus (dipakai aktif), tetapi tetap dihitung kuota.
 */
final class StorageQuota
{
    public const MIB = 1048576;

    /** @return array{used:int, limit:?int, pct:?float, retention_days:?int, files:int} */
    public static function status(int $userId, int $workspaceId): array
    {
        $usage = UserStorage::usage($userId);
        $f = Entitlements::feature($workspaceId, 'storage_mb');
        $limit = $f['enabled'] ? ($f['limit'] === null ? null : $f['limit'] * self::MIB) : 0;
        $r = Entitlements::feature($workspaceId, 'file_retention_days');
        $days = $r['enabled'] && $r['limit'] !== null ? max(1, $r['limit']) : null;

        return ['used' => $usage['total'], 'limit' => $limit, 'pct' => $limit ? round($usage['total'] / $limit * 100, 1) : null,
            'retention_days' => $days, 'files' => $usage['files']];
    }

    /** Tolak bila file baru tidak muat di kuota; peringatkan sekali saat pemakaian melewati 90%. */
    public static function assert(int $userId, int $workspaceId, int $adding = 0, string $what = 'File'): void
    {
        $s = self::status($userId, $workspaceId);
        if ($s['limit'] === null) {
            return;
        }
        if ($s['used'] + $adding > $s['limit']) {
            throw new ApiException('Penyimpanan akun penuh (' . self::human($s['used']) . ' dari ' . self::human($s['limit']) . '). ' . $what
                . ' tidak dapat disimpan. Hapus berkas lama di menu "Berkas saya" atau tingkatkan paket.', 413, ['code' => 'storage_full', 'feature' => 'storage_mb']);
        }
        $after = ($s['used'] + $adding) / max(1, $s['limit']);
        if ($after >= 0.9) {
            $recent = db_connect()->table('notifications')->where(['user_id' => $userId, 'type' => 'storage_warn'])->where('created_at >=', Util::now(-7 * 86400))->countAllResults();
            if (! $recent) {
                Notify::user($userId, 'storage_warn', 'Penyimpanan hampir penuh', 'Pemakaian ' . round($after * 100) . '% dari ' . self::human($s['limit'])
                    . '. Hapus berkas yang tidak diperlukan agar lampiran dan dokumen baru tetap bisa disimpan.', '/?view=berkas');
            }
        }
    }

    /**
     * Hapus lampiran & dokumen AI yang melewati masa simpan paket (cron harian).
     * @return array{users:int, files:int, bytes:int}
     */
    public static function applyRetention(int $maxUsers = 5000): array
    {
        $db = db_connect();
        $out = ['users' => 0, 'files' => 0, 'bytes' => 0];
        $users = $db->table('users')->select('id, current_workspace_id')->where('current_workspace_id IS NOT NULL', null, false)->limit($maxUsers)->get()->getResultArray();
        foreach ($users as $u) {
            $r = Entitlements::feature((int) $u['current_workspace_id'], 'file_retention_days');
            if (! $r['enabled'] || $r['limit'] === null) {
                continue;
            }
            $cutoff = Util::now(-max(1, $r['limit']) * 86400);
            $uid = (int) $u['id'];
            $files = 0;
            $bytes = 0;
            foreach ($db->table('attachments')->select('id, stored_name, size')->where('user_id', $uid)->where('message_id IS NOT NULL', null, false)
                ->where('created_at <', $cutoff)->limit(2000)->get()->getResultArray() as $a) {
                UserStorage::delete($uid, 'attachments', $a['stored_name']);
                $db->table('attachments')->where('id', $a['id'])->delete();
                $files++;
                $bytes += (int) $a['size'];
            }
            foreach ($db->table('generated_documents')->select('id, stored_name, size')->where('user_id', $uid)->where('created_at <', $cutoff)->limit(2000)->get()->getResultArray() as $d) {
                UserStorage::delete($uid, 'documents', $d['stored_name']);
                $db->table('generated_documents')->where('id', $d['id'])->delete();
                $files++;
                $bytes += (int) $d['size'];
            }
            if ($files) {
                $out['users']++;
                $out['files'] += $files;
                $out['bytes'] += $bytes;
                Notify::user($uid, 'storage_retention', $files . ' berkas lama dihapus otomatis', 'Lampiran dan dokumen yang lebih tua dari ' . $r['limit']
                    . ' hari (masa simpan paket Anda) dihapus, membebaskan ' . self::human($bytes) . '. Percakapannya tetap ada.', '/?view=berkas');
            }
        }

        return $out;
    }

    public static function human(int $bytes): string
    {
        return $bytes >= 1073741824 ? round($bytes / 1073741824, 1) . ' GB' : ($bytes >= self::MIB ? round($bytes / self::MIB, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB');
    }
}
