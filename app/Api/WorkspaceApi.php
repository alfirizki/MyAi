<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Entitlements;
use App\Libraries\Mailer;
use App\Libraries\Util;
use App\Libraries\Workspaces;
use Config\ChatAI;

/** Workspace / multi-tenant: daftar, buat, pindah, anggota, undangan, status paket. */
class WorkspaceApi extends BaseApi
{
    public static function plans(bool $includeInactive = false): array
    {
        $db = db_connect();
        $b = $db->table('plans')->orderBy('sort_order');
        if (! $includeInactive) {
            $b->where('active', 1);
        }
        $plans = $b->get()->getResultArray();
        foreach ($plans as &$p) {
            $p['price_minor'] = (int) $p['price_minor'];
            $p['features'] = $db->table('plan_features')->select('feature_key, enabled, quota_limit, quota_period')->where('plan_id', $p['id'])->orderBy('feature_key')->get()->getResultArray();
            foreach ($p['features'] as &$f) {
                $f['enabled'] = (int) $f['enabled'];
                $f['quota_limit'] = $f['quota_limit'] === null ? null : (int) $f['quota_limit'];
            }
            $p['active'] = (int) $p['active'];
            unset($p['id']);
        }

        return $plans;
    }

    public static function gateway(): array
    {
        $manual = \App\Libraries\ManualPayment::configured();
        $midtrans = ! $manual && \App\Libraries\Midtrans::configured();
        $generic = config(ChatAI::class)->paymentWebhookSecret !== '';

        return ['checkout_enabled' => $manual || $midtrans, 'payment_processing' => $manual || $midtrans || $generic, 'checkout_mode' => $manual ? 'manual' : ($midtrans ? 'midtrans' : null),
            'gateway_status' => $manual ? 'manual' : ($midtrans ? 'midtrans-' . (\App\Libraries\Settings::get('billing.midtrans_production') ? 'production' : 'sandbox') : ($generic ? 'webhook-only' : 'not-configured')),
            'yearly_discount_pct' => (int) \App\Libraries\Settings::get('billing.yearly_discount_pct')];
    }

    private function requireRole(array $ws, array $roles): void
    {
        if (! in_array($ws['role'], $roles, true)) {
            throw new ApiException('Anda tidak memiliki izin untuk tindakan ini di workspace.', 403);
        }
    }

    public function list(): array
    {
        $user = $this->user();
        $current = Workspaces::current($user);
        $rows = array_map(static fn ($w) => ['uuid' => $w['uuid'], 'slug' => $w['slug'], 'name' => $w['name'], 'role' => $w['role']], Workspaces::listFor((int) $user['id']));

        return ['current_uuid' => $current['uuid'], 'workspaces' => $rows];
    }

    public function create(): array
    {
        $user = $this->user();
        if ($this->db->table('workspace_members')->where(['user_id' => $user['id'], 'role' => 'owner'])->countAllResults() >= 10) {
            throw new ApiException('Maksimal 10 workspace milik sendiri.', 422);
        }
        $this->db->transStart();
        $ws = Workspaces::create((int) $user['id'], $this->str('name', 200));
        $this->db->table('users')->where('id', $user['id'])->update(['current_workspace_id' => $ws['id']]);
        $this->db->transComplete();
        Audit::log((int) $user['id'], 'workspace.create', 'workspace', $ws['id'], ['name' => $ws['name']]);

        return ['ok' => true, 'workspace' => ['uuid' => $ws['uuid'], 'name' => $ws['name'], 'role' => 'owner']];
    }

    public function switch(): array
    {
        $user = $this->user();
        $uuid = strtolower($this->str('workspace_uuid', 64));
        foreach (Workspaces::listFor((int) $user['id']) as $ws) {
            if ($ws['uuid'] === $uuid) {
                $this->db->table('users')->where('id', $user['id'])->update(['current_workspace_id' => $ws['id']]);

                return ['ok' => true, 'current_uuid' => $uuid];
            }
        }
        throw new ApiException('Workspace tidak ditemukan.', 404);
    }

