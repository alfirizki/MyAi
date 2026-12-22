<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\EmailTemplates;
use App\Libraries\Mailer;
use App\Libraries\Notify;
use App\Libraries\RateLimiter;
use App\Libraries\Roles;
use App\Libraries\Util;

/** Pengumuman, template email, dan beranda staf. */
class StaffApi extends BaseApi
{
    /** Ringkasan untuk staf (beranda dashboard sesuai peran). */
    public function home(): array
    {
        $u = $this->user();
        $pages = Roles::pages($u);
        $has = static fn (string $p) => $pages === null || in_array($p, $pages, true);
        $out = ['role' => $u['role'], 'role_label' => Roles::LABELS[$u['role']] ?? $u['role'], 'pages' => $pages];
        if ($has('tickets')) {
            $out['tickets_open'] = $this->db->table('support_tickets')->where('status', 'open')->countAllResults();
        }
        if ($has('payments')) {
            $out['payments_pending'] = $this->db->table('invoices')->where('status', 'open')->where('proof_stored IS NOT NULL', null, false)->countAllResults();
        }
        if ($has('content')) {
            $out['flags_open'] = $this->db->table('content_flags')->where('status', 'open')->countAllResults();
        }

        return $out;
    }

    // ---- Pengumuman ----

    public function announcementList(): array
    {
        $rows = $this->db->query('SELECT a.*, u.email AS author, (SELECT COUNT(*) FROM announcement_reads r WHERE r.announcement_id = a.id AND r.read_at IS NOT NULL) AS read_count
            FROM announcements a LEFT JOIN users u ON u.id = a.created_by ORDER BY a.id DESC LIMIT 200')->getResultArray();
        $now = Util::now();

        return ['announcements' => array_map(static fn ($a) => ['id' => (int) $a['id'], 'title' => $a['title'], 'body' => $a['body'], 'level' => $a['level'], 'audience' => $a['audience'],
            'link' => $a['link'], 'starts_at' => $a['starts_at'], 'ends_at' => $a['ends_at'], 'active' => (int) $a['active'] === 1, 'send_email' => (int) $a['send_email'] === 1,
            'email_sent' => (int) $a['email_sent'], 'email_done' => $a['email_done_at'] !== null, 'reads' => (int) $a['read_count'], 'author' => $a['author'], 'created_at' => $a['created_at'],
            'live' => (int) $a['active'] === 1 && (! $a['starts_at'] || $a['starts_at'] <= $now) && (! $a['ends_at'] || $a['ends_at'] > $now)], $rows),
            'levels' => Notify::LEVELS, 'audiences' => Notify::AUDIENCES, 'mail' => Mailer::configured()];
    }

    public function announcementSave(): array
    {
        $u = $this->user();
        $id = (int) $this->int('id', 0);
        $existing = $id ? $this->db->table('announcements')->where('id', $id)->get()->getRowArray() : null;
        if ($id && ! $existing) {
            throw new ApiException('Pengumuman tidak ditemukan.', 404);
        }
        $title = trim($this->str('title', 160));
        $body = trim($this->str('body', 4000));
        if (mb_strlen($title) < 3) {
            throw new ApiException('Judul minimal 3 karakter.', 422, ['field' => 'title']);
        }
        if ($body === '') {
            throw new ApiException('Isi pengumuman wajib diisi.', 422, ['field' => 'body']);
        }
        $level = $this->str('level', 10) ?: 'info';
        $audience = $this->str('audience', 10) ?: 'all';
        if (! in_array($level, Notify::LEVELS, true) || ! isset(Notify::AUDIENCES[$audience])) {
            throw new ApiException('Level atau audiens tidak valid.', 422);
        }
        $link = trim($this->str('link', 255));
        if ($link !== '' && ! preg_match('#^(https://|/)[^\s<>"\']*$#i', $link)) {
            throw new ApiException('Tautan wajib diawali https:// atau / (halaman di aplikasi ini).', 422, ['field' => 'link']);
        }
        $date = function (string $key): ?string {
            $v = trim($this->str($key, 25));
            if ($v === '') {
                return null;
            }
            $ts = strtotime(str_replace('T', ' ', $v) . (preg_match('/(Z|[+-]\d\d:?\d\d)$/', $v) ? '' : ' UTC'));
            if ($ts === false) {
                throw new ApiException('Format tanggal tidak valid.', 422, ['field' => $key]);
            }

            return gmdate('Y-m-d H:i:s', $ts);
        };
        $starts = $date('starts_at');
        $ends = $date('ends_at');
        if ($starts && $ends && $ends <= $starts) {
            throw new ApiException('Waktu selesai harus setelah waktu mulai.', 422, ['field' => 'ends_at']);
        }
        $data = ['title' => $title, 'body' => $body, 'level' => $level, 'audience' => $audience, 'link' => $link ?: null, 'starts_at' => $starts, 'ends_at' => $ends,
            'active' => ($this->bool('active') ?? true) ? 1 : 0, 'updated_at' => Util::now()];
        // Email hanya dapat diaktifkan sekali (tidak dikirim ulang ketika pengumuman disunting).
        if (($this->bool('send_email') ?? false) && (! $existing || (int) $existing['send_email'] === 0)) {
            $data['send_email'] = 1;
        }
        if ($existing) {
            $this->db->table('announcements')->where('id', $id)->update($data);
        } else {
            $this->db->table('announcements')->insert($data + ['created_by' => $u['id'], 'created_at' => Util::now()]);
            $id = (int) $this->db->insertID();
        }
        Audit::log((int) $u['id'], $existing ? 'announcement.update' : 'announcement.create', 'announcement', $id, ['title' => $title, 'audience' => $audience, 'email' => (bool) ($data['send_email'] ?? false)]);

        return ['ok' => true, 'id' => $id] + $this->announcementList();
    }

    public function announcementDelete(): array
    {
        $u = $this->user();
        $id = (int) $this->int('id', 0);
        $this->db->table('announcements')->where('id', $id)->delete();
        Audit::log((int) $u['id'], 'announcement.delete', 'announcement', $id);

        return ['ok' => true] + $this->announcementList();
    }

    // ---- Template email ----

    public function emailTemplates(): array
    {
        return ['templates' => EmailTemplates::all(), 'mail' => Mailer::status()];
    }

    public function emailTemplateSave(): array
    {
        $u = $this->user();
        $code = $this->str('code', 40);
        EmailTemplates::save($code, $this->str('subject', 300), $this->str('body', 12000), (int) $u['id']);
        Audit::log((int) $u['id'], 'email_template.save', 'email_template', null, ['code' => $code]);

        return ['ok' => true] + $this->emailTemplates();
    }

    public function emailTemplateReset(): array
    {
        $u = $this->user();
        $code = $this->str('code', 40);
        EmailTemplates::reset($code);
        Audit::log((int) $u['id'], 'email_template.reset', 'email_template', null, ['code' => $code]);

        return ['ok' => true] + $this->emailTemplates();
    }

    /** Pratinjau dengan contoh data; bila subject/body dikirim, pratinjau draf tanpa menyimpan. */
    public function emailTemplatePreview(): array
    {
        $code = $this->str('code', 40);
        if (! isset(EmailTemplates::DEFAULTS[$code])) {
            throw new ApiException('Template email tidak dikenal.', 404);
        }
        $subject = $this->str('subject', 300);
        $body = $this->str('body', 12000);
        $vars = EmailTemplates::sample($code);
        if ($subject !== '' || $body !== '') {
            [$s, $b] = EmailTemplates::renderDraft($code, $subject, $body, $vars);
        } else {
            [$s, $b] = EmailTemplates::render($code, $vars);
        }

        return ['subject' => $s, 'body' => $b];
    }

    public function emailTemplateTest(): array
    {
        $u = $this->user();
        RateLimiter::hit('test_email', (string) $u['id']);
        $code = $this->str('code', 40);
        if (! isset(EmailTemplates::DEFAULTS[$code])) {
            throw new ApiException('Template email tidak dikenal.', 404);
        }
        if (! Mailer::configured()) {
            throw new ApiException('Email belum dikonfigurasi (Pengaturan sistem → Email).', 422);
        }
        [$s, $b] = EmailTemplates::render($code, EmailTemplates::sample($code));
        $r = Mailer::send($u['email'], '[Uji] ' . $s, $b, true);
        if ($r !== true) {
            throw new ApiException(is_string($r) ? $r : 'Gagal mengirim email uji.', 502);
        }

        return ['ok' => true, 'to' => $u['email']];
    }
}
