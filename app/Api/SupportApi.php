<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\RateLimiter;
use App\Libraries\Referrals;
use App\Libraries\Support;

/** Tiket bantuan (pelanggan & admin) dan referral pengguna. */
class SupportApi extends BaseApi
{
    private function own(): array
    {
        $user = $this->user();
        $t = $this->db->table('support_tickets')->where(['number' => $this->str('number', 30), 'user_id' => $user['id']])->get()->getRowArray();
        if (! $t) {
            throw new ApiException('Tiket tidak ditemukan.', 404);
        }

        return $t;
    }

    public function list(): array
    {
        $user = $this->user();
        $rows = $this->db->table('support_tickets')->where('user_id', $user['id'])->orderBy('last_reply_at', 'DESC')->limit(100)->get()->getResultArray();

        return ['tickets' => array_map([Support::class, 'summary'], $rows), 'categories' => Support::CATEGORIES];
    }

    public function get(): array
    {
        return ['ticket' => Support::view($this->own())];
    }

    public function create(): array
    {
        $user = $this->user();
        RateLimiter::limit('support_create', (string) $user['id'], 5, 3600);
        $t = Support::create($user, (int) ($user['current_workspace_id'] ?? 0) ?: null, $this->str('subject', 200), $this->str('category', 20) ?: 'general',
            $this->str('body', Support::MAX_BODY + 10), trim($this->str('invoice_number', 40)));

        return ['ok' => true, 'ticket' => Support::view($t)];
    }

    public function reply(): array
    {
        $user = $this->user();
        RateLimiter::limit('support_reply', (string) $user['id'], 30, 3600);
        $t = $this->own();
        if ($t['status'] === 'closed') {
            $t = Support::setStatus($t, 'open', (int) $user['id']);
        }

        return ['ok' => true, 'ticket' => Support::view(Support::reply($t, $user, $this->str('body', Support::MAX_BODY + 10), false))];
    }

    public function close(): array
    {
        $user = $this->user();

        return ['ok' => true, 'ticket' => Support::view(Support::setStatus($this->own(), 'closed', (int) $user['id']))];
    }

    /* ---------- admin */

    private function adminTicket(): array
    {
        $t = $this->db->table('support_tickets')->where('number', $this->str('number', 30))->get()->getRowArray();
        if (! $t) {
            throw new ApiException('Tiket tidak ditemukan.', 404);
        }

        return $t;
    }

    public function adminList(): array
    {
        $this->user();
        $status = $this->str('status', 12);
        $q = $this->db->table('support_tickets t')->select('t.*, u.email')->join('users u', 'u.id = t.user_id', 'left');
        if (in_array($status, ['open', 'answered', 'closed'], true)) {
            $q->where('t.status', $status);
        }
        $rows = $q->orderBy("FIELD(t.status, 'open', 'answered', 'closed')", '', false)->orderBy('t.last_reply_at', 'DESC')->limit(200)->get()->getResultArray();
        $counts = [];
        foreach ($this->db->table('support_tickets')->select('status, COUNT(*) n')->groupBy('status')->get()->getResultArray() as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }

        return ['tickets' => array_map(static fn ($r) => Support::summary($r) + ['customer' => $r['email']], $rows), 'counts' => $counts];
    }

    public function adminGet(): array
    {
        $this->user();

        return ['ticket' => Support::view($this->adminTicket(), true)];
    }

    public function adminReply(): array
    {
        $admin = $this->user();
        $t = Support::reply($this->adminTicket(), $admin, $this->str('body', Support::MAX_BODY + 10), true);
        if ($this->bool('close')) {
            $t = Support::setStatus($t, 'closed', (int) $admin['id']);
        }

        return ['ok' => true, 'ticket' => Support::view($t, true)];
    }

    public function adminStatus(): array
    {
        $admin = $this->user();

        return ['ok' => true, 'ticket' => Support::view(Support::setStatus($this->adminTicket(), $this->str('status', 12), (int) $admin['id']), true)];
    }

    /* ---------- referral */

    public function referral(): array
    {
        return Referrals::overview($this->user());
    }
}
