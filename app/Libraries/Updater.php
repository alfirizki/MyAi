<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Pembaruan aplikasi dari GitHub.
 *
 * - Cek: membandingkan commit terpasang dengan commit terbaru di branch (GitHub API), menyimpan daftar perubahan.
 * - Notifikasi: banner di dashboard admin + alert (webhook/email) sekali per commit baru.
 * - Update: mode "zip" (unduh zipball commit, timpa file kecuali .env/writable/vendor) atau mode "git"
 *   (instalasi berupa git clone: fetch + merge --ff-only). Sebelum menimpa: maintenance, backup database,
 *   snapshot file untuk rollback. Sesudahnya: composer install (bila composer.lock berubah), migrasi, bersihkan cache.
 *   Gagal di tengah jalan → file dikembalikan otomatis dari snapshot.
 *
 * Repo & branch hanya dari konfigurasi server (.env), tidak dapat diubah dari dashboard.
 */
final class Updater
{
    /** Path relatif (awalan) yang TIDAK PERNAH ditimpa/dihapus. */
    public const PROTECTED = ['.env', '.git/', 'writable/', 'vendor/', 'composer.phar', 'public/uploads/'];

    private const MAX_ZIP_BYTES = 200 * 1024 * 1024;
    private const MAX_ENTRIES = 20000;
    private const MAX_UNCOMPRESSED = 400 * 1024 * 1024;
    private const AUTO_CHECK_SECONDS = 6 * 3600;
    private const KEEP_SNAPSHOTS = 3;

    /* ------------------------------------------------------------------ konfigurasi & state */

    public static function config(): array
    {
        $cfg = config(ChatAI::class);
        $token = (string) (Settings::get('update.github_token') ?: $cfg->updateToken);

        return [
            'repo'      => trim($cfg->updateRepo),
            'branch'    => trim($cfg->updateBranch) ?: 'main',
            'api'       => rtrim($cfg->updateApiBase, '/'),
            'git_url'   => $cfg->updateGitUrl !== '' ? $cfg->updateGitUrl : 'https://github.com/' . trim($cfg->updateRepo) . '.git',
            'web'       => (bool) $cfg->updateFromWeb,
            'token'     => $token,
            'auto'      => (bool) Settings::get('update.auto_check', true),
            'root'      => rtrim(ROOTPATH, '/') . '/',
        ];
    }

    public static function dir(): string
    {
        $dir = WRITEPATH . 'update';
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
            @file_put_contents($dir . '/index.html', '');
        }

