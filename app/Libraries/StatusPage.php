<?php

namespace App\Libraries;

/**
 * Halaman status publik (/status): kondisi komponen tanpa detail internal, ketersediaan 24 jam & 7 hari
 * dari api_metrics, dan pengumuman insiden/pemeliharaan yang diatur admin (Pengaturan sistem → Status layanan).
 */
final class StatusPage
{
    public const LABELS = ['ok' => 'Normal', 'degraded' => 'Terganggu sebagian', 'down' => 'Gangguan', 'maintenance' => 'Pemeliharaan'];

    public static function snapshot(): array
    {
        $cache = cache();
        if (ENVIRONMENT !== 'testing' && is_array($hit = $cache->get('status_page'))) {
            return $hit;
        }
        $components = [];
        try {
            db_connect()->query('SELECT 1');
            $dbOk = true;
        } catch (\Throwable) {
            $dbOk = false;
        }
        $components[] = ['name' => 'Aplikasi web & dashboard', 'status' => $dbOk ? 'ok' : 'down'];
        $last = $dbOk ? self::rate(60) : null;
        $components[] = ['name' => 'Chat AI', 'status' => ! $dbOk ? 'down' : self::providerStatus()];
        if ($dbOk && ApiKeys::enabled()) {
            $components[] = ['name' => 'API (/v1)', 'status' => $last && $last['requests'] >= 20 && $last['ok_pct'] < 95 ? 'degraded' : 'ok'];
        }
        if ($dbOk && Research::configured()) {
            $components[] = ['name' => 'Riset web', 'status' => 'ok'];
        }
        if ($dbOk && (ManualPayment::configured() || Midtrans::configured())) {
            $components[] = ['name' => 'Pembayaran', 'status' => 'ok'];
        }
        $level = (string) Settings::get('status.level');
        $notice = trim((string) Settings::get('status.notice'));
        if ($level !== 'none' && $level !== '') {
            $affected = $level === 'maintenance' ? 'maintenance' : ($level === 'major' ? 'down' : 'degraded');
            foreach ($components as &$c) {
                if ($c['status'] === 'ok' && in_array($c['name'], ['Chat AI', 'API (/v1)'], true)) {
                    $c['status'] = $affected;
                }
            }
            unset($c);
        }
        $worst = 'ok';
        foreach ($components as $c) {
            $worst = self::worse($worst, $c['status']);
        }
        $data = [
            'overall' => $worst,
            'headline' => match ($worst) {
                'ok' => 'Semua layanan berjalan normal',
                'maintenance' => 'Sedang ada pemeliharaan terjadwal',
                'degraded' => 'Sebagian layanan terganggu',
                default => 'Terjadi gangguan layanan',
            },
            'components' => $components,
            'notice' => $level !== 'none' && $notice !== '' ? $notice : null,
            'notice_at' => $level !== 'none' && $notice !== '' ? (db_connect()->table('settings')->select('updated_at')->where('key', 'status.notice')->get()->getRow()->updated_at ?? null) : null,
            'uptime' => $dbOk ? ['24h' => self::rate(1440)['ok_pct'] ?? null, '7d' => self::rate(10080)['ok_pct'] ?? null] : null,
            'checked_at' => Util::now(),
        ];
        $cache->save('status_page', $data, 60);

        return $data;
    }

    /** Persentase permintaan tanpa error 5xx dalam $minutes terakhir (null bila belum ada data). */
    private static function rate(int $minutes): ?array
    {
        try {
            $row = db_connect()->query("SELECT COALESCE(SUM(count),0) n, COALESCE(SUM(CASE WHEN status_class='5xx' THEN count END),0) e FROM api_metrics WHERE bucket >= ? AND action NOT LIKE 'http%'",
                [gmdate('Y-m-d H:i:00', time() - $minutes * 60)])->getRowArray();
        } catch (\Throwable) {
            return null;
        }
        $n = (int) $row['n'];

        return $n === 0 ? null : ['requests' => $n, 'ok_pct' => round(100 - (int) $row['e'] / $n * 100, 2)];
    }

    private static function providerStatus(): string
    {
        $rows = db_connect()->table('models m')->select('p.last_status')->join('providers p', 'p.id = m.provider_id')
            ->where(['m.active' => 1, 'p.active' => 1])->groupBy('p.id, p.last_status')->get()->getResultArray();
        if (! $rows) {
            return 'down';
        }
        $err = count(array_filter($rows, static fn ($r) => $r['last_status'] === 'error'));

        return $err === 0 ? 'ok' : ($err < count($rows) ? 'degraded' : 'down');
    }

    private static function worse(string $a, string $b): string
    {
        $rank = ['ok' => 0, 'maintenance' => 1, 'degraded' => 2, 'down' => 3];

        return ($rank[$b] ?? 0) > ($rank[$a] ?? 0) ? $b : $a;
    }
}
