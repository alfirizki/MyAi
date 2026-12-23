<?php

namespace App\Libraries;

use Config\ChatAI;
use Config\Database;

/**
 * Backup & uji restore MariaDB.
 * - Dump memakai mariadb-dump/mysqldump bila ada; bila tidak (shared hosting) memakai dumper PHP murni.
 * - Setiap backup: .sql.gz + .json (sha256, schema, jumlah baris per tabel).
 * - Uji restore: import ke database terpisah (chatai.restoreTestDatabase) lalu bandingkan jumlah baris;
 *   tanpa database uji, dilakukan verifikasi struktural (checksum, gzip, semua tabel ada CREATE + data).
 */
final class Backup
{
    public static function dir(): string
    {
        $dir = config(ChatAI::class)->backupPath;
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
            file_put_contents($dir . '/index.html', '');
            file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }

        return $dir;
    }

    private static function bin(string ...$names): ?string
    {
        if (! function_exists('shell_exec') || in_array('shell_exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
            return null;
        }
        foreach ($names as $n) {
            $p = trim((string) @shell_exec('command -v ' . escapeshellarg($n) . ' 2>/dev/null'));
            if ($p !== '') {
                return $p;
            }
        }

        return null;
    }

    private static function tables(\CodeIgniter\Database\BaseConnection $db): array
    {
        return array_map(static fn ($r) => array_values($r)[0], $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->getResultArray());
    }

    public static function rowCounts(?\CodeIgniter\Database\BaseConnection $db = null): array
    {
        $db ??= db_connect();
        $out = [];
        foreach (self::tables($db) as $t) {
            if (in_array($t, ['ci_sessions', 'rate_limits', 'api_metrics'], true)) {
                continue;
            }
            $out[$t] = (int) $db->query('SELECT COUNT(*) n FROM `' . str_replace('`', '', $t) . '`')->getRow()->n;
        }
        ksort($out);

        return $out;
    }

    /** @return array meta backup */
    public static function create(string $trigger = 'cli'): array
    {
        @set_time_limit(600);
        $dir = self::dir();
        $id = gmdate('Ymd\THis\Z') . '-' . Util::token(6);
        $file = $dir . '/' . $id . '.sql.gz';
        Ops::event('backup', 'started', $id, ['trigger' => $trigger]);
        try {
            $counts = self::rowCounts();
            $engine = self::dumpTo($file);
            $meta = ['id' => $id, 'created_at' => gmdate('c'), 'schema_version' => Ops::schemaVersion(), 'sha256' => hash_file('sha256', $file),
                'size' => filesize($file), 'engine' => $engine, 'tables' => $counts, 'app' => 'chatai-ci4'];
            file_put_contents($dir . '/' . $id . '.json', json_encode($meta, JSON_PRETTY_PRINT));
            @chmod($file, 0600);
            Ops::event('backup', 'succeeded', $id, ['size' => $meta['size'], 'engine' => $engine, 'trigger' => $trigger]);
            self::prune(config(ChatAI::class)->backupRetention);
            // Salinan ke luar server (bukan saat updater membuat backup cepat sebelum pembaruan).
            if (in_array($trigger, ['cli', 'admin', 'cron'], true) && BackupRemote::mode() !== 'none') {
                $meta['remote'] = BackupRemote::push($id);
            }

            return $meta;
        } catch (\Throwable $e) {
            @unlink($file);
            Ops::event('backup', 'failed', $id, ['error' => mb_substr($e->getMessage(), 0, 500), 'trigger' => $trigger]);
            throw new ApiException('Backup gagal: ' . $e->getMessage(), 500);
        }
    }

    /** @return string engine yang dipakai */
    public static function dumpTo(string $file): string
    {
        $db = config(Database::class)->default;
        $bin = self::bin('mariadb-dump', 'mysqldump');
        if ($bin && function_exists('proc_open')) {
            $cmd = sprintf('%s --single-transaction --routines --triggers --hex-blob --default-character-set=utf8mb4 --ignore-table=%s --ignore-table=%s -h %s -P %d -u %s %s | gzip -6 > %s; exit ${PIPESTATUS[0]}',
                escapeshellarg($bin), escapeshellarg($db['database'] . '.rate_limits'), escapeshellarg($db['database'] . '.api_metrics'),
                escapeshellarg($db['hostname']), (int) ($db['port'] ?: 3306), escapeshellarg($db['username']), escapeshellarg($db['database']), escapeshellarg($file));
            $proc = proc_open(['bash', '-c', $cmd], [2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['MYSQL_PWD' => (string) $db['password']]));
            $err = stream_get_contents($pipes[2]);
            $code = proc_close($proc);
            if ($code === 0 && is_file($file) && filesize($file) > 100) {
                return basename($bin);
            }
            log_message('warning', '[backup] dump CLI gagal ({code}): {err} — beralih ke dumper PHP', ['code' => $code, 'err' => trim((string) $err)]);
        }
        self::phpDump($file);

        return 'php';
    }

    /** Dumper PHP murni (konsisten via transaksi REPEATABLE READ). */
    public static function phpDump(string $file): void
    {
        $db = db_connect();
        $gz = gzopen($file, 'wb6');
        if (! $gz) {
            throw new \RuntimeException('Tidak dapat menulis ' . $file);
        }
        $w = static fn (string $s) => gzwrite($gz, $s);
        $w("-- Chat AI PHP dump " . gmdate('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\n\n");
        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $mysqli = $db->connID;
        foreach (self::tables($db) as $t) {
            $q = '`' . str_replace('`', '``', $t) . '`';
            $create = $db->query('SHOW CREATE TABLE ' . $q)->getRowArray()['Create Table'];
            $w("DROP TABLE IF EXISTS {$q};\n{$create};\n");
            if (in_array($t, ['rate_limits', 'api_metrics', 'ci_sessions'], true)) {
                $w("\n");
                continue;
            }
            $res = $mysqli->query('SELECT * FROM ' . $q, MYSQLI_USE_RESULT);
            $batch = [];
            $batchBytes = 0;
            while ($row = $res->fetch_row()) {
                $vals = array_map(static fn ($v) => $v === null ? 'NULL' : "'" . $mysqli->real_escape_string((string) $v) . "'", $row);
                $tuple = '(' . implode(',', $vals) . ')';
                $batch[] = $tuple;
                $batchBytes += strlen($tuple);
                // Batasi satu INSERT ±1 MB agar import/uji restore hemat memori (memory_limit 128 MB).
                if (count($batch) >= 200 || $batchBytes >= 1024 * 1024) {
                    $w("INSERT INTO {$q} VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                    $batchBytes = 0;
                }
            }
            $res->free();
            if ($batch) {
                $w("INSERT INTO {$q} VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            $w("\n");
        }
        foreach ($db->query('SHOW TRIGGERS')->getResultArray() as $tr) {
            $sql = $db->query('SHOW CREATE TRIGGER `' . str_replace('`', '``', $tr['Trigger']) . '`')->getRowArray()['SQL Original Statement'];
            $sql = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $sql);
            $w("DROP TRIGGER IF EXISTS `{$tr['Trigger']}`;\nDELIMITER ;;\n{$sql} ;;\nDELIMITER ;\n");
        }
        $db->query('COMMIT');
        $w("SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- selesai\n");
        gzclose($gz);
    }

    /** Import file .sql.gz ke koneksi DB (memahami DELIMITER). */
    public static function import(string $file, \CodeIgniter\Database\BaseConnection $db): int
    {
        @set_time_limit(1200);
        $gz = gzopen($file, 'rb');
        if (! $gz) {
            throw new \RuntimeException('Tidak dapat membaca backup.');
        }
        $mysqli = $db->connID;
        $mysqli->query('SET FOREIGN_KEY_CHECKS=0');
        $delim = ';';
        $stmt = '';
        $n = 0;
        while (($line = gzgets($gz)) !== false) {
            $trim = rtrim($line, "\r\n");
            if ($stmt === '' && (str_starts_with($trim, '--') || trim($trim) === '')) {
                continue;
            }
            if ($stmt === '' && preg_match('/^DELIMITER\s+(\S+)/i', $trim, $m)) {
                $delim = $m[1];
                continue;
            }
            if ($stmt === '' && str_starts_with($trim, '/*!') && str_ends_with(rtrim($trim), '*/;')) {
                $mysqli->query(rtrim(rtrim($trim), ';'));
                continue;
            }
            $stmt .= $line;
            if (str_ends_with(rtrim($trim), $delim)) {
                $sql = substr(rtrim($stmt), 0, -strlen($delim));
                if (! $mysqli->query($sql)) {
                    gzclose($gz);
                    throw new \RuntimeException('Import gagal pada pernyataan #' . ($n + 1) . ': ' . $mysqli->error);
                }
                $n++;
                $stmt = '';
            }
        }
        gzclose($gz);
        $mysqli->query('SET FOREIGN_KEY_CHECKS=1');

        return $n;
    }

    public static function find(string $id): ?array
    {
        foreach (Ops::backups() as $b) {
            if ($b['id'] === $id) {
                return $b;
            }
        }

        return null;
    }

    /** @return array hasil uji restore */
    public static function restoreTest(?string $id = null, string $trigger = 'cli'): array
    {
        @set_time_limit(1200);
        Util::raiseMemory();
        $backup = $id ? self::find($id) : (Ops::backups()[0] ?? null);
        if (! $backup) {
            throw new ApiException('Belum ada backup untuk diuji. Buat backup terlebih dahulu.', 409);
        }
        $meta = json_decode((string) @file_get_contents(dirname($backup['path']) . '/' . $backup['id'] . '.json'), true) ?: [];
        $result = ['backup_id' => $backup['id'], 'checksum' => $backup['status'] === 'valid'];
        try {
            if (! $result['checksum']) {
                throw new \RuntimeException('Checksum backup tidak cocok (' . $backup['status'] . ').');
            }
            $testDb = trim((string) config(ChatAI::class)->restoreTestDatabase);
            if ($testDb !== '') {
                $cfg = config(Database::class)->default;
                $cfg['database'] = $testDb;
                $conn = Database::connect($cfg, false);
                $conn->query('SET FOREIGN_KEY_CHECKS=0');
                foreach ($conn->query("SHOW TRIGGERS")->getResultArray() as $tr) {
                    $conn->query('DROP TRIGGER IF EXISTS `' . $tr['Trigger'] . '`');
                }
                foreach (self::tables($conn) as $t) {
                    $conn->query('DROP TABLE IF EXISTS `' . str_replace('`', '``', $t) . '`');
                }
                $statements = self::import($backup['path'], $conn);
                $restored = self::rowCounts($conn);
                $expected = $meta['tables'] ?? [];
                $diff = [];
                foreach ($expected as $t => $n) {
                    if (($restored[$t] ?? -1) !== (int) $n) {
                        $diff[$t] = ['expected' => (int) $n, 'restored' => $restored[$t] ?? null];
                    }
                }
                if ($diff) {
                    throw new \RuntimeException('Jumlah baris berbeda pada ' . count($diff) . ' tabel: ' . json_encode($diff));
                }
                $result += ['mode' => 'import', 'database' => $testDb, 'statements' => $statements, 'tables' => count($restored)];
                $conn->close();
            } else {
                // Verifikasi struktural: baca seluruh gzip, pastikan semua tabel ada CREATE TABLE.
                // Dibaca per potongan maks. 1 MB (baris INSERT bisa sangat panjang): memori tetap kecil.
                $gz = gzopen($backup['path'], 'rb');
                $creates = [];
                $bytes = 0;
                $lineStart = true;
                while (($line = gzgets($gz, 1024 * 1024)) !== false) {
                    $bytes += strlen($line);
                    if ($lineStart && preg_match('/^CREATE TABLE `([^`]+)`/', $line, $m)) {
                        $creates[$m[1]] = true;
                    }
                    $lineStart = str_ends_with($line, "\n");
                }
                $okEof = gzeof($gz);
                gzclose($gz);
                $missing = array_diff(array_keys($meta['tables'] ?? []), array_keys($creates));
                if (! $okEof || $missing || ! $creates) {
                    throw new \RuntimeException('Backup tidak lengkap' . ($missing ? ': tabel hilang ' . implode(', ', $missing) : '.'));
                }
                $result += ['mode' => 'verify', 'tables' => count($creates), 'uncompressed_bytes' => $bytes,
                    'note' => 'Verifikasi struktural. Set chatai.restoreTestDatabase untuk uji import penuh.'];
            }
            Ops::event('restore_test', 'succeeded', $backup['id'], $result + ['trigger' => $trigger]);
            $result['ok'] = true;
        } catch (\Throwable $e) {
            $result += ['ok' => false, 'error' => $e->getMessage()];
            Ops::event('restore_test', 'failed', $backup['id'], $result + ['trigger' => $trigger]);
        }

        return $result;
    }

    public static function prune(int $keep): void
    {
        foreach (array_slice(Ops::backups(), max(1, $keep)) as $b) {
            @unlink($b['path']);
            @unlink(dirname($b['path']) . '/' . $b['id'] . '.json');
            Ops::event('backup_prune', 'succeeded', $b['id']);
        }
    }
}