        return $dir;
    }

    public static function state(): array
    {
        $file = self::dir() . '/state.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    private static function saveState(array $state): void
    {
        $file = self::dir() . '/state.json';
        $tmp = $file . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @chmod($tmp, 0640);
        rename($tmp, $file);
    }

    private static function patchState(callable $fn): array
    {
        $state = $fn(self::state());
        self::saveState($state);

        return $state;
    }

    /** "git" bila instalasi berupa git clone dan git tersedia; selain itu "zip". */
    public static function method(): string
    {
        return is_dir(self::config()['root'] . '.git') ? 'git' : 'zip';
    }

    /** SHA commit yang terpasang (null = belum diketahui, mis. dipasang manual dari zip). */
    public static function installedSha(): ?string
    {
        if (self::method() === 'git') {
            $sha = self::gitHead();
            if ($sha) {
                return $sha;
            }
        }
        $sha = self::state()['installed']['sha'] ?? null;

        return is_string($sha) && preg_match('/^[0-9a-f]{40}$/', $sha) ? $sha : null;
    }

    /** Baca HEAD dari .git tanpa menjalankan git. */
    private static function gitHead(): ?string
    {
        $git = self::config()['root'] . '.git/';
        $head = trim((string) @file_get_contents($git . 'HEAD'));
        if (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return $head;
        }
        if (! preg_match('#^ref: (refs/[\w./-]+)$#', $head, $m)) {
            return null;
        }
        $ref = trim((string) @file_get_contents($git . $m[1]));
        if (preg_match('/^[0-9a-f]{40}$/', $ref)) {
            return $ref;
        }
        foreach (preg_split('/\R/', (string) @file_get_contents($git . 'packed-refs')) as $line) {
            if (preg_match('/^([0-9a-f]{40}) ' . preg_quote($m[1], '/') . '$/', $line, $p)) {
                return $p[1];
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------ GitHub API */

    private static function headers(array $cfg, bool $json = true): array
    {
        $h = ['User-Agent: chatai-updater', 'X-GitHub-Api-Version: 2022-11-28'];
        if ($json) {
            $h[] = 'Accept: application/vnd.github+json';
        }
        if ($cfg['token'] !== '') {
            $h[] = 'Authorization: Bearer ' . $cfg['token'];
        }

        return $h;
    }

    private static function github(string $path, array $cfg, int $timeout = 15): array
    {
        if (! preg_match('#^[\w.-]+/[\w.-]+$#', $cfg['repo'])) {
            throw new ApiException('Repo pembaruan belum dikonfigurasi (chatai.updateRepo di .env, format pemilik/nama).', 409);
        }
        $ch = curl_init($cfg['api'] . '/repos/' . $cfg['repo'] . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => self::headers($cfg), CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new ApiException('Tidak dapat menghubungi GitHub: ' . $err, 502);
        }
        $data = json_decode((string) $body, true);
        if ($status === 401) {
            throw new ApiException('Token GitHub ditolak (401). Periksa token di Pengaturan sistem → Pembaruan aplikasi.', 502);
        }
        if ($status === 404) {
            throw new ApiException($cfg['token'] === ''
                ? 'Repo ' . $cfg['repo'] . ' tidak ditemukan. Untuk repo privat, isi token GitHub (read-only) di Pengaturan sistem → Pembaruan aplikasi.'
                : 'Repo/branch tidak ditemukan atau token tidak punya akses ke ' . $cfg['repo'] . '.', 502, ['github_status' => 404]);
        }
        if ($status === 403 || $status === 429) {
            throw new ApiException('Batas permintaan GitHub tercapai. Coba lagi nanti' . ($cfg['token'] === '' ? ' atau isi token GitHub.' : '.'), 502);
        }
        if ($status >= 400 || ! is_array($data)) {
            throw new ApiException('GitHub membalas HTTP ' . $status . '.', 502);
        }

        return $data;
    }

    /** Isi satu file teks dari repo pada commit tertentu (maks. 256 KiB). */
    private static function githubFile(string $path, string $sha, array $cfg): string
    {
        $data = self::github('/contents/' . $path . '?ref=' . rawurlencode($sha), $cfg, 10);
        if (($data['encoding'] ?? '') !== 'base64' || (int) ($data['size'] ?? 0) > 262144) {
            return '';
        }

        return (string) base64_decode((string) ($data['content'] ?? ''), false);
    }

    private static function commitView(array $c, array $cfg): array
    {
        $msg = (string) ($c['commit']['message'] ?? '');

        return [
            'sha'     => (string) ($c['sha'] ?? ''),
            'title'   => mb_substr(trim(strtok($msg, "\n") ?: ''), 0, 200),
            'body'    => mb_substr(trim((string) substr($msg, strlen((string) strtok($msg, "\n")))), 0, 1500),
            'author'  => mb_substr((string) ($c['commit']['author']['name'] ?? $c['author']['login'] ?? ''), 0, 80),
            'date'    => (string) ($c['commit']['author']['date'] ?? ''),
            'url'     => 'https://github.com/' . $cfg['repo'] . '/commit/' . ($c['sha'] ?? ''),
        ];
    }

    /** Cek pembaruan ke GitHub dan simpan hasilnya. Mengirim notifikasi alert sekali per commit baru. */
    public static function check(bool $notify = true): array
    {
        $cfg = self::config();
        $installed = self::installedSha();
        try {
            $latest = self::commitView(self::github('/commits/' . rawurlencode($cfg['branch']), $cfg), $cfg);
            $result = ['checked_at' => gmdate('c'), 'latest' => $latest, 'behind' => null, 'commits' => [], 'files_changed' => null,
                'migrations' => false, 'composer' => false, 'error' => null, 'diverged' => false];
            if ($installed && $installed === $latest['sha']) {
                $result['behind'] = 0;
            } elseif ($installed) {
                try {
                    $cmp = self::github('/compare/' . $installed . '...' . $latest['sha'], $cfg, 25);
                    $result['behind'] = (int) ($cmp['ahead_by'] ?? 0);
                    $result['diverged'] = ($cmp['status'] ?? '') === 'diverged' || (int) ($cmp['behind_by'] ?? 0) > 0;
                    $result['commits'] = array_reverse(array_map(static fn ($c) => self::commitView($c, $cfg), array_slice($cmp['commits'] ?? [], -50)));
                    $files = array_column($cmp['files'] ?? [], 'filename');
                    $result['files_changed'] = count($files);
                    $result['migrations'] = (bool) preg_grep('#^app/Database/Migrations/#', $files);
                    $result['composer'] = (bool) array_intersect(['composer.json', 'composer.lock'], $files);
                } catch (ApiException $e) {
                    // commit terpasang tidak dikenal di repo (mis. dipasang dari fork/zip lama)
                    $result['error'] = 'Versi terpasang (' . substr($installed, 0, 7) . ') tidak ditemukan di ' . $cfg['repo'] . '. Update akan memasang versi terbaru secara utuh.';
                }
            } else {
                $list = self::github('/commits?sha=' . rawurlencode($cfg['branch']) . '&per_page=10', $cfg);
                $result['commits'] = array_map(static fn ($c) => self::commitView($c, $cfg), array_values(array_filter($list, 'is_array')));
            }
            // Versi (file VERSION) dan catatan rilis (CHANGELOG.md) di commit terbaru; opsional.
            $result['latest']['version'] = null;
            $result['notes'] = [];
            try {
                $ver = trim(self::githubFile('VERSION', $latest['sha'], $cfg));
                if (Version::valid($ver)) {
                    $result['latest']['version'] = $ver;
                    $result['notes'] = Version::notesBetween(self::githubFile('CHANGELOG.md', $latest['sha'], $cfg), Version::current(), $ver);
                }
            } catch (\Throwable $e) {
                // repo tanpa VERSION/CHANGELOG: tetap pakai daftar commit
            }
        } catch (ApiException $e) {
            $state = self::patchState(static function ($s) use ($e) {
                $s['check'] = array_merge($s['check'] ?? [], ['checked_at' => gmdate('c'), 'error' => $e->getMessage(), 'failed' => true]);

                return $s;
            });

            throw $e;
        }
        $state = self::patchState(static function ($s) use ($result) {
            $s['check'] = $result;

            return $s;
        });
        $available = $result['behind'] === null ? $installed !== $result['latest']['sha'] : $result['behind'] > 0;
        if ($notify && $available && ($state['notified_sha'] ?? '') !== $result['latest']['sha']) {
            self::patchState(static function ($s) use ($result) {
                $s['notified_sha'] = $result['latest']['sha'];

                return $s;
            });
            Alerts::info('Pembaruan aplikasi tersedia' . ($result['behind'] ? ' (' . $result['behind'] . ' commit baru)' : '') . ': "'
                . $result['latest']['title'] . '". Buka Dashboard → Pembaruan untuk memasang.');
        }

        return $result;
    }

    /* ------------------------------------------------------------------ status untuk UI */

    /** @param bool $auto cek otomatis bila hasil terakhir sudah lama */
    public static function status(bool $auto = false): array
    {
        $cfg = self::config();
        $state = self::state();
        if ($auto && $cfg['auto'] && $cfg['repo'] !== '' && ! self::running($state)) {
            $last = strtotime((string) ($state['check']['checked_at'] ?? '')) ?: 0;
            if ($last < time() - self::AUTO_CHECK_SECONDS) {
                try {
                    self::check();
                } catch (\Throwable $e) {
                    // hasil gagal sudah dicatat di state
                }
                $state = self::state();
            }
        }
        $installed = self::installedSha();
        $check = $state['check'] ?? null;
        $latestSha = $check['latest']['sha'] ?? null;
        $available = $latestSha && ! ($check['failed'] ?? false) ? ($installed !== $latestSha && ($check['behind'] ?? 1) !== 0) : false;

        return [
            'repo' => $cfg['repo'], 'branch' => $cfg['branch'], 'method' => self::method(), 'web_enabled' => $cfg['web'],
            'token_set' => $cfg['token'] !== '', 'auto_check' => $cfg['auto'],
            'installed' => ['sha' => $installed, 'version' => Version::current()] + array_intersect_key($state['installed'] ?? [], array_flip(['title', 'date', 'installed_at'])),
            'check' => $check, 'available' => $available,
            'job' => self::jobView($state['job'] ?? null),
            'snapshots' => self::snapshots(),
            'preflight' => self::preflight($check),
            'history' => self::history(),
        ];
    }

    private static function running(array $state): bool
    {
        $job = $state['job'] ?? null;
        if (! $job || ($job['status'] ?? '') !== 'running') {
            return false;
        }
        // job yang macet (proses mati) dianggap selesai setelah 30 menit
        return (strtotime((string) ($job['heartbeat'] ?? $job['started_at'] ?? '')) ?: 0) > time() - 1800;
    }

    private static function jobView(?array $job): ?array
    {
        if (! $job) {
            return null;
        }
        if (($job['status'] ?? '') === 'running' && ! self::running(['job' => $job])) {
            $job['status'] = 'failed';
            $job['error'] = 'Proses pembaruan berhenti tanpa kabar (mis. timeout PHP). Periksa writable/logs; jalankan php spark chatai:update bila perlu.';
        }

        return $job;
    }

    public static function history(int $limit = 10): array
    {
        $db = db_connect();
        if (! $db->tableExists('ops_events')) {
            return [];
        }
        $rows = $db->table('ops_events')->whereIn('operation', ['update', 'update_rollback'])->orderBy('id', 'DESC')->limit($limit * 2)->get()->getResultArray();
        $rows = array_map(static fn ($r) => ['operation' => $r['operation'], 'status' => $r['status'], 'created_at' => $r['created_at'],
            'details' => json_decode((string) $r['details_json'], true) ?: []], $rows);
        // baris "started" disembunyikan bila job yang sama sudah punya hasil akhir
        $finished = array_column(array_filter($rows, static fn ($r) => $r['status'] !== 'started'), null, null);
        $done = array_filter(array_map(static fn ($r) => $r['details']['job'] ?? null, $finished));
        $rows = array_values(array_filter($rows, static fn ($r) => $r['status'] !== 'started' || ! in_array($r['details']['job'] ?? '', $done, true)));

        return array_slice($rows, 0, $limit);
    }

    /** Pemeriksaan sebelum update. @return list<array{key:string,label:string,ok:bool,detail:string,blocking:bool}> */
    public static function preflight(?array $check = null): array
    {
        $cfg = self::config();
        $root = $cfg['root'];
        $out = [];
        $add = static function (string $key, string $label, bool $ok, string $detail, bool $blocking = true) use (&$out) {
            $out[] = compact('key', 'label', 'ok', 'detail', 'blocking');
        };
        $add('repo', 'Repo sumber', (bool) preg_match('#^[\w.-]+/[\w.-]+$#', $cfg['repo']), $cfg['repo'] !== '' ? $cfg['repo'] . ' · branch ' . $cfg['branch'] : 'Isi chatai.updateRepo di .env');
        $add('token', 'Token GitHub', $cfg['token'] !== '', $cfg['token'] !== '' ? 'Tersimpan (terenkripsi)' : 'Wajib untuk repo privat. Buat fine-grained token dengan izin Contents: Read-only.', false);
        if (self::method() === 'git') {
            $git = self::gitBinary();
            $add('git', 'Git', $git !== null, $git ? 'Instalasi berupa git clone; update memakai git fetch + merge --ff-only.' : 'Folder .git ada tetapi perintah git / proc_open tidak tersedia.');
        } else {
            $add('zip', 'Ekstensi PHP zip', class_exists(\ZipArchive::class), class_exists(\ZipArchive::class) ? 'Tersedia' : 'Pasang ekstensi php-zip.');
        }
        $bad = [];
        foreach (['', 'app', 'app/Config', 'app/Database/Migrations', 'public', 'frontend'] as $d) {
            if (is_dir($root . $d) && ! is_writable($root . $d)) {
                $bad[] = $d === '' ? '(root)' : $d;
            }
        }
        foreach (['app/Libraries/Updater.php', 'public/index.php', 'public/app.js', 'composer.lock'] as $f) {
            if (is_file($root . $f) && ! is_writable($root . $f)) {
                $bad[] = $f;
            }
        }
        $user = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        $add('writable', 'Izin tulis file aplikasi', ! $bad, $bad ? 'Tidak dapat ditulis oleh ' . ($user ?: 'user PHP') . ': ' . implode(', ', array_slice($bad, 0, 5)) . '. Jalankan: chown -R ' . ($user ?: 'www-data') . ' ' . rtrim($root, '/') : 'Folder aplikasi dapat ditulis' . ($user ? ' oleh ' . $user : ''));
        $free = @disk_free_space($root);
        $add('disk', 'Ruang disk', $free === false || $free > 300 * 1024 * 1024, $free === false ? 'Tidak diketahui' : 'Sisa ' . round($free / 1024 / 1024) . ' MB (minimal 300 MB)');
        $composer = self::composerBinary();
        $needComposer = (bool) ($check['composer'] ?? false);
        $add('composer', 'Composer', $composer !== null || ! $needComposer, $composer ? 'Tersedia: ' . basename($composer) : ($needComposer ? 'Pembaruan ini mengubah dependensi (composer.lock) tetapi composer tidak ditemukan. Pasang composer atau taruh composer.phar di folder aplikasi.' : 'Tidak ditemukan (hanya dibutuhkan bila dependensi berubah)'), $needComposer);
        $limit = (int) ini_get('max_execution_time');
        $add('fpm', 'Proses latar', function_exists('fastcgi_finish_request') || PHP_SAPI === 'cli', function_exists('fastcgi_finish_request')
            ? 'PHP-FPM: update berjalan di latar, halaman memantau kemajuan.'
            : 'Update berjalan dalam satu permintaan; pastikan timeout web server cukup (≥ 5 menit) atau pakai php spark chatai:update.', false);
        unset($limit);

        return $out;
    }

    /* ------------------------------------------------------------------ menjalankan update */

    /**
     * Siapkan job dan kembalikan fungsi yang menjalankannya. Validasi dilakukan di sini (sinkron),
     * eksekusi bisa ditunda sampai respons terkirim (PHP-FPM).
     */
    public static function prepare(?int $actorId, string $trigger = 'admin'): callable
    {
        $cfg = self::config();
        if ($trigger !== 'cli' && ! $cfg['web']) {
            throw new ApiException('Update dari dashboard dinonaktifkan (chatai.updateFromWeb = false). Jalankan php spark chatai:update di server.', 403);
        }
        $state = self::state();
        if (self::running($state)) {
            throw new ApiException('Pembaruan sedang berjalan.', 409);
        }
        $check = self::check(false);
        $installed = self::installedSha();
        if ($installed && $installed === $check['latest']['sha']) {
            throw new ApiException('Aplikasi sudah versi terbaru.', 409);
        }
        if ($check['diverged'] ?? false) {
            throw new ApiException('Versi terpasang memiliki commit yang tidak ada di ' . $cfg['branch'] . ' (bercabang). Update otomatis dibatalkan agar perubahan tidak hilang.', 409);
        }
        $blocking = array_values(array_filter(self::preflight($check), static fn ($p) => $p['blocking'] && ! $p['ok']));
        if ($blocking) {
            throw new ApiException('Belum bisa update: ' . $blocking[0]['label'] . ' — ' . $blocking[0]['detail'], 409, ['preflight' => $blocking]);
        }
        $job = ['id' => gmdate('Ymd\THis\Z') . '-' . Util::token(4), 'status' => 'running', 'trigger' => $trigger, 'actor' => $actorId, 'method' => self::method(),
            'from' => $installed, 'to' => $check['latest']['sha'], 'to_title' => $check['latest']['title'], 'to_date' => $check['latest']['date'],
            'started_at' => gmdate('c'), 'heartbeat' => gmdate('c'), 'steps' => [], 'error' => null];
        self::patchState(static function ($s) use ($job) {
            $s['job'] = $job;

            return $s;
        });

        return static fn () => self::run($job['id']);
    }

    private static function step(string $text, bool $ok = true): void
    {
        self::patchState(static function ($s) use ($text, $ok) {
            $s['job']['steps'][] = ['at' => gmdate('c'), 'text' => $text, 'ok' => $ok];
            $s['job']['heartbeat'] = gmdate('c');

            return $s;
        });
        if (PHP_SAPI === 'cli' && class_exists(\CodeIgniter\CLI\CLI::class) && ! defined('UPDATER_QUIET')) {
            \CodeIgniter\CLI\CLI::write(($ok ? '  ✓ ' : '  ✗ ') . $text, $ok ? null : 'red');
        }
    }

    private static function finish(string $status, ?string $error = null, array $extra = []): void
    {
        self::patchState(static function ($s) use ($status, $error, $extra) {
            $s['job'] = array_merge($s['job'], ['status' => $status, 'error' => $error, 'finished_at' => gmdate('c'), 'heartbeat' => gmdate('c')], $extra);

            return $s;
        });
    }

    /** Jalankan job update (dipanggil setelah prepare). Mengembalikan job akhir. */
    public static function run(string $jobId): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $lock = fopen(self::dir() . '/update.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            self::finish('failed', 'Pembaruan lain sedang berjalan.');

            return self::state()['job'];
        }
        // muat kelas yang dipakai setelah file aplikasi diganti, agar tidak tercampur versi lama/baru
        foreach ([Ops::class, Backup::class, Audit::class, Alerts::class, Settings::class, Util::class, ApiException::class] as $class) {
            class_exists($class);
        }
        $job = self::state()['job'] ?? [];
        if (($job['id'] ?? '') !== $jobId) {
            return $job;
        }
        $cfg = self::config();
        $root = $cfg['root'];
        $maintenanceWasOn = Ops::maintenance();
        $snapshot = null;
        $applied = false;
        Ops::event('update', 'started', null, ['job' => $jobId, 'from' => $job['from'], 'to' => $job['to'], 'method' => $job['method'], 'trigger' => $job['trigger']]);
        $work = self::dir() . '/work-' . $jobId;
        try {
            if ($job['method'] === 'git') {
                [$newSha, $changed] = self::gitFetch($cfg, $job['to']);
                self::step('Commit ' . substr($newSha, 0, 7) . ' diambil dari ' . $cfg['repo']);
                $composerChanged = (bool) array_intersect(['composer.json', 'composer.lock'], $changed);
            } else {
                @mkdir($work, 0750, true);
                $zip = $work . '/source.zip';
                $bytes = self::download($cfg, $job['to'], $zip);
                self::step('Paket ' . substr($job['to'], 0, 7) . ' diunduh (' . round($bytes / 1024 / 1024, 1) . ' MB)');
                $staging = $work . '/src';
                $count = self::extract($zip, $staging, $job['to']);
                @unlink($zip);
                self::step('Paket diverifikasi dan diekstrak (' . $count . ' file)');
                $composerChanged = self::fileHash($staging . '/composer.lock') !== self::fileHash($root . 'composer.lock');
            }
            if ($composerChanged && ! self::composerBinary()) {
                throw new \RuntimeException('Pembaruan ini mengubah dependensi (composer.lock), tetapi composer tidak ditemukan di server. Pasang composer lalu ulangi.');
            }

            if (! $maintenanceWasOn) {
                file_put_contents(Ops::maintenanceFile(), gmdate('c') . ' update ' . $jobId);
            }
            self::step('Mode pemeliharaan diaktifkan');
            $backup = Backup::create('pre-update');
            self::step('Backup database ' . $backup['id']);
            self::patchState(static function ($s) use ($backup) {
                $s['job']['db_backup'] = $backup['id'];

                return $s;
            });

            if ($job['method'] === 'git') {
                $snapshot = self::gitSnapshot($job);
                self::gitRun(['merge', '--ff-only', '--quiet', $job['to']]);
                $applied = true;
                self::step('File diperbarui (git merge --ff-only)');
            } else {
                $files = self::listFiles($staging);
                $oldManifest = self::manifest();
                $remove = $oldManifest ? array_values(array_diff($oldManifest, $files)) : [];
                $remove = array_values(array_filter($remove, static fn ($p) => ! self::isProtected($p) && is_file($root . $p)));
                $snapshot = self::snapshot($job, $files, $remove);
                self::step('Snapshot rollback dibuat (' . $snapshot['id'] . ')');
                $applied = true;
                $n = self::copyTree($staging, $files);
                foreach ($remove as $p) {
                    @unlink($root . $p);
                }
                self::saveManifest($files);
                self::step($n . ' file diperbarui' . ($remove ? ', ' . count($remove) . ' file lama dihapus' : ''));
            }

            if ($composerChanged) {
                self::composerInstall();
                self::step('Dependensi composer dipasang');
            }
            self::resetCaches();
            $migrated = self::migrate();
            self::step(($migrated ? 'Migrasi database dijalankan' : 'Tidak ada migrasi baru') . ', data bawaan dilengkapi, cache dibersihkan');
            self::resetCaches();

            self::patchState(static function ($s) use ($job) {
                $s['installed'] = ['sha' => $job['to'], 'title' => $job['to_title'], 'date' => $job['to_date'], 'installed_at' => gmdate('c'), 'method' => $job['method']];
                if (isset($s['check']['latest']['sha']) && $s['check']['latest']['sha'] === $job['to']) {
                    $s['check']['behind'] = 0;
                    $s['check']['commits'] = [];
                }

                return $s;
            });
            if (! $maintenanceWasOn) {
                @unlink(Ops::maintenanceFile());
            }
            self::step('Mode pemeliharaan dimatikan — pembaruan selesai');
            self::finish('succeeded', null, ['snapshot' => $snapshot['id'] ?? null]);
            Ops::event('update', 'succeeded', $backup['id'] ?? null, ['job' => $jobId, 'from' => $job['from'], 'to' => $job['to'], 'snapshot' => $snapshot['id'] ?? null, 'composer' => $composerChanged]);
            Audit::log($job['actor'], 'app_update', 'system', null, ['from' => $job['from'], 'to' => $job['to'], 'method' => $job['method']]);
            self::pruneSnapshots();
        } catch (\Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 800);
            self::step('Gagal: ' . $msg, false);
            $rolled = false;
            if ($applied && $snapshot) {
                try {
                    self::restoreSnapshot($snapshot['id']);
                    self::resetCaches();
                    $rolled = true;
                    self::step('File dikembalikan ke versi sebelumnya');
                } catch (\Throwable $r) {
                    self::step('Rollback otomatis gagal: ' . $r->getMessage(), false);
                }
            }
            if (! $maintenanceWasOn && (! $applied || $rolled)) {
                @unlink(Ops::maintenanceFile());
                self::step('Mode pemeliharaan dimatikan');
            }
            $db = self::state()['job']['db_backup'] ?? null;
            $hint = $applied && $db ? ' Bila migrasi sempat berjalan sebagian, pulihkan database dengan: php spark chatai:restore ' . $db . ' --force' : '';
            self::finish($rolled ? 'rolled_back' : 'failed', $msg . $hint);
            Ops::event('update', 'failed', $db, ['job' => $jobId, 'to' => $job['to'], 'error' => $msg, 'rolled_back' => $rolled]);
            Audit::log($job['actor'], 'app_update_failed', 'system', null, ['to' => $job['to'], 'error' => $msg, 'rolled_back' => $rolled]);
        } finally {
            self::rmTree($work);
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return self::state()['job'];
    }

    /* ------------------------------------------------------------------ mode zip */

    private static function download(array $cfg, string $sha, string $dest): int
    {
        $url = $cfg['api'] . '/repos/' . $cfg['repo'] . '/zipball/' . $sha;
        $apiHost = parse_url($cfg['api'], PHP_URL_HOST);
        for ($hop = 0; $hop < 3; $hop++) {
            $host = parse_url($url, PHP_URL_HOST);
            $scheme = parse_url($url, PHP_URL_SCHEME);
            // hanya host GitHub (atau host API yang dikonfigurasi); token hanya dikirim ke host API
            if (! in_array($host, array_unique([$apiHost, 'api.github.com', 'codeload.github.com']), true) || ($scheme !== 'https' && $host !== $apiHost)) {
                throw new \RuntimeException('Pengalihan unduhan ke host tidak dikenal: ' . $host);
            }
            $fh = fopen($dest, 'wb');
            $size = 0;
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_HTTPHEADER => $host === $apiHost ? self::headers($cfg, false) : ['User-Agent: chatai-updater'],
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 600, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_HEADER => false,
                CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use ($fh, &$size) {
                    $size += strlen($chunk);
                    if ($size > self::MAX_ZIP_BYTES) {
                        return 0;
                    }

                    return fwrite($fh, $chunk);
                }]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fh);
            if ($size > self::MAX_ZIP_BYTES) {
                throw new \RuntimeException('Paket pembaruan terlalu besar.');
            }
            if (in_array($status, [301, 302, 303, 307, 308], true) && $location !== '') {
                $url = $location;

                continue;
            }
            if ($ok === false || $status !== 200) {
                throw new \RuntimeException('Unduhan gagal (HTTP ' . $status . ($err ? ', ' . $err : '') . ').');
            }

            return $size;
        }
        throw new \RuntimeException('Terlalu banyak pengalihan saat mengunduh.');
    }

    /** Ekstrak zipball GitHub (folder induk "pemilik-repo-<sha>/") ke $dest dengan pemeriksaan keamanan. */
    private static function extract(string $zipFile, string $dest, string $sha): int
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new \RuntimeException('Paket pembaruan bukan zip yang valid.');
        }
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new \RuntimeException('Jumlah file dalam paket tidak wajar.');
        }
        $prefix = null;
        $total = 0;
        $count = 0;
        @mkdir($dest, 0750, true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $name = (string) $st['name'];
            if ($prefix === null) {
                $prefix = substr($name, 0, (int) strpos($name, '/') + 1);
                if ($prefix === '' || ! preg_match('/-([0-9a-f]{7,40})\/$/', $prefix, $m) || ! str_starts_with($sha, $m[1])) {
                    throw new \RuntimeException('Isi paket tidak cocok dengan commit ' . substr($sha, 0, 7) . '.');
                }
            }
            if (! str_starts_with($name, $prefix)) {
                throw new \RuntimeException('Struktur paket tidak dikenal.');
            }
            $rel = substr($name, strlen($prefix));
            if ($rel === '' || str_ends_with($rel, '/')) {
                continue;
            }
            if (str_contains($rel, '\\') || str_contains($rel, "\0") || str_starts_with($rel, '/') || in_array('..', explode('/', $rel), true)) {
                throw new \RuntimeException('Paket berisi path tidak aman: ' . $rel);
            }
            $total += (int) $st['size'];
            if ($total > self::MAX_UNCOMPRESSED) {
                throw new \RuntimeException('Ukuran paket setelah diekstrak terlalu besar.');
            }
            if (self::isProtected($rel)) {
                continue;
            }
            $target = $dest . '/' . $rel;
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0755, true);
            }
            $in = $zip->getStream($name);
            $out = fopen($target, 'wb');
            if (! $in || ! $out) {
                throw new \RuntimeException('Gagal mengekstrak ' . $rel);
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            $count++;
        }
        $zip->close();
        foreach (['spark', 'app/Config/App.php', 'public/index.php', 'app/Libraries/Updater.php'] as $must) {
            if (! is_file($dest . '/' . $must)) {
                throw new \RuntimeException('Paket tidak berisi ' . $must . ' — bukan aplikasi ini.');
            }
        }

        return $count;
    }

    public static function isProtected(string $rel): bool
    {
        foreach (self::PROTECTED as $p) {
            if ($rel === rtrim($p, '/') || (str_ends_with($p, '/') && str_starts_with($rel, $p))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> path relatif */
    private static function listFiles(string $base): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[] = substr($f->getPathname(), strlen($base) + 1);
            }
        }
        sort($out);

        return $out;
    }

    private static function copyTree(string $staging, array $files): int
    {
        $root = self::config()['root'];
        $n = 0;
        foreach ($files as $rel) {
            $src = $staging . '/' . $rel;
            $dst = $root . $rel;
            if (is_file($dst) && self::fileHash($dst) === self::fileHash($src)) {
                continue;
            }
            if (! is_dir(dirname($dst))) {
                mkdir(dirname($dst), 0755, true);
            }
            $mode = is_file($dst) ? (fileperms($dst) & 0777) : 0644;
            $tmp = $dst . '.upd-' . getmypid();
            if (! copy($src, $tmp)) {
                throw new \RuntimeException('Gagal menulis ' . $rel);
            }
            @chmod($tmp, $mode);
            if (! rename($tmp, $dst)) {
                @unlink($tmp);
                throw new \RuntimeException('Gagal mengganti ' . $rel);
            }
            if (function_exists('opcache_invalidate') && str_ends_with($rel, '.php')) {
                @opcache_invalidate($dst, true);
            }
            $n++;
        }

        return $n;
    }

    private static function manifest(): array
    {
        $data = json_decode((string) @file_get_contents(self::dir() . '/manifest.json'), true);

        return is_array($data) ? array_values(array_filter($data, 'is_string')) : [];
    }

    private static function saveManifest(array $files): void
    {
        file_put_contents(self::dir() . '/manifest.json', json_encode(array_values($files)));
    }

    private static function fileHash(string $file): ?string
    {
        return is_file($file) ? hash_file('sha256', $file) : null;
    }

    /* ------------------------------------------------------------------ snapshot & rollback */

    private static function snapshot(array $job, array $files, array $remove): array
    {
        $root = self::config()['root'];
        $id = 'snap-' . gmdate('Ymd\THis\Z') . '-' . Util::token(3);
        $path = self::dir() . '/' . $id . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('Snapshot rollback tidak dapat dibuat.');
        }
        $added = [];
        foreach (array_unique(array_merge($files, $remove)) as $rel) {
            if (is_file($root . $rel)) {
                $zip->addFile($root . $rel, 'files/' . $rel);
            } else {
                $added[] = $rel;
            }
        }
        $meta = ['id' => $id, 'type' => 'zip', 'created_at' => gmdate('c'), 'from' => $job['from'], 'to' => $job['to'], 'added' => $added, 'manifest' => self::manifest()];
        $zip->addFromString('meta.json', json_encode($meta));
        if (! $zip->close()) {
            throw new \RuntimeException('Snapshot rollback gagal ditulis (ruang disk?).');
        }
        @chmod($path, 0640);
        unset($meta['added'], $meta['manifest']);

        return $meta;
    }

    private static function gitSnapshot(array $job): array
    {
        $prev = trim(self::gitRun(['rev-parse', 'HEAD']));
        $id = 'snap-' . gmdate('Ymd\THis\Z') . '-' . Util::token(3);
        $meta = ['id' => $id, 'type' => 'git', 'created_at' => gmdate('c'), 'from' => $prev, 'to' => $job['to']];
        file_put_contents(self::dir() . '/' . $id . '.json', json_encode($meta));

        return $meta;
    }

    public static function snapshots(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/snap-*.{zip,json}', GLOB_BRACE) ?: [] as $file) {
            $meta = str_ends_with($file, '.json') ? json_decode((string) file_get_contents($file), true) : self::zipMeta($file);
            if (is_array($meta) && isset($meta['id'])) {
                $out[] = ['id' => $meta['id'], 'type' => $meta['type'] ?? 'zip', 'created_at' => $meta['created_at'] ?? null, 'from' => $meta['from'] ?? null, 'to' => $meta['to'] ?? null,
                    'size' => filesize($file)];
            }
        }
        usort($out, static fn ($a, $b) => strcmp((string) $b['id'], (string) $a['id']));

        return $out;
    }

    private static function zipMeta(string $file): ?array
    {
        if (! class_exists(\ZipArchive::class)) {
            return null;
        }
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            return null;
        }
        $meta = json_decode((string) $zip->getFromName('meta.json'), true);
        $zip->close();

        return is_array($meta) ? $meta : null;
    }

    private static function restoreSnapshot(string $id): array
    {
        if (! preg_match('/^snap-[\w-]+$/', $id)) {
            throw new ApiException('Snapshot tidak valid.', 422);
        }
        $root = self::config()['root'];
        $json = self::dir() . '/' . $id . '.json';
        if (is_file($json)) {
            $meta = json_decode((string) file_get_contents($json), true);
            self::gitRun(['reset', '--keep', $meta['from']]);

            return $meta;
        }
        $file = self::dir() . '/' . $id . '.zip';
        $meta = is_file($file) ? self::zipMeta($file) : null;
        if (! $meta) {
            throw new ApiException('Snapshot tidak ditemukan.', 404);
        }
        $zip = new \ZipArchive();
        $zip->open($file);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (! str_starts_with($name, 'files/')) {
                continue;
            }
            $rel = substr($name, 6);
            if ($rel === '' || in_array('..', explode('/', $rel), true) || self::isProtected($rel)) {
                continue;
            }
            $dst = $root . $rel;
            if (! is_dir(dirname($dst))) {
                mkdir(dirname($dst), 0755, true);
            }
            $tmp = $dst . '.rb-' . getmypid();
            file_put_contents($tmp, $zip->getStream($name));
            if (is_file($dst)) {
                @chmod($tmp, fileperms($dst) & 0777);
            }
            rename($tmp, $dst);
            if (function_exists('opcache_invalidate') && str_ends_with($rel, '.php')) {
                @opcache_invalidate($dst, true);
            }
        }
        $zip->close();
        foreach ($meta['added'] ?? [] as $rel) {
            if (is_string($rel) && ! self::isProtected($rel) && ! in_array('..', explode('/', $rel), true)) {
                @unlink($root . $rel);
            }
        }
        if (! empty($meta['manifest'])) {
            self::saveManifest($meta['manifest']);
        }

        return $meta;
    }

    /** Rollback manual ke snapshot (file saja; database tidak diubah). */
    public static function rollback(string $id, ?int $actorId): array
    {
        $lock = fopen(self::dir() . '/update.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB) || self::running(self::state())) {
            throw new ApiException('Pembaruan sedang berjalan.', 409);
        }
        try {
            $meta = self::restoreSnapshot($id);
            self::resetCaches();
            self::patchState(static function ($s) use ($meta) {
                $s['installed'] = ['sha' => $meta['from'], 'title' => null, 'date' => null, 'installed_at' => gmdate('c'), 'method' => $meta['type'] ?? 'zip', 'rollback' => true];
                if (isset($s['check'])) {
                    $s['check']['checked_at'] = null; // paksa cek ulang
                }

                return $s;
            });
            Ops::event('update_rollback', 'succeeded', null, ['snapshot' => $id, 'to' => $meta['from']]);
            Audit::log($actorId, 'app_update_rollback', 'system', null, ['snapshot' => $id, 'to' => $meta['from']]);

            return ['ok' => true, 'sha' => $meta['from']];
        } catch (\Throwable $e) {
            Ops::event('update_rollback', 'failed', null, ['snapshot' => $id, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e instanceof ApiException ? $e : new ApiException('Rollback gagal: ' . $e->getMessage(), 500);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function pruneSnapshots(): void
    {
        foreach (array_slice(self::snapshots(), self::KEEP_SNAPSHOTS) as $s) {
            @unlink(self::dir() . '/' . $s['id'] . '.zip');
            @unlink(self::dir() . '/' . $s['id'] . '.json');
        }
    }

    /** Tandai versi yang sedang terpasang (untuk instalasi manual yang belum tercatat). */
    public static function markInstalled(string $sha, ?int $actorId): void
    {
        if (! preg_match('/^[0-9a-f]{40}$/', $sha)) {
            throw new ApiException('SHA commit tidak valid.', 422);
        }
        self::patchState(static function ($s) use ($sha) {
            $s['installed'] = ['sha' => $sha, 'title' => ($s['check']['latest']['sha'] ?? '') === $sha ? $s['check']['latest']['title'] : null,
                'date' => ($s['check']['latest']['sha'] ?? '') === $sha ? $s['check']['latest']['date'] : null, 'installed_at' => gmdate('c'), 'method' => 'manual'];
            $s['check']['checked_at'] = null;

            return $s;
        });
        Audit::log($actorId, 'app_update_mark', 'system', null, ['sha' => $sha]);
    }

    /* ------------------------------------------------------------------ proses eksternal */

    private static function procAvailable(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
    }

    private static function which(string ...$names): ?string
    {
        if (! self::procAvailable()) {
            return null;
        }
        foreach ($names as $n) {
            foreach (array_filter(explode(PATH_SEPARATOR, (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'))) as $dir) {
                if (is_file($dir . '/' . $n) && is_executable($dir . '/' . $n)) {
                    return $dir . '/' . $n;
                }
            }
            foreach (['/usr/local/bin/', '/usr/bin/', '/bin/'] as $dir) {
                if (is_file($dir . $n) && is_executable($dir . $n)) {
                    return $dir . $n;
                }
            }
        }

        return null;
    }

    public static function gitBinary(): ?string
    {
        return self::which('git');
    }

    public static function composerBinary(): ?string
    {
        $phar = self::config()['root'] . 'composer.phar';
        if (is_file($phar) && self::procAvailable()) {
            return $phar;
        }

        return self::which('composer');
    }

    /** @param list<string> $cmd */
    private static function exec(array $cmd, ?string $cwd = null, array $env = [], int $timeout = 600): string
    {
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? self::config()['root'], array_merge(getenv(), $env));
        if (! is_resource($proc)) {
            throw new \RuntimeException('Tidak dapat menjalankan ' . basename($cmd[0]));
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $start = time();
        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $st = proc_get_status($proc);
            if (! $st['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
                $code = $st['exitcode'];
                break;
            }
            if (time() - $start > $timeout) {
                proc_terminate($proc);
                throw new \RuntimeException(basename($cmd[0]) . ' melewati batas waktu.');
            }
            usleep(100000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        if ($code !== 0) {
            $tail = trim(mb_substr(trim($err ?: $out), -600));
            throw new \RuntimeException(basename($cmd[0]) . ' gagal (kode ' . $code . '): ' . $tail);
        }

        return $out;
    }

    /** @param list<string> $args */
    private static function gitRun(array $args, array $extraConfig = []): string
    {
        $git = self::gitBinary();
        if (! $git) {
            throw new \RuntimeException('git tidak tersedia.');
        }
        $root = rtrim(self::config()['root'], '/');
        $cmd = [$git, '-c', 'safe.directory=' . $root];
        foreach ($extraConfig as $c) {
            $cmd[] = '-c';
            $cmd[] = $c;
        }

        return self::exec(array_merge($cmd, $args), $root, ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C']);
    }

    /** @return array{0:string,1:list<string>} sha hasil fetch + file yang berubah */
    private static function gitFetch(array $cfg, string $expected): array
    {
        $status = trim(self::gitRun(['status', '--porcelain', '--untracked-files=no']));
        if ($status !== '') {
            throw new \RuntimeException('Ada perubahan lokal yang belum di-commit di server (' . count(preg_split('/\R/', $status)) . ' file). Simpan/buang perubahan itu dulu (git status).');
        }
        $extra = $cfg['token'] !== '' && str_starts_with($cfg['git_url'], 'https://')
            ? ['http.extraHeader=Authorization: Basic ' . base64_encode('x-access-token:' . $cfg['token'])] : [];
        self::gitRun(['fetch', '--quiet', '--no-tags', $cfg['git_url'], $cfg['branch']], $extra);
        $sha = trim(self::gitRun(['rev-parse', 'FETCH_HEAD']));
        if ($sha !== $expected) {
            // branch bergerak lagi sejak dicek: tetap pakai commit yang sudah dicek bila tersedia
            self::gitRun(['cat-file', '-e', $expected . '^{commit}']);
        }
        $head = trim(self::gitRun(['rev-parse', 'HEAD']));
        self::gitRun(['merge-base', '--is-ancestor', $head, $expected]);
        $changed = array_values(array_filter(preg_split('/\R/', self::gitRun(['diff', '--name-only', $head, $expected]))));

        return [$expected, $changed];
    }

    private static function composerInstall(): void
    {
        $bin = self::composerBinary();
        $cmd = str_ends_with($bin, '.phar') ? [PHP_BINARY && PHP_SAPI === 'cli' ? PHP_BINARY : (self::which('php') ?? 'php'), $bin] : [$bin];
        $home = self::dir() . '/composer-home';
        @mkdir($home, 0750, true);
        self::exec(array_merge($cmd, ['install', '--no-dev', '--no-interaction', '--no-progress', '--optimize-autoloader']), null, ['COMPOSER_HOME' => $home], 900);
    }

    private static function migrate(): bool
    {
        $before = Ops::schemaVersion();
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
        if (! is_executable($php)) {
            $php = self::which('php') ?? '';
        }
        if ($php === '') {
            throw new \RuntimeException('PHP CLI tidak ditemukan; migrasi memerlukan proses PHP baru.');
        }
        $root = self::config()['root'];
        // Semua langkah pasca-update (migrasi, seeder, checksum, bersihkan cache) di proses PHP baru dengan kode versi baru.
        // Backup database sudah dibuat updater sebelum file diganti.
        self::exec([$php, '-d', 'opcache.enable_cli=0', $root . 'spark', 'chatai:upgrade', '--skip-backup', '--no-header'], $root);
        Ops::recordChecksums();
        foreach (Ops::migrationStatus() as $migration) {
            if ($migration['state'] === 'pending') {
                throw new \RuntimeException('Migrasi belum diterapkan: ' . $migration['version']);
            }
        }

        return Ops::schemaVersion() !== $before;
    }

    private static function resetCaches(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        clearstatcache(true);
        Settings::flush();
        try {
            cache()->clean();
        } catch (\Throwable $e) {
            // cache opsional
        }
    }

    private static function rmTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
