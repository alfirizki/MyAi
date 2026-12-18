<?php

namespace App\Libraries;

/**
 * Parser Markdown minimal → blok terstruktur (untuk generator dokumen)
 * dan → HTML ter-escape (untuk PDF & halaman share).
 */
final class Markdown
{
    /** @return list<array{type:string, ...}> */
    public static function blocks(string $md): array
    {
        $lines = preg_split('/\R/u', str_replace("\t", '    ', $md)) ?: [];
        $blocks = [];
        $n = count($lines);
        $isSep = static fn (string $l): bool => (bool) preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/', $l);
        $row = static fn (string $l): array => array_map('trim', explode('|', trim(trim($l), '|')));
        for ($i = 0; $i < $n;) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;
                continue;
            }
            if (preg_match('/^\s*(```|~~~)\s*([\w+#.-]*)\s*$/', $line, $m)) {
                $buf = [];
                $i++;
                while ($i < $n && ! str_starts_with(trim($lines[$i]), $m[1])) {
                    $buf[] = $lines[$i++];
                }
                $i++;
                $blocks[] = ['type' => 'code', 'lang' => $m[2], 'text' => implode("\n", $buf)];
                continue;
            }
            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
                $blocks[] = ['type' => 'heading', 'level' => strlen($m[1]), 'text' => $m[2]];
                $i++;
                continue;
            }
            if (preg_match('/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line)) {
                $blocks[] = ['type' => 'hr'];
                $i++;
                continue;
            }
            if (str_contains($line, '|') && $i + 1 < $n && $isSep($lines[$i + 1])) {
                $rows = [$row($line)];
                $i += 2;
                while ($i < $n && str_contains($lines[$i], '|') && trim($lines[$i]) !== '') {
                    $rows[] = $row($lines[$i++]);
                }
                $blocks[] = ['type' => 'table', 'rows' => $rows];
                continue;
            }
            if (preg_match('/^\s*>\s?(.*)$/', $line)) {
                $buf = [];
                while ($i < $n && preg_match('/^\s*>\s?(.*)$/', $lines[$i], $m)) {
                    $buf[] = $m[1];
                    $i++;
                }
                $blocks[] = ['type' => 'quote', 'text' => implode("\n", $buf)];
                continue;
            }
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $line, $m)) {
                $ordered = ctype_digit($m[2][0]);
                $items = [];
                while ($i < $n && preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $lines[$i], $mm)) {
                    $items[] = ['text' => $mm[3], 'depth' => min(3, intdiv(strlen($mm[1]), 2))];
                    $i++;
                }
                $blocks[] = ['type' => 'list', 'ordered' => $ordered, 'items' => $items];
                continue;
            }
            $buf = [];
            while ($i < $n && trim($lines[$i]) !== '' && ! preg_match('/^\s*(```|~~~|#{1,6}\s|>|([-*+]|\d+[.)])\s+)/', $lines[$i])
                && ! (str_contains($lines[$i], '|') && $i + 1 < $n && $isSep($lines[$i + 1]))) {
                $buf[] = trim($lines[$i++]);
            }
            if (! $buf) {
                $buf[] = trim($lines[$i++]);
            }
            $blocks[] = ['type' => 'paragraph', 'text' => implode("\n", $buf)];
        }

        return $blocks;
    }

    /** Hapus sintaks inline (**, *, `, [t](u)) → teks polos. */
    public static function plain(string $text): string
    {
        $text = preg_replace('/\[([^\]]+)\]\((https?:[^)]+)\)/', '$1 ($2)', $text) ?? $text;
        $text = preg_replace('/(\*\*|__)(.+?)\1/s', '$2', $text) ?? $text;
        $text = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?!\w)/s', '$1', $text) ?? $text;
        $text = preg_replace('/~~(.+?)~~/s', '$1', $text) ?? $text;

        return preg_replace('/`([^`]+)`/', '$1', $text) ?? $text;
    }

    public static function inlineHtml(string $text): string
    {
        $h = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $h = preg_replace('/`([^`]+)`/', '<code>$1</code>', $h) ?? $h;
        $h = preg_replace('/(\*\*|__)(.+?)\1/s', '<strong>$2</strong>', $h) ?? $h;
        $h = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?!\w)/s', '<em>$1</em>', $h) ?? $h;
        $h = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s)&]+)\)/', '<a href="$2" rel="noopener noreferrer nofollow">$1</a>', $h) ?? $h;

        return nl2br($h, false);
    }

    public static function toHtml(string $md): string
    {
        $out = '';
        foreach (self::blocks($md) as $b) {
            $out .= match ($b['type']) {
                'heading'   => '<h' . min(4, $b['level'] + 1) . '>' . self::inlineHtml($b['text']) . '</h' . min(4, $b['level'] + 1) . '>',
                'paragraph' => '<p>' . self::inlineHtml($b['text']) . '</p>',
                'quote'     => '<blockquote>' . self::inlineHtml($b['text']) . '</blockquote>',
                'hr'        => '<hr>',
                'code'      => '<pre><code>' . htmlspecialchars($b['text'], ENT_QUOTES, 'UTF-8') . '</code></pre>',
                'list'      => '<' . ($b['ordered'] ? 'ol' : 'ul') . '>' . implode('', array_map(static fn ($it) => '<li>' . self::inlineHtml($it['text']) . '</li>', $b['items'])) . '</' . ($b['ordered'] ? 'ol' : 'ul') . '>',
                'table'     => self::tableHtml($b['rows']),
                default     => '',
            };
        }

        return $out;
    }

    private static function tableHtml(array $rows): string
    {
        $head = array_shift($rows) ?? [];
        $html = '<table><thead><tr>' . implode('', array_map(static fn ($c) => '<th>' . self::inlineHtml($c) . '</th>', $head)) . '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $html .= '<tr>';
            foreach (array_keys($head) as $k) {
                $html .= '<td>' . self::inlineHtml($r[$k] ?? '') . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table>';
    }
}
