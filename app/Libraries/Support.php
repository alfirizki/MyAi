<?php

namespace App\Libraries;

/**
 * Tiket bantuan pelanggan ↔ admin. Status: open (menunggu admin), answered (dijawab admin), closed.
 * Tiket baru / balasan pelanggan dikirim ke kanal alert admin; balasan admin dikirim ke email pelanggan.
 */
final class Support
{
    public const CATEGORIES = ['general' => 'Umum', 'billing' => 'Pembayaran / refund', 'technical' => 'Kendala teknis', 'api' => 'API & integrasi', 'account' => 'Akun & keamanan', 'abuse' => 'Laporan penyalahgunaan'];
    public const STATUS = ['open' => 'Menunggu balasan', 'answered' => 'Dijawab', 'closed' => 'Selesai'];
    public const MAX_BODY = 5000;

    public static function create(array $user, ?int $workspaceId, string $subject, string $category, string $body, ?string $invoiceNumber = null): array
    {
        $subject = trim(preg_replace('/\s+/', ' ', $subject));
        $body = trim($body);
        if (mb_strlen($subject) < 4 || mb_strlen($subject) > 160) {
            throw new ApiException('Judul tiket 4–160 karakter.', 422, ['field' => 'subject']);
        }
        if (! isset(self::CATEGORIES[$category])) {
            throw new ApiException('Kategori tiket tidak dikenal.', 422, ['field' => 'category']);
        }
        self::assertBody($body);
        $db = db_connect();
        $open = $db->table('support_tickets')->where(['user_id' => $user['id']])->whereIn('status', ['open', 'answered'])->countAllResults();
        if ($open >= 10) {
            throw new ApiException('Anda punya 10 tiket yang belum selesai. Tutup tiket lama atau balas tiket yang ada.', 429);
        }
        if ($invoiceNumber !== null && $invoiceNumber !== '') {
            $ok = $db->table('invoices i')->join('workspace_members m', 'm.workspace_id = i.workspace_id')
                ->where(['i.invoice_number' => $invoiceNumber, 'm.user_id' => $user['id']])->countAllResults();
            if (! $ok) {
                throw new ApiException('Nomor invoice tidak ditemukan di workspace Anda.', 422, ['field' => 'invoice_number']);
            }
        } else {
            $invoiceNumber = null;
        }
        $number = 'TKT-' . gmdate('ymd') . '-' . strtoupper(Util::token(3));
        $db->transStart();
        $db->table('support_tickets')->insert([
            'number' => $number, 'workspace_id' => $workspaceId, 'user_id' => $user['id'], 'subject' => $subject, 'category' => $category,
            'status' => 'open', 'invoice_number' => $invoiceNumber, 'last_reply_at' => Util::now(), 'last_reply_staff' => 0, 'created_at' => Util::now(), 'updated_at' => Util::now(),
        ]);
        $id = (int) $db->insertID();
        $db->table('support_messages')->insert(['ticket_id' => $id, 'user_id' => $user['id'], 'is_staff' => 0, 'body' => $body, 'created_at' => Util::now()]);
        $db->transComplete();
        Audit::log((int) $user['id'], 'support.create', 'ticket', $id, ['number' => $number, 'category' => $category]);
        Alerts::info('Tiket bantuan baru ' . $number . ' (' . self::CATEGORIES[$category] . '): ' . $subject);
        Notify::staff('tickets', 'ticket_new', 'Tiket baru ' . $number, $subject, '/dashboard/tiket');

        return self::find($id);
    }