    public function members(): array
    {
        $ws = $this->workspace();
        $members = $this->db->table('workspace_members m')->select('u.id, u.email, u.avatar, m.role, u.monthly_token_limit, m.created_at')
            ->join('users u', 'u.id = m.user_id')->where('m.workspace_id', $ws['id'])
            ->orderBy("FIELD(m.role,'owner','admin','member')", '', false)->orderBy('u.email')->get()->getResultArray();
        foreach ($members as &$m) {
            $m['id'] = (int) $m['id'];
            $m['avatar_url'] = \App\Libraries\Profile::avatarUrl($m);
            unset($m['avatar']);
            $m['monthly_token_limit'] = $m['monthly_token_limit'] === null ? null : (int) $m['monthly_token_limit'];
        }
        $invites = in_array($ws['role'], ['owner', 'admin'], true)
            ? $this->db->table('workspace_invites')->select('email, role, expires_at, created_at')->where(['workspace_id' => $ws['id'], 'accepted_at' => null])->where('expires_at >', Util::now())->get()->getResultArray()
            : [];

        return ['workspace' => ['uuid' => $ws['uuid'], 'name' => $ws['name'], 'role' => $ws['role']], 'members' => $members, 'invites' => $invites];
    }

    public function memberUpdate(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $this->requireRole($ws, ['owner', 'admin']);
        $targetId = (int) $this->int('user_id');
        $targetRole = Workspaces::role((int) $ws['id'], $targetId);
        if ($targetRole === null) {
            throw new ApiException('Anggota tidak ditemukan.', 404);
        }
        if ($ws['role'] === 'admin' && $targetRole === 'owner') {
            throw new ApiException('Admin workspace tidak dapat mengubah owner.', 403);
        }
        $where = ['workspace_id' => $ws['id'], 'user_id' => $targetId];
        if ($this->bool('remove')) {
            if ($targetRole === 'owner' && Workspaces::ownerCount((int) $ws['id']) <= 1) {
                throw new ApiException('Owner terakhir tidak dapat dikeluarkan.', 409);
            }
            $this->db->table('workspace_members')->where($where)->delete();
            $this->db->table('users')->where(['id' => $targetId, 'current_workspace_id' => $ws['id']])->update(['current_workspace_id' => null]);
            Audit::log((int) $user['id'], 'workspace.member_remove', 'user', $targetId, ['workspace_id' => (int) $ws['id']]);

            return ['ok' => true];
        }
        $role = $this->str('role', 10);
        if (! in_array($role, ['owner', 'admin', 'member'], true)) {
            throw new ApiException('Peran tidak valid.', 422);
        }
        if ($role === 'owner' && $ws['role'] !== 'owner') {
            throw new ApiException('Hanya owner yang dapat menunjuk owner baru.', 403);
        }
        if ($targetRole === 'owner' && $role !== 'owner' && Workspaces::ownerCount((int) $ws['id']) <= 1) {
            throw new ApiException('Workspace harus memiliki minimal satu owner.', 409);
        }
        $this->db->table('workspace_members')->where($where)->update(['role' => $role]);
        Audit::log((int) $user['id'], 'workspace.member_role', 'user', $targetId, ['workspace_id' => (int) $ws['id'], 'from' => $targetRole, 'to' => $role]);

        return ['ok' => true];
    }

    public function inviteCreate(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $this->requireRole($ws, ['owner', 'admin']);
        $email = Util::normalizeEmail($this->str('email', 190));
        if (! Util::validEmail($email)) {
            throw new ApiException('Email tidak valid.', 422);
        }
        $role = $this->str('role', 10) ?: 'member';
        if (! in_array($role, ['admin', 'member'], true)) {
            throw new ApiException('Peran undangan harus admin atau member.', 422);
        }
        $max = config(ChatAI::class)->inviteMaxTtl;
        $ttl = (int) $this->int('ttl_seconds', 86400);
        if ($ttl < 600 || $ttl > $max) {
            throw new ApiException('Masa berlaku undangan 10 menit–7 hari.', 422);
        }
        $existing = $this->db->table('workspace_members m')->join('users u', 'u.id = m.user_id')->where(['m.workspace_id' => $ws['id'], 'u.email' => $email])->countAllResults();
        if ($existing) {
            throw new ApiException('Pengguna sudah menjadi anggota.', 409);
        }
        $members = $this->db->table('workspace_members')->where('workspace_id', $ws['id'])->countAllResults();
        Entitlements::assert((int) $ws['id'], 'members', $members, 1, 'Anggota workspace');

        $token = Util::token(32);
        $this->db->table('workspace_invites')->where(['workspace_id' => $ws['id'], 'email' => $email, 'accepted_at' => null])->delete();
        $this->db->table('workspace_invites')->insert([
            'workspace_id' => $ws['id'], 'email' => $email, 'role' => $role, 'token_hash' => Util::hash($token),
            'expires_at' => Util::now($ttl), 'created_by' => $user['id'], 'created_at' => Util::now(),
        ]);
        Audit::log((int) $user['id'], 'workspace.invite_create', 'workspace', (int) $ws['id'], ['email' => $email, 'role' => $role]);
        $mailed = false;
        if (Mailer::configured()) {
            $mailed = \App\Libraries\EmailTemplates::send($email, 'workspace_invite', ['workspace' => $ws['name'], 'role' => $role, 'token' => $token, 'hours' => (string) round($ttl / 3600)]);
        }

        return ['ok' => true, 'invite' => ['token' => $token, 'email' => $email, 'role' => $role, 'expires_at' => time() + $ttl, 'emailed' => $mailed]];
    }

