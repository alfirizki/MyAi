<?php

namespace App\Libraries;

/**
 * Langkah pasca-update yang dijalankan otomatis (1.25.1): migrasi database, seeder (melengkapi data bawaan),
 * checksum migrasi, dan bersihkan cache.
 *
 * Dipanggil oleh:
 * - updater Dashboard (lewat `php spark chatai:upgrade` di proses PHP baru),
 * - `php spark chatai:upgrade` manual,
 * - filter global {@see \App\Filters\AutoUpgrade} pada request web pertama setelah file aplikasi berubah
 *   di luar updater (mis. `git pull` atau salin zip manual), sehingga admin tidak perlu menjalankan apa pun.
 *
 * Penanda `writable/upgrade/state.json` (di luar writable/cache, yang dikosongkan saat bersihkan cache) menyimpan tanda tangan kode (versi aplikasi + migrasi terbaru),
 * jadi request biasa hanya membaca satu file kecil.
 */
final class AutoUpgrade
{
    private const FAIL_COOLDOWN = 300; // detik sebelum mencoba lagi setelah gagal

    public static function enabled(): bool
    {
        return (bool) env('chatai.autoUpgrade', true);
    }

    private static function stateFile(): string
    {
        return WRITEPATH . 'upgrade/state.json';
    }

    /** Tanda tangan kode yang terpasang: VERSION + versi migrasi terbaru di folder Migrations. */
    public static function signature(): string
    {
        $version = trim((string) @file_get_contents(ROOTPATH . 'VERSION'));
        $latest = '';
        foreach (glob(APPPATH . 'Database/Migrations/*.php') ?: [] as $file) {
            $v = substr(basename($file), 0, 17); // "2026-12-30-000025"
            if ($v > $latest) {
                $latest = $v;
            }
        }

        return $version . '|' . $latest;
    }

    private static function state(): array
    {
        $raw = @file_get_contents(self::stateFile());
        $s = $raw ? json_decode($raw, true) : null;

        return is_array($s) ? $s : [];
    }

    private static function saveState(array $s): void
    {
        @mkdir(dirname(self::stateFile()), 0750, true);
        @file_put_contents(self::stateFile(), json_encode($s, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** Cepat: true bila kode berubah sejak langkah pasca-update terakhir (dan tidak sedang masa tunggu gagal). */
    public static function needed(): bool
    {
        $s = self::state();
        if (($s['signature'] ?? '') === self::signature()) {
            return false;
        }

        return ($s['failed_at'] ?? 0) < time() - self::FAIL_COOLDOWN || ($s['failed_signature'] ?? '') !== self::signature();
    }

    /**
     * Jalankan langkah pasca-update bila perlu. Aman dipanggil bersamaan: hanya satu proses yang bekerja.
     *
     * @return array{ran:bool, ok:bool, migrated?:int, steps?:list<string>, error?:string}
     */
    public static function run(bool $force = false, bool $backup = true, string $trigger = 'auto'): array
    {
        if (! $force && ! self::needed()) {
            return ['ran' => false, 'ok' => true];
        }
        @mkdir(WRITEPATH . 'upgrade', 0750, true);
        $lock = @fopen(WRITEPATH . 'upgrade/upgrade.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | ($force ? 0 : LOCK_NB))) {
            return ['ran' => false, 'ok' => true]; // proses lain sedang mengerjakan
        }
        $signature = self::signature();
        $steps = [];
        try {
            if (! $force && ! self::needed()) {
                return ['ran' => false, 'ok' => true];
            }
            @set_time_limit(600);
            $before = Ops::schemaVersion();
            $pending = array_filter(Ops::migrationStatus(), static fn ($m) => $m['state'] === 'pending');
            if ($pending) {
                if ($backup) {
                    $b = Backup::create('pre-migrate');
                    $steps[] = 'Backup database ' . $b['id'];
                }
                $runner = \Config\Services::migrations(null, null, false);
                $runner->setNamespace(null);
                if (! $runner->latest()) {
                    throw new \RuntimeException('Migrasi database gagal.');
                }
                $steps[] = count($pending) . ' migrasi dijalankan (' . $before . ' → ' . Ops::schemaVersion() . ')';
            }
            Ops::recordChecksums();
            $still = array_filter(Ops::migrationStatus(), static fn ($m) => $m['state'] === 'pending');
            if ($still) {
                throw new \RuntimeException('Migrasi belum diterapkan: ' . implode(', ', array_column($still, 'version')));
            }

            ob_start();
            try {
                \Config\Database::seeder()->call('ChatAISeeder');
            } finally {
                ob_end_clean();
            }
            $steps[] = 'Data bawaan dilengkapi (seeder)';

            self::clearCaches();
            $steps[] = 'Cache dibersihkan';

            self::saveState(['signature' => $signature, 'done_at' => gmdate('c'), 'trigger' => $trigger, 'steps' => $steps]);
            Ops::event('upgrade', 'succeeded', null, ['signature' => $signature, 'trigger' => $trigger, 'steps' => $steps]);

            return ['ran' => true, 'ok' => true, 'migrated' => count($pending), 'steps' => $steps];
        } catch (\Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 500);
            log_message('critical', '[upgrade] ' . $msg . ' @ ' . $e->getFile() . ':' . $e->getLine());
            self::saveState(array_merge(self::state(), ['failed_at' => time(), 'failed_signature' => $signature, 'error' => $msg]));
            try {
                Ops::event('upgrade', 'failed', null, ['signature' => $signature, 'trigger' => $trigger, 'error' => $msg]);
            } catch (\Throwable) {
                // tabel event mungkin belum ada
            }

            return ['ran' => true, 'ok' => false, 'steps' => $steps, 'error' => $msg];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Status untuk Dashboard: kapan terakhir dijalankan, dan error terakhir bila ada. */
    public static function status(): array
    {
        $s = self::state();

        return ['signature' => self::signature(), 'applied' => ($s['signature'] ?? '') === self::signature(), 'done_at' => $s['done_at'] ?? null,
            'trigger' => $s['trigger'] ?? null, 'error' => $s['error'] ?? null, 'failed_at' => isset($s['failed_at']) ? gmdate('c', (int) $s['failed_at']) : null];
    }

    public static function clearCaches(): void
    {
        try {
            cache()->clean();
        } catch (\Throwable) {
            // cache opsional
        }
        Settings::flush();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        clearstatcache(true);
    }
}
