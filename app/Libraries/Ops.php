<?php

namespace App\Libraries;

use Config\ChatAI;

/** Status operasional: migrasi + checksum, backup, maintenance, health. */
final class Ops
{
    public static function maintenanceFile(): string
    {
        return WRITEPATH . 'maintenance.flag';
    }

    public static function maintenance(): bool
    {
        return is_file(self::maintenanceFile());
    }

    /** @return array<string, array{version:string,name:string,file:string}> */
    public static function migrationFiles(): array
    {
        $out = [];
        foreach (glob(APPPATH . 'Database/Migrations/*.php') ?: [] as $file) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2}-\d{6})_(\w+)\.php$/', basename($file), $m)) {
                $out[$m[1]] = ['version' => $m[1], 'name' => trim(strtolower(preg_replace('/([A-Z])/', ' $1', $m[2]) ?? $m[2])), 'file' => $file];
            }
        }
        ksort($out);

        return $out;
    }

    /** Catat checksum untuk migrasi yang sudah diterapkan tetapi belum punya checksum. */
    public static function recordChecksums(): int
    {
        $db = db_connect();
        if (! $db->tableExists('migration_checksums')) {
            return 0;
        }
        $n = 0;
        $known = array_column($db->table('migration_checksums')->get()->getResultArray(), 'checksum', 'version');
        $files = self::migrationFiles();
        foreach ($db->table('migrations')->get()->getResultArray() as $row) {
            if (! isset($known[$row['version']]) && isset($files[$row['version']])) {
                $db->table('migration_checksums')->insert(['version' => $row['version'], 'class' => $row['class'], 'checksum' => hash_file('sha256', $files[$row['version']]['file']), 'recorded_at' => Util::now()]);
                $n++;
            }
        }

        return $n;
    }

    public static function migrationStatus(): array
    {
        $db = db_connect();
        self::recordChecksums();
        $applied = array_column($db->table('migrations')->get()->getResultArray(), null, 'version');
        $sums = $db->tableExists('migration_checksums') ? array_column($db->table('migration_checksums')->get()->getResultArray(), 'checksum', 'version') : [];
        $files = self::migrationFiles();
        $rows = [];
        foreach (array_unique(array_merge(array_keys($files), array_keys($applied))) as $version) {
            $file = $files[$version] ?? null;
            $app = $applied[$version] ?? null;
            $check = null;
            if ($app && $file && isset($sums[$version])) {
                $check = hash_equals($sums[$version], hash_file('sha256', $file['file']));
            }
            $state = $app ? ($file ? ($check === false ? 'checksum_mismatch' : 'applied') : 'unknown_applied') : 'pending';
            $rows[] = ['version' => $version, 'name' => $file['name'] ?? basename(str_replace('\\', '/', $app['class'] ?? '')), 'state' => $state, 'check' => $check,
                'applied_at' => $app ? gmdate('Y-m-d H:i:s', (int) $app['time']) : null, 'batch' => $app ? (int) $app['batch'] : null];
        }
        usort($rows, static fn ($a, $b) => strcmp($a['version'], $b['version']));

        return $rows;
    }

    public static function schemaVersion(): string
    {
        $row = db_connect()->table('migrations')->selectMax('version', 'v')->get()->getRow();

        return (string) ($row->v ?? '0');
    }

    /** Daftar backup (metadata .json berdampingan dengan .sql.gz). */
    public static function backups(): array
    {
        $dir = config(ChatAI::class)->backupPath;
        $out = [];
        foreach (glob($dir . '/*.json') ?: [] as $metaFile) {
            $meta = json_decode((string) file_get_contents($metaFile), true);
            if (! is_array($meta) || empty($meta['id'])) {
                continue;
            }
            $dump = $dir . '/' . basename($meta['id']) . '.sql.gz';
            $status = 'missing';
            if (is_file($dump)) {
                $status = isset($meta['sha256']) && hash_equals($meta['sha256'], hash_file('sha256', $dump)) ? 'valid' : 'checksum_mismatch';
            }
            $out[] = ['id' => $meta['id'], 'created_at' => $meta['created_at'] ?? null, 'size' => is_file($dump) ? filesize($dump) : 0,
                'schema_version' => $meta['schema_version'] ?? null, 'status' => $status, 'path' => $dump];
        }
        usort($out, static fn ($a, $b) => strcmp((string) $b['id'], (string) $a['id']));

        return $out;
    }

    public static function event(string $operation, string $status, ?string $backupId = null, array $details = []): void
    {
        db_connect()->table('ops_events')->insert([
            'operation' => $operation, 'status' => $status, 'backup_id' => $backupId,
            'details_json' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_at' => Util::now(),
        ]);
    }

    public static function health(): array
    {
        $cfg = config(ChatAI::class);
        $components = [];
        $alerts = [];
        try {
            $t = microtime(true);
            db_connect()->query('SELECT 1');
            $components['db'] = ['status' => 'ok', 'latency_ms' => round((microtime(true) - $t) * 1000, 1)];
        } catch (\Throwable $e) {
            $components['db'] = ['status' => 'error'];
            $alerts[] = 'Database tidak dapat dihubungi.';
        }
        $writable = true;
        foreach ([$cfg->attachmentPath, $cfg->documentPath, WRITEPATH . 'logs'] as $dir) {
            if (! is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $writable = $writable && is_writable($dir);
        }
        $free = @disk_free_space(WRITEPATH);
        $components['storage'] = ['status' => $writable ? ($free !== false && $free < 1024 ** 3 ? 'warning' : 'ok') : 'error', 'free_bytes' => $free === false ? null : (int) $free];
        if (! $writable) {
            $alerts[] = 'Folder writable/ tidak dapat ditulis.';
        } elseif ($free !== false && $free < 1024 ** 3) {
            $alerts[] = 'Sisa disk kurang dari 1 GiB.';
        }
        $ocr = AttachmentService::binary('tesseract') && AttachmentService::binary('pdftoppm');
        $components['ocr'] = ['status' => $ocr ? 'ok' : 'warning'];
        if (! $ocr) {
            $alerts[] = 'tesseract/pdftoppm tidak ditemukan: OCR dinonaktifkan.';
        }
        $prov = db_connect()->table('models m')->select('p.name, p.last_status, p.last_error, p.last_checked_at')->join('providers p', 'p.id = m.provider_id')
            ->where(['m.is_default' => 1])->get()->getRowArray();
        if (! $prov) {
            $components['provider'] = ['status' => 'warning', 'checked_at' => null];
            $alerts[] = 'Belum ada model default aktif.';
        } else {
            $components['provider'] = ['status' => $prov['last_status'] === 'error' ? 'error' : ($prov['last_status'] ? 'ok' : 'unknown'), 'checked_at' => $prov['last_checked_at']];
            if ($prov['last_status'] === 'error') {
                $alerts[] = 'Provider ' . $prov['name'] . ' gagal: ' . $prov['last_error'];
            }
        }
        $components['mail'] = ['status' => Mailer::configured() ? 'ok' : 'warning'];
        $stale = count(Quota::staleLocks());
        if ($stale) {
            $alerts[] = $stale . ' kunci kuota stale menunggu rekonsiliasi.';
        }
        $pending = count(array_filter(self::migrationStatus(), static fn ($m) => $m['state'] !== 'applied'));
        if ($pending) {
            $alerts[] = $pending . ' migrasi pending/bermasalah.';
        }
        $latest = self::backups()[0] ?? null;
        if (! $latest || strtotime((string) $latest['created_at']) < time() - 36 * 3600) {
            $alerts[] = 'Tidak ada backup valid dalam 36 jam terakhir.';
        }
        if (self::maintenance()) {
            $alerts[] = 'Mode maintenance aktif.';
        }
        $ok = ! in_array('error', array_column($components, 'status'), true);

        return ['ok' => $ok, 'components' => $components, 'schema_version' => self::schemaVersion(), 'stale_inflight' => $stale, 'alerts' => $alerts, 'checked_at' => gmdate('c')];
    }
}
