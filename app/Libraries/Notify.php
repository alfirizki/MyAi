<?php

namespace App\Libraries;

/**
 * Pusat notifikasi dalam aplikasi + pengumuman admin.
 * - notifications: pesan pribadi per pengguna (tiket dibalas, pembayaran diterima, penyimpanan penuh, dll.).
 * - announcements: pesan siaran admin untuk audiens (semua / paket gratis / berbayar / staf), tampil sebagai banner
 *   dan di daftar notifikasi; opsional dikirim lewat email bertahap oleh cron (chatai:reconcile).
 */
final class Notify
{
    public const LEVELS = ['info', 'success', 'warning', 'danger'];
    public const AUDIENCES = ['all' => 'Semua pengguna', 'free' => 'Paket gratis', 'paid' => 'Paket berbayar', 'staff' => 'Admin & staf'];
    private const KEEP_DAYS = 120;

    public static function user(int $userId, string $type, string $title, ?string $body = null, ?string $link = null): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            db_connect()->table('notifications')->insert(['user_id' => $userId, 'type' => mb_substr($type, 0, 40), 'title' => mb_substr($title, 0, 160),
                'body' => $body !== null ? mb_substr($body, 0, 500) : null, 'link' => $link !== null ? mb_substr($link, 0, 255) : null, 'created_at' => Util::now()]);
        } catch (\Throwable $e) {
            log_message('warning', '[notify] gagal: {e}', ['e' => $e->getMessage()]);
        }
    }

    /** Kirim ke semua admin & staf yang membuka halaman dashboard tertentu. */
    public static function staff(string $page, string $type, string $title, ?string $body = null, ?string $link = null): void
    {
        foreach (Roles::usersWithPage($page) as $id) {
            self::user($id, $type, $title, $body, $link);
        }
    }

    /** Apakah pengguna termasuk audiens pengumuman. */
    public static function audienceMatch(array $ann, array $user): bool
    {
        return match ($ann['audience']) {
            'staff' => Roles::isStaff($user),
            'free', 'paid' => (self::isPaid($user)) === ($ann['audience'] === 'paid'),
            default => true,
        };
    }

    public static function isPaid(array $user): bool
    {
        $ws = (int) ($user['current_workspace_id'] ?? 0);
        if (! $ws) {
            return false;
        }
        $row = db_connect()->table('subscriptions s')->select('s.status, p.price_minor, p.code')->join('plans p', 'p.id = s.plan_id')->where('s.workspace_id', $ws)->get()->getRowArray();

        return $row && in_array($row['status'], ['active', 'trialing', 'grace'], true) && ($row['code'] !== 'free');
    }

    /** Pengumuman yang sedang berlaku untuk pengguna. */
    public static function announcements(array $user, bool $includeDismissed = false): array
    {
        $now = Util::now();
        $rows = db_connect()->table('announcements a')
            ->select('a.id, a.title, a.body, a.level, a.audience, a.link, a.starts_at, a.ends_at, a.created_at, r.read_at, r.dismissed_at')
            ->join('announcement_reads r', 'r.announcement_id = a.id AND r.user_id = ' . (int) $user['id'], 'left')
            ->where('a.active', 1)
            ->groupStart()->where('a.starts_at IS NULL', null, false)->orWhere('a.starts_at <=', $now)->groupEnd()
            ->groupStart()->where('a.ends_at IS NULL', null, false)->orWhere('a.ends_at >', $now)->groupEnd()
            ->orderBy('a.id', 'DESC')->limit(20)->get()->getResultArray();
        $rows = array_values(array_filter($rows, fn ($a) => self::audienceMatch($a, $user) && ($includeDismissed || $a['dismissed_at'] === null)));

        return array_map(static fn ($a) => ['id' => (int) $a['id'], 'title' => $a['title'], 'body' => $a['body'], 'level' => $a['level'], 'link' => $a['link'],
            'created_at' => $a['starts_at'] ?: $a['created_at'], 'read' => $a['read_at'] !== null, 'dismissed' => $a['dismissed_at'] !== null], $rows);
    }

    /** Notifikasi pribadi + pengumuman, terbaru dulu. */
    public static function feed(array $user, int $limit = 30): array
    {
        $items = [];
        foreach (db_connect()->table('notifications')->where('user_id', $user['id'])->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray() as $n) {
            $items[] = ['key' => 'n' . $n['id'], 'kind' => 'notification', 'id' => (int) $n['id'], 'type' => $n['type'], 'title' => $n['title'], 'body' => $n['body'],
                'link' => $n['link'], 'level' => 'info', 'read' => $n['read_at'] !== null, 'created_at' => $n['created_at']];
        }
        foreach (self::announcements($user, true) as $a) {
            $items[] = ['key' => 'a' . $a['id'], 'kind' => 'announcement', 'id' => $a['id'], 'type' => 'announcement', 'title' => $a['title'], 'body' => $a['body'],
                'link' => $a['link'], 'level' => $a['level'], 'read' => $a['read'], 'created_at' => $a['created_at']];
        }
        usort($items, static fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return array_slice($items, 0, $limit);
    }

    public static function unread(array $user): int
    {
        $n = db_connect()->table('notifications')->where('user_id', $user['id'])->where('read_at', null)->countAllResults();

        return $n + count(array_filter(self::announcements($user, true), static fn ($a) => ! $a['read']));
    }

    /** Tandai dibaca: item tertentu (key "n12" / "a3") atau semuanya. */
    public static function markRead(array $user, array $keys = [], bool $all = false): void
    {
        $db = db_connect();
        $uid = (int) $user['id'];
        $notifIds = [];
        $annIds = [];
        if ($all) {
            $db->table('notifications')->where('user_id', $uid)->where('read_at', null)->update(['read_at' => Util::now()]);
            $annIds = array_column(self::announcements($user, true), 'id');
        } else {
            foreach ($keys as $k) {
                if (preg_match('/^n(\d+)$/', (string) $k, $m)) {
                    $notifIds[] = (int) $m[1];
                } elseif (preg_match('/^a(\d+)$/', (string) $k, $m)) {
                    $annIds[] = (int) $m[1];
                }
            }
            if ($notifIds) {
                $db->table('notifications')->where('user_id', $uid)->whereIn('id', $notifIds)->where('read_at', null)->update(['read_at' => Util::now()]);
            }
        }
        foreach (array_unique($annIds) as $aid) {
            self::touchAnnouncement($uid, (int) $aid, 'read_at');
        }
    }

    public static function dismiss(array $user, int $announcementId): void
    {
        self::touchAnnouncement((int) $user['id'], $announcementId, 'dismissed_at');
        self::touchAnnouncement((int) $user['id'], $announcementId, 'read_at');
    }

    private static function touchAnnouncement(int $uid, int $aid, string $col): void
    {
        $db = db_connect();
        if (! $db->table('announcements')->where('id', $aid)->countAllResults()) {
            return;
        }
        $db->query('INSERT INTO announcement_reads (user_id, announcement_id, ' . $col . ') VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE ' . $col . ' = COALESCE(' . $col . ', VALUES(' . $col . '))',
            [$uid, $aid, Util::now()]);
    }

    /**
     * Kirim email pengumuman bertahap (dipanggil cron tiap menit). Kursor id pengguna memastikan tidak ada yang terkirim dua kali.
     * @return array{sent:int, done:int}
     */
    public static function emailBatch(int $batch = 80): array
    {
        $db = db_connect();
        $out = ['sent' => 0, 'done' => 0];
        if (! Mailer::configured()) {
            return $out;
        }
        $anns = $db->table('announcements')->where(['active' => 1, 'send_email' => 1, 'email_done_at' => null])
            ->groupStart()->where('starts_at IS NULL', null, false)->orWhere('starts_at <=', Util::now())->groupEnd()->orderBy('id')->limit(3)->get()->getResultArray();
        foreach ($anns as $a) {
            $users = $db->table('users')->select('id, email, role, current_workspace_id')->where('active', 1)->where('id >', (int) $a['email_cursor'])->orderBy('id')->limit($batch)->get()->getResultArray();
            $cursor = (int) $a['email_cursor'];
            $sent = 0;
            foreach ($users as $u) {
                $cursor = (int) $u['id'];
                if (! self::audienceMatch($a, $u)) {
                    continue;
                }
                $link = $a['link'] ? (str_starts_with($a['link'], 'http') ? $a['link'] : rtrim(base_url(), '/') . $a['link']) : rtrim(base_url(), '/');
                if (EmailTemplates::send($u['email'], 'announcement', ['title' => $a['title'], 'body' => $a['body'], 'link' => $link])) {
                    $sent++;
                }
            }
            $data = ['email_cursor' => $cursor, 'email_sent' => (int) $a['email_sent'] + $sent];
            if (count($users) < $batch) {
                $data['email_done_at'] = Util::now();
                $out['done']++;
            }
            $db->table('announcements')->where('id', $a['id'])->update($data);
            $out['sent'] += $sent;
        }

        return $out;
    }

    public static function prune(): int
    {
        $db = db_connect();
        $db->table('notifications')->where('created_at <', Util::now(-self::KEEP_DAYS * 86400))->delete();

        return $db->affectedRows();
    }
}
