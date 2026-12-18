<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Metrik ringan per menit di MariaDB (api_metrics): jumlah, durasi total/maks, jumlah request lambat,
 * per action/span dan kelas status. Diekspos ke dashboard admin & endpoint Prometheus /metrics.
 */
final class Metrics
{
    private static bool $disabled = false;

    public static function record(string $action, int $status, float $ms): void
    {
        if (self::$disabled) {
            return;
        }
        try {
            $class = $status >= 500 ? '5xx' : ($status >= 400 ? '4xx' : ($status >= 300 ? '3xx' : '2xx'));
            $ms = (int) round($ms);
            $slow = $ms >= config(ChatAI::class)->slowRequestMs ? 1 : 0;
            db_connect()->query(
                'INSERT INTO api_metrics (bucket, action, status_class, count, total_ms, max_ms, slow) VALUES (?, ?, ?, 1, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE count = count + 1, total_ms = total_ms + VALUES(total_ms), max_ms = GREATEST(max_ms, VALUES(max_ms)), slow = slow + VALUES(slow)',
                [gmdate('Y-m-d H:i:00'), mb_substr($action, 0, 60), $class, $ms, $ms, $slow]
            );
        } catch (\Throwable) {
            self::$disabled = true; // tabel belum ada / DB bermasalah: jangan ganggu request
        }
    }

    /** Ringkasan N menit terakhir. */
    public static function summary(int $minutes = 60): array
    {
        $db = db_connect();
        $since = gmdate('Y-m-d H:i:00', time() - $minutes * 60);
        $tot = $db->query("SELECT COALESCE(SUM(count),0) n, COALESCE(SUM(CASE WHEN status_class='5xx' THEN count END),0) e5, COALESCE(SUM(CASE WHEN status_class='4xx' THEN count END),0) e4,
            COALESCE(SUM(total_ms),0) ms, COALESCE(MAX(max_ms),0) mx, COALESCE(SUM(slow),0) slow FROM api_metrics WHERE bucket >= ? AND action NOT LIKE 'provider%' AND action NOT LIKE 'http%'", [$since])->getRowArray();
        $prov = $db->query("SELECT COALESCE(SUM(count),0) n, COALESCE(SUM(CASE WHEN status_class IN ('5xx','4xx') THEN count END),0) e, COALESCE(SUM(total_ms),0) ms, COALESCE(MAX(max_ms),0) mx
            FROM api_metrics WHERE bucket >= ? AND action LIKE 'provider%'", [$since])->getRowArray();
        $top = $db->query("SELECT action, SUM(count) n, ROUND(SUM(total_ms)/SUM(count)) avg_ms, MAX(max_ms) max_ms, SUM(CASE WHEN status_class='5xx' THEN count ELSE 0 END) errors
            FROM api_metrics WHERE bucket >= ? GROUP BY action ORDER BY n DESC LIMIT 12", [$since])->getResultArray();
        $series = $db->query("SELECT DATE_FORMAT(bucket, '%Y-%m-%d %H:%i:00') t, SUM(count) n, SUM(CASE WHEN status_class='5xx' THEN count ELSE 0 END) e
            FROM api_metrics WHERE bucket >= ? AND action NOT LIKE 'provider%' AND action NOT LIKE 'http%' GROUP BY bucket ORDER BY bucket", [$since])->getResultArray();
        $n = (int) $tot['n'];

        return [
            'window_minutes' => $minutes,
            'requests' => $n, 'errors_5xx' => (int) $tot['e5'], 'errors_4xx' => (int) $tot['e4'],
            'error_rate' => $n ? round($tot['e5'] / $n * 100, 2) : 0.0,
            'avg_ms' => $n ? (int) round($tot['ms'] / $n) : 0, 'max_ms' => (int) $tot['mx'], 'slow' => (int) $tot['slow'],
            'provider' => ['calls' => (int) $prov['n'], 'errors' => (int) $prov['e'], 'avg_ms' => $prov['n'] ? (int) round($prov['ms'] / $prov['n']) : 0, 'max_ms' => (int) $prov['mx']],
            'top' => $top, 'series' => $series,
        ];
    }

    /** Format teks Prometheus. */
    public static function prometheus(): string
    {
        $db = db_connect();
        $lines = [];
        $add = static function (string $name, string $type, string $help, array $samples) use (&$lines): void {
            $lines[] = "# HELP {$name} {$help}";
            $lines[] = "# TYPE {$name} {$type}";
            foreach ($samples as [$labels, $value]) {
                $l = $labels ? '{' . implode(',', array_map(static fn ($k, $v) => $k . '="' . addcslashes((string) $v, "\"\\\n") . '"', array_keys($labels), $labels)) . '}' : '';
                $lines[] = $name . $l . ' ' . $value;
            }
        };
        $since = gmdate('Y-m-d H:i:00', time() - 300);
        $rows = $db->query('SELECT action, status_class, SUM(count) n, SUM(total_ms) ms, MAX(max_ms) mx FROM api_metrics WHERE bucket >= ? GROUP BY action, status_class', [$since])->getResultArray();
        $add('chatai_requests_5m', 'gauge', 'Jumlah request/span 5 menit terakhir', array_map(static fn ($r) => [['action' => $r['action'], 'status' => $r['status_class']], (int) $r['n']], $rows));
        $add('chatai_request_duration_ms_avg_5m', 'gauge', 'Rata-rata durasi (ms) 5 menit terakhir', array_map(static fn ($r) => [['action' => $r['action'], 'status' => $r['status_class']], $r['n'] ? round($r['ms'] / $r['n'], 1) : 0], $rows));
        $add('chatai_request_duration_ms_max_5m', 'gauge', 'Durasi maksimum (ms) 5 menit terakhir', array_map(static fn ($r) => [['action' => $r['action'], 'status' => $r['status_class']], (int) $r['mx']], $rows));
        $add('chatai_users_active', 'gauge', 'Pengguna aktif', [[[], $db->table('users')->where('active', 1)->countAllResults()]]);
        $add('chatai_token_inflight', 'gauge', 'Kunci kuota in-flight', [[[], $db->table('token_inflight')->countAllResults()]]);
        $add('chatai_token_inflight_stale', 'gauge', 'Kunci kuota stale', [[[], count(Quota::staleLocks())]]);
        [, $start, $end] = Util::monthRange();
        $tok = (int) ($db->table('token_usage')->selectSum('total_tokens', 't')->where('created_at >=', $start)->where('created_at <', $end)->get()->getRow()->t ?? 0);
        $add('chatai_tokens_month_total', 'gauge', 'Total token bulan berjalan (UTC)', [[[], $tok]]);
        $latest = Ops::backups()[0] ?? null;
        $add('chatai_backup_age_seconds', 'gauge', 'Umur backup terakhir', [[[], $latest ? time() - strtotime((string) $latest['created_at']) : -1]]);
        $add('chatai_maintenance', 'gauge', 'Mode maintenance', [[[], Ops::maintenance() ? 1 : 0]]);

        return implode("\n", $lines) . "\n";
    }

    public static function prune(int $days = 14): int
    {
        db_connect()->table('api_metrics')->where('bucket <', gmdate('Y-m-d H:i:s', time() - $days * 86400))->delete();

        return db_connect()->affectedRows();
    }
}