    public static function reply(array $ticket, array $author, string $body, bool $staff): array
    {
        self::assertBody(trim($body));
        $db = db_connect();
        $db->table('support_messages')->insert(['ticket_id' => $ticket['id'], 'user_id' => $author['id'], 'is_staff' => $staff ? 1 : 0, 'body' => trim($body), 'created_at' => Util::now()]);
        $db->table('support_tickets')->where('id', $ticket['id'])->update([
            'status' => $staff ? 'answered' : 'open', 'last_reply_at' => Util::now(), 'last_reply_staff' => $staff ? 1 : 0, 'updated_at' => Util::now(),
        ]);
        if ($staff) {
            self::emailCustomer($ticket, ['number' => $ticket['number'], 'subject' => $ticket['subject'], 'reply' => trim($body), 'link' => rtrim(base_url(), '/') . '/?view=bantuan']);
            Notify::user((int) $ticket['user_id'], 'ticket_reply', 'Tiket ' . $ticket['number'] . ' dibalas', mb_substr(trim($body), 0, 200), '/?view=bantuan');
        } else {
            Alerts::info('Balasan pelanggan di tiket ' . $ticket['number'] . ': ' . $ticket['subject']);
            Notify::staff('tickets', 'ticket_customer_reply', 'Balasan di ' . $ticket['number'], $ticket['subject'], '/dashboard/tiket');
        }

        return self::find((int) $ticket['id']);
    }

    public static function setStatus(array $ticket, string $status, ?int $actorId): array
    {
        if (! isset(self::STATUS[$status])) {
            throw new ApiException('Status tiket tidak dikenal.', 422);
        }
        db_connect()->table('support_tickets')->where('id', $ticket['id'])->update(['status' => $status, 'updated_at' => Util::now()]);
        Audit::log($actorId, 'support.status', 'ticket', (int) $ticket['id'], ['status' => $status]);

        return self::find((int) $ticket['id']);
    }

    public static function find(int $id): ?array
    {
        return db_connect()->table('support_tickets')->where('id', $id)->get()->getRowArray() ?: null;
    }

    /** Detail tiket beserta pesan (nama staf disamarkan sebagai "Tim dukungan"). */
    public static function view(array $t, bool $forAdmin = false): array
    {
        $db = db_connect();
        $msgs = $db->table('support_messages s')->select('s.id, s.is_staff, s.body, s.created_at, u.email')->join('users u', 'u.id = s.user_id', 'left')
            ->where('s.ticket_id', $t['id'])->orderBy('s.id')->get()->getResultArray();
        $owner = $forAdmin ? ($db->table('users')->select('email')->where('id', $t['user_id'])->get()->getRow()->email ?? null) : null;

        return self::summary($t) + ['customer' => $owner, 'messages' => array_map(static fn ($m) => [
            'id' => (int) $m['id'], 'staff' => (bool) $m['is_staff'], 'body' => $m['body'], 'created_at' => $m['created_at'],
            'author' => $m['is_staff'] ? ($forAdmin ? ($m['email'] ?? 'Admin') : 'Tim dukungan') : ($forAdmin ? ($m['email'] ?? 'Pelanggan') : 'Anda'),
        ], $msgs)];
    }

    public static function summary(array $t): array
    {
        return ['number' => $t['number'], 'subject' => $t['subject'], 'category' => $t['category'], 'category_label' => self::CATEGORIES[$t['category']] ?? $t['category'],
            'status' => $t['status'], 'status_label' => self::STATUS[$t['status']] ?? $t['status'], 'invoice_number' => $t['invoice_number'],
            'created_at' => $t['created_at'], 'last_reply_at' => $t['last_reply_at'], 'last_reply_staff' => (bool) $t['last_reply_staff']];
    }

    private static function assertBody(string $body): void
    {
        if (mb_strlen($body) < 2 || mb_strlen($body) > self::MAX_BODY) {
            throw new ApiException('Isi pesan 2–' . self::MAX_BODY . ' karakter.', 422, ['field' => 'body']);
        }
    }

    private static function emailCustomer(array $ticket, array $vars): void
    {
        if (! Mailer::configured()) {
            return;
        }
        $email = db_connect()->table('users')->select('email')->where('id', $ticket['user_id'])->get()->getRow()->email ?? null;
        if ($email) {
            EmailTemplates::send($email, 'ticket_reply', $vars);
        }
    }
}