    public function inviteAccept(): array
    {
        $user = $this->user();
        $token = strtolower(trim($this->str('token', 100)));
        $invite = preg_match('/^[a-f0-9]{64}$/', $token)
            ? $this->db->table('workspace_invites')->where('token_hash', Util::hash($token))->where('accepted_at', null)->where('expires_at >', Util::now())->get()->getRowArray()
            : null;
        if (! $invite) {
            throw new ApiException('Undangan tidak valid atau sudah kedaluwarsa.', 410);
        }
        if (! hash_equals($invite['email'], strtolower($user['email']))) {
            throw new ApiException('Undangan ini ditujukan untuk email lain.', 403);
        }
        $this->db->transStart();
        if (! Workspaces::role((int) $invite['workspace_id'], (int) $user['id'])) {
            $this->db->table('workspace_members')->insert(['workspace_id' => $invite['workspace_id'], 'user_id' => $user['id'], 'role' => $invite['role'], 'created_at' => Util::now()]);
        }
        $this->db->table('workspace_invites')->where('id', $invite['id'])->update(['accepted_at' => Util::now()]);
        $this->db->table('users')->where('id', $user['id'])->update(['current_workspace_id' => $invite['workspace_id']]);
        $this->db->transComplete();
        Audit::log((int) $user['id'], 'workspace.invite_accept', 'workspace', (int) $invite['workspace_id']);

        return ['ok' => true];
    }

    public function billingStatus(): array
    {
        $ws = $this->workspace();
        $this->requireRole($ws, ['owner', 'admin']);
        $sub = Entitlements::subscription((int) $ws['id']);
        $subscription = $sub ? [
            'workspace' => $ws['name'], 'plan' => $sub['plan_name'], 'plan_code' => $sub['plan_code'], 'plan_name' => $sub['plan_name'],
            'status' => $sub['status'], 'starts_at' => $sub['starts_at'], 'current_period_end' => $sub['current_period_end'],
            'trial_ends_at' => $sub['trial_ends_at'], 'grace_ends_at' => $sub['grace_ends_at'], 'canceled_at' => $sub['canceled_at'],
        ] : null;
        $invoices = $this->db->table('invoices')->select('invoice_number, kind, tokens, discount_minor, amount_minor, currency, status, gateway, months, due_at, paid_at, created_at, proof_uploaded_at, review_note, IF(status = \'open\', checkout_url, NULL) AS checkout_url', false)
            ->where('workspace_id', $ws['id'])->orderBy('id', 'DESC')->limit(24)->get()->getResultArray();

        return self::gateway() + ['workspace' => ['uuid' => $ws['uuid'], 'name' => $ws['name']], 'subscription' => $subscription, 'plans' => self::plans(), 'invoices' => $invoices];
    }

    /** Profil penagihan untuk faktur/kwitansi (nama, NPWP, alamat, email). */
    public function billingProfile(): array
    {
        $ws = $this->workspace();
        $this->requireRole($ws, ['owner', 'admin']);

        return ['profile' => \App\Libraries\Tax::profile((int) $ws['id']), 'tax' => ['enabled' => \App\Libraries\Tax::enabled(), 'rate' => \App\Libraries\Tax::rate()]];
    }

    public function billingProfileSave(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $this->requireRole($ws, ['owner', 'admin']);
        $clean = static fn (string $v, int $max): string => mb_substr(trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F<>]/u', '', $v) ?? ''), 0, $max);
        $email = $clean($this->str('email', 190), 190);
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('Email penagihan tidak valid.', 422, ['field' => 'email']);
        }
        $data = [
            'billing_name' => $clean($this->str('name', 160), 160) ?: null,
            'billing_npwp' => \App\Libraries\Tax::normalizeNpwp($this->str('npwp', 40)) ?: null,
            'billing_address' => $clean($this->str('address', 500), 500) ?: null,
            'billing_email' => $email ?: null,
        ];
        $this->db->table('workspaces')->where('id', $ws['id'])->update($data);
        Audit::log((int) $user['id'], 'workspace.billing_profile', 'workspace', (int) $ws['id'], ['npwp' => $data['billing_npwp'] !== null]);

        return ['ok' => true, 'profile' => \App\Libraries\Tax::profile((int) $ws['id'])];
    }
}
