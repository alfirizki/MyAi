<?php

namespace App\Libraries;

/** Versi aplikasi (file VERSION di root) dan catatan rilis (CHANGELOG.md). */
final class Version
{
    public const PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/';

    public static function current(): string
    {
        $v = trim((string) @file_get_contents(rtrim(ROOTPATH, '/') . '/VERSION'));

        return self::valid($v) ? $v : '0.0.0';
    }

    public static function valid(?string $v): bool
    {
        return is_string($v) && strlen($v) <= 40 && preg_match(self::PATTERN, $v) === 1;
    }

    /** Bagian "## [x.y.z] - tanggal" dari CHANGELOG.md → [{version, date, items[]}] urut dari terbaru. */
    public static function parseChangelog(string $text): array
    {
        $out = [];
        $cur = null;
        foreach (preg_split('/\R/', $text) as $line) {
            if (preg_match('/^##\s+\[?v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\]?\s*(?:[-–—]\s*(\d{4}-\d{2}-\d{2}))?/', $line, $m)) {
                if ($cur) {
                    $out[] = $cur;
                }
                $cur = ['version' => $m[1], 'date' => $m[2] ?? null, 'items' => []];
                continue;
            }
            if ($cur && preg_match('/^\s*[-*]\s+(.+)$/', $line, $m)) {
                $cur['items'][] = mb_substr(trim($m[1]), 0, 500);
            } elseif ($cur && trim($line) !== '' && $cur['items'] && preg_match('/^\s{2,}\S/', $line)) {
                $cur['items'][count($cur['items']) - 1] .= ' ' . trim($line);
            }
        }
        if ($cur) {
            $out[] = $cur;
        }
        usort($out, static fn ($a, $b) => version_compare($b['version'], $a['version']));

        return $out;
    }

    /** Catatan rilis setelah $from sampai dengan $to (maks. 20 rilis). */
    public static function notesBetween(string $text, ?string $from, ?string $to): array
    {
        $notes = array_values(array_filter(self::parseChangelog($text), static fn ($r) => ($from === null || version_compare($r['version'], $from, '>'))
            && ($to === null || version_compare($r['version'], $to, '<='))));

        return array_slice($notes, 0, 20);
    }

    /** Catatan rilis lokal (versi terpasang dan sebelumnya). */
    public static function localNotes(int $limit = 5): array
    {
        $text = (string) @file_get_contents(rtrim(ROOTPATH, '/') . '/CHANGELOG.md');

        return array_slice(self::notesBetween($text, null, self::current()), 0, $limit);
    }
}
