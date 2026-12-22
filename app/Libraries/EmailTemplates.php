<?php

namespace App\Libraries;

/**
 * Template email yang bisa diubah admin (Dashboard → Template email).
 * Variabel ditulis {{nama}}; {{app_name}} dan {{app_url}} selalu tersedia. Semua email dibungkus template "layout"
 * ({{content}} = isi email) sehingga tanda tangan/footer cukup diatur sekali. Email dikirim sebagai teks biasa.
 */
final class EmailTemplates
{
    /** code => [label, subjek bawaan, isi bawaan, variabel yang tersedia] */
    public const DEFAULTS = [
        'layout' => ['Bingkai semua email', '{{subject}}', "{{content}}\n\n--\n{{app_name}}\n{{app_url}}", ['content', 'subject']],
        'verify_email' => ['Verifikasi email', 'Verifikasi email {{app_name}}', "Halo,\n\nKonfirmasi alamat email Anda dengan membuka tautan berikut (berlaku 24 jam):\n{{link}}\n\nAbaikan email ini jika Anda tidak mendaftar.", ['email', 'link']],
        'password_reset' => ['Reset kata sandi', 'Reset kata sandi {{app_name}}', "Kami menerima permintaan reset kata sandi untuk {{email}}.\n\nBuka tautan berikut (berlaku 1 jam, sekali pakai):\n{{link}}\n\nAbaikan email ini jika Anda tidak memintanya.", ['email', 'link']],
        'password_changed' => ['Kata sandi diubah', 'Kata sandi Anda diubah', "Kata sandi akun {{app_name}} ({{email}}) baru saja diubah. Sesi di perangkat lain telah dikeluarkan.\n\nJika ini bukan Anda, segera reset kata sandi dan hubungi admin.", ['email']],
        'workspace_invite' => ['Undangan workspace', 'Undangan workspace {{workspace}}', "Anda diundang ke workspace \"{{workspace}}\" sebagai {{role}}.\n\nMasuk atau daftar dengan email ini, buka Akun → Workspace, lalu tempel token berikut:\n\n{{token}}\n\nToken berlaku {{hours}} jam.", ['workspace', 'role', 'token', 'hours']],
        'payment_received' => ['Pembayaran diterima', 'Pembayaran diterima — {{invoice}}', "Terima kasih! Pembayaran invoice {{invoice}} sebesar {{amount}} telah kami terima.\n\n{{detail}}", ['invoice', 'amount', 'detail']],
        'payment_rejected' => ['Bukti bayar ditolak', 'Bukti bayar perlu diperbaiki — {{invoice}}', "Bukti bayar untuk invoice {{invoice}} belum dapat kami verifikasi.\n\nAlasan: {{reason}}\n\nSilakan unggah ulang bukti yang benar dari halaman Workspace → Tagihan.", ['invoice', 'reason']],
        'ticket_reply' => ['Balasan tiket bantuan', '[{{number}}] {{subject}}', "Tim dukungan membalas tiket Anda:\n\n{{reply}}\n\nBalas atau lihat tiket di: {{link}}", ['number', 'subject', 'reply', 'link']],
        'announcement' => ['Pengumuman', '{{title}}', "{{body}}\n\nSelengkapnya: {{link}}", ['title', 'body', 'link']],
    ];

    public static function all(): array
    {
        $saved = [];
        foreach (db_connect()->table('email_templates')->get()->getResultArray() as $r) {
            $saved[$r['code']] = $r;
        }
        $out = [];
        foreach (self::DEFAULTS as $code => [$label, $subject, $body, $vars]) {
            $row = $saved[$code] ?? null;
            $out[] = ['code' => $code, 'label' => $label, 'subject' => $row['subject'] ?? $subject, 'body' => $row['body'] ?? $body,
                'vars' => array_merge($vars, ['app_name', 'app_url']), 'customized' => $row !== null, 'updated_at' => $row['updated_at'] ?? null,
                'default_subject' => $subject, 'default_body' => $body];
        }

        return $out;
    }

    /** @return array{0:string, 1:string} subjek & isi akhir (sudah dibungkus layout) */
    public static function render(string $code, array $vars): array
    {
        if (! isset(self::DEFAULTS[$code])) {
            throw new \InvalidArgumentException('Template email tidak dikenal: ' . $code);
        }
        [$subject, $body] = self::template($code);

        return self::renderDraft($code, $subject, $body, $vars);
    }

