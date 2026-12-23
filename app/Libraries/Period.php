<?php

namespace App\Libraries;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Periode kuota paket per workspace (1.25.0). Semua waktu bisnis memakai WIB (Asia/Jakarta, GMT+7);
 * database tetap menyimpan UTC, jadi batas periode dikonversi ke UTC sebelum dipakai di query.
 *
 * - Paket berbayar: bulan kalender WIB (tanggal 1 pukul 00.00 WIB).
 * - Paket Free: siklus 1 bulan yang baru dimulai saat pemakaian pertama (workspaces.free_cycle_start),
 *   lalu berulang tiap bulan pada tanggal & jam yang sama (tanggal 29–31 menyesuaikan akhir bulan).
 *   Sebelum pemakaian pertama, siklus belum berjalan dan pemakaian dihitung 0.
 */
final class Period
{
    public const TZ = 'Asia/Jakarta';

    private static array $cache = [];

    public static function flush(): void
    {
        self::$cache = [];
    }

    public static function tz(): DateTimeZone
    {
        return new DateTimeZone(self::TZ);
    }

    /** Workspace sedang memakai paket Free (tanpa langganan, langganan berakhir, atau paket berkode free). */
    public static function isFree(int $workspaceId): bool
    {
        $sub = Entitlements::subscription($workspaceId);

        return ! $sub || in_array($sub['status'], ['canceled', 'expired'], true) || ($sub['plan_code'] ?? '') === 'free';
    }

    /**
     * @return array{0:string,1:string,2:string,kind:string,started:bool,start:?string,end:?string}
     *   [label, awal UTC, akhir UTC) + info; label dipakai sebagai kunci pengingat.
     */
    public static function workspace(int $workspaceId, ?int $now = null): array
    {
        $key = $workspaceId . ':' . ($now ?? 0);
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        if (! self::isFree($workspaceId)) {
            [$label, $start, $end] = Util::monthRange(null, $now);

            return self::$cache[$key] = [$label, $start, $end, 'kind' => 'month', 'started' => true, 'start' => $start, 'end' => $end];
        }
        $anchor = db_connect()->table('workspaces')->select('free_cycle_start')->where('id', $workspaceId)->get()->getRow()->free_cycle_start ?? null;
        if (! $anchor) {
            $t = gmdate('Y-m-d H:i:s', $now ?? time());

            return self::$cache[$key] = ['belum-mulai', $t, $t, 'kind' => 'cycle', 'started' => false, 'start' => null, 'end' => null];
        }
        [$start, $end] = self::cycle($anchor, $now ?? time());

        return self::$cache[$key] = ['siklus-' . substr($start, 0, 10), $start, $end, 'kind' => 'cycle', 'started' => true, 'start' => $start, 'end' => $end];
    }

    /** Mulai siklus Free pada pemakaian pertama (idempoten; tidak berpengaruh untuk paket berbayar). */
    public static function touch(int $workspaceId): void
    {
        if ($workspaceId <= 0 || ! self::isFree($workspaceId)) {
            return;
        }
        $db = db_connect();
        $db->table('workspaces')->where('id', $workspaceId)->where('free_cycle_start IS NULL')->update(['free_cycle_start' => Util::now()]);
        if ($db->affectedRows()) {
            self::flush();
        }
    }

    /**
     * Siklus bulanan yang memuat $now, berjangkar pada $anchorUtc (dihitung dalam WIB).
     * @return array{0:string,1:string} [awal UTC, akhir UTC)
     */
    public static function cycle(string $anchorUtc, int $now): array
    {
        $tz = self::tz();
        $anchor = (new DateTimeImmutable($anchorUtc, new DateTimeZone('UTC')))->setTimezone($tz);
        $nowDt = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
        if ($nowDt < $anchor) {
            return [self::utc($anchor), self::utc(self::addMonths($anchor, 1))];
        }
        $k = ((int) $nowDt->format('Y') - (int) $anchor->format('Y')) * 12 + ((int) $nowDt->format('n') - (int) $anchor->format('n'));
        while ($k > 0 && self::addMonths($anchor, $k) > $nowDt) {
            $k--;
        }
        while (self::addMonths($anchor, $k + 1) <= $nowDt) {
            $k++;
        }

        return [self::utc(self::addMonths($anchor, $k)), self::utc(self::addMonths($anchor, $k + 1))];
    }

    /** Tambah n bulan dengan tanggal dijepit ke akhir bulan (31 Jan + 1 bulan = 28/29 Feb, bukan 3 Mar). */
    public static function addMonths(DateTimeImmutable $d, int $n): DateTimeImmutable
    {
        $y = (int) $d->format('Y');
        $m = (int) $d->format('n') + $n;
        $y += intdiv($m - 1, 12);
        $m = ($m - 1) % 12 + 1;
        $day = min((int) $d->format('j'), (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), $d->getTimezone()))->format('t'));

        return $d->setDate($y, $m, $day);
    }

    public static function utc(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Tampilkan waktu UTC dari database sebagai WIB, mis. "5 Jan 2027 14.30 WIB". */
    public static function wib(?string $utc, bool $withTime = true): string
    {
        if (! $utc) {
            return '-';
        }
        $d = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(self::tz());
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $s = $d->format('j') . ' ' . $months[(int) $d->format('n') - 1] . ' ' . $d->format('Y');

        return $withTime ? $s . ' ' . $d->format('H.i') . ' WIB' : $s;
    }
}