    /** Render subjek & isi tertentu (pratinjau draf sebelum disimpan). @return array{0:string, 1:string} */
    public static function renderDraft(string $code, string $subject, string $body, array $vars): array
    {
        $vars += ['app_name' => Util::appName(), 'app_url' => rtrim(base_url(), '/')];
        $subject = trim(preg_replace('/[\r\n]+/', ' ', self::fill($subject, $vars)) ?? '');
        $content = self::fill($body, $vars);
        if ($code !== 'layout') {
            [, $layout] = self::template('layout');
            $content = self::fill($layout, ['content' => $content, 'subject' => $subject] + $vars);
        }

        return [mb_substr($subject, 0, 200) ?: Util::appName(), rtrim($content) . "\n"];
    }

    public static function send(string $to, string $code, array $vars): bool
    {
        if (! Mailer::configured()) {
            return false;
        }
        try {
            [$subject, $body] = self::render($code, $vars);

            return Mailer::send($to, $subject, $body) === true;
        } catch (\Throwable $e) {
            log_message('warning', '[email] {code} gagal: {e}', ['code' => $code, 'e' => $e->getMessage()]);

            return false;
        }
    }

    public static function save(string $code, string $subject, string $body, int $adminId): void
    {
        if (! isset(self::DEFAULTS[$code])) {
            throw new ApiException('Template email tidak dikenal.', 404);
        }
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');
        if ($subject === '' || mb_strlen($subject) > 200) {
            throw new ApiException('Subjek wajib 1–200 karakter.', 422, ['field' => 'subject']);
        }
        if (trim($body) === '' || mb_strlen($body) > 10000) {
            throw new ApiException('Isi email wajib 1–10.000 karakter.', 422, ['field' => 'body']);
        }
        if ($code === 'layout' && ! str_contains($body, '{{content}}')) {
            throw new ApiException('Bingkai email wajib memuat {{content}} (tempat isi email).', 422, ['field' => 'body']);
        }
        // Tautan/token wajib tetap ada agar email fungsional tidak rusak.
        foreach (['verify_email' => 'link', 'password_reset' => 'link', 'workspace_invite' => 'token'] as $c => $v) {
            if ($code === $c && ! str_contains($body, '{{' . $v . '}}')) {
                throw new ApiException('Template ini wajib memuat {{' . $v . '}}.', 422, ['field' => 'body']);
            }
        }
        $db = db_connect();
        $row = ['subject' => $subject, 'body' => str_replace("\r\n", "\n", $body), 'updated_by' => $adminId, 'updated_at' => Util::now()];
        if ($db->table('email_templates')->where('code', $code)->countAllResults()) {
            $db->table('email_templates')->where('code', $code)->update($row);
        } else {
            $db->table('email_templates')->insert($row + ['code' => $code]);
        }
    }

    public static function reset(string $code): void
    {
        db_connect()->table('email_templates')->where('code', $code)->delete();
    }

    /** Contoh nilai untuk pratinjau. */
    public static function sample(string $code): array
    {
        $base = rtrim(base_url(), '/');

        return ['email' => 'pelanggan@contoh.id', 'link' => $base . '/#reset=contoh-token', 'workspace' => 'Tim Pemasaran', 'role' => 'member', 'token' => 'a1b2c3d4e5f6',
            'hours' => '24', 'invoice' => 'INV-2026-0001', 'amount' => 'Rp 150.000', 'detail' => 'Paket Pro aktif hingga 31 Januari 2027.', 'reason' => 'Nominal tidak sesuai.',
            'number' => 'TKT-1042', 'subject' => 'Tidak bisa mengunggah PDF', 'reply' => 'Halo, masalahnya sudah kami perbaiki. Silakan coba lagi.',
            'title' => 'Pemeliharaan terjadwal', 'body' => 'Layanan akan dipelihara pada Minggu pukul 01.00–02.00 WIB.', 'content' => 'Isi email…'];
    }

    /** @return array{0:string, 1:string} */
    private static function template(string $code): array
    {
        static $cache = [];
        if (! isset($cache[$code]) || ENVIRONMENT === 'testing') {
            $row = db_connect()->table('email_templates')->where('code', $code)->get()->getRowArray();
            $cache[$code] = $row ? [$row['subject'], $row['body']] : [self::DEFAULTS[$code][1], self::DEFAULTS[$code][2]];
        }

        return $cache[$code];
    }

    private static function fill(string $text, array $vars): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', static fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : '', $text);
    }
}
