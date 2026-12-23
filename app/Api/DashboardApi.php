<?php

namespace App\Api;

use App\Libraries\ApiKeys;
use App\Libraries\Credit;
use App\Libraries\Entitlements;
use App\Libraries\Quota;
use App\Libraries\TokenWallet;
use App\Libraries\Util;

/** Dasbor ringkas untuk member: paket, kuota, pemakaian, tagihan, dan API di workspace aktif. */
class DashboardApi extends BaseApi
{
    public const DAYS = 30;

    public function member(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $wsId = (int) $ws['id'];
        $uid = (int) $user['id'];
        $canBuy = in_array($ws['role'], ['owner', 'admin'], true);
        $period = \App\Libraries\Period::workspace($wsId);
        [, $start, $end] = $period;

        $sub = Entitlements::subscription($wsId);
        $active = $sub && ! in_array($sub['status'], ['canceled', 'expired'], true);
        $periodEnd = $active ? ($sub['grace_ends_at'] && in_array($sub['status'], ['grace', 'past_due'], true) ? $sub['grace_ends_at'] : $sub['current_period_end']) : null;

        // Pemakaian fitur berkuota bulan ini (cara hitung sama dengan penegakan paket).
        $att = $this->db->table('attachments a')->select('COUNT(*) AS n, COALESCE(SUM(a.size),0) AS bytes, COALESCE(SUM(a.ocr_used),0) AS ocr')
            ->join('workspace_members m', 'm.user_id = a.user_id AND m.workspace_id = ' . $wsId)
            ->where('a.created_at >=', $start)->where('a.created_at <', $end)->get()->getRowArray();
        $docs = $this->db->table('generated_documents d')->join('workspace_members w', 'w.user_id = d.user_id AND w.workspace_id = ' . $wsId)
            ->where('d.created_at >=', $start)->where('d.created_at <', $end)->countAllResults();
        $skillUse = [];
        foreach ($this->db->table('skills')->select('code, plan_feature')->where('plan_feature IS NOT NULL')->get()->getResultArray() as $s) {
            $skillUse[$s['plan_feature']] = ($skillUse[$s['plan_feature']] ?? 0) + \App\Libraries\Skills::usedThisMonth($wsId, $s['code']);
        }
        $members = $this->db->table('workspace_members')->where('workspace_id', $wsId)->countAllResults();
        $used = [
            'attachments' => (int) $att['n'], 'attachment_bytes' => (int) $att['bytes'], 'ocr' => (int) $att['ocr'],
            'generated_documents' => $docs, 'image_generation' => $skillUse['image_generation'] ?? 0, 'web_research' => $skillUse['web_research'] ?? 0,
            'api_access' => ApiKeys::workspaceRequestsThisMonth($wsId), 'members' => $members,
        ];
        $features = [];
        foreach ($used as $key => $n) {
            $f = Entitlements::feature($wsId, $key);
            $features[] = ['key' => $key, 'enabled' => $f['enabled'], 'limit' => $f['limit'], 'used' => $n];
        }

        // Grafik pemakaian token harian per tanggal WIB (GMT+7, tanpa DST), 30 hari terakhir: seluruh workspace vs milik sendiri.
        $from = gmdate('Y-m-d', time() + 7 * 3600 - (self::DAYS - 1) * 86400);
        $rows = $this->db->table('token_usage')
            ->select("DATE(created_at + INTERVAL 7 HOUR) AS d, COALESCE(SUM(total_tokens),0) AS t, COALESCE(SUM(CASE WHEN user_id = {$uid} THEN total_tokens END),0) AS mine, COUNT(*) AS n", false)
            ->where('workspace_id', $wsId)->where('status', 'available')->where('created_at >=', gmdate('Y-m-d H:i:s', strtotime($from . ' 00:00:00 UTC') - 7 * 3600))
            ->groupBy('d')->get()->getResultArray();
        $byDay = array_column($rows, null, 'd');
        $daily = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = gmdate('Y-m-d', strtotime($from . ' UTC +' . $i . ' day'));
            $daily[] = ['date' => $d, 'tokens' => (int) ($byDay[$d]['t'] ?? 0), 'mine' => (int) ($byDay[$d]['mine'] ?? 0), 'requests' => (int) ($byDay[$d]['n'] ?? 0)];
        }

        $mine = $this->db->table('token_usage')->select("COUNT(*) AS n, COALESCE(SUM(CASE WHEN status='available' THEN total_tokens END),0) AS t", false)
            ->where(['user_id' => $uid, 'workspace_id' => $wsId])->where('created_at >=', $start)->where('created_at <', $end)->get()->getRowArray();
        $msgs = $this->db->table('messages m')->join('conversations c', 'c.id = m.conversation_id')
            ->where(['c.user_id' => $uid, 'c.workspace_id' => $wsId, 'm.role' => 'user'])->where('m.created_at >=', $start)->where('m.created_at <', $end)->countAllResults();
        $convCount = $this->db->table('conversations')->where(['user_id' => $uid, 'workspace_id' => $wsId])->countAllResults();
        $recent = $this->db->table('conversations')->select('uuid, title, pinned, updated_at')
            ->where(['user_id' => $uid, 'workspace_id' => $wsId, 'archived' => 0])->orderBy('updated_at', 'DESC')->limit(5)->get()->getResultArray();

        $invoices = [];
        $openInvoices = 0;
        if ($canBuy) {
            $invoices = $this->db->table('invoices i')->select('i.invoice_number, i.kind, i.tokens, i.amount_minor, i.discount_minor, i.currency, i.status, i.gateway, i.months, i.due_at, i.paid_at, i.created_at, i.proof_uploaded_at, p.name AS plan, tp.name AS pack')
                ->join('plans p', 'p.id = i.plan_id', 'left')->join('token_packs tp', 'tp.id = i.token_pack_id', 'left')
                ->where('i.workspace_id', $wsId)->orderBy('i.id', 'DESC')->limit(5)->get()->getResultArray();
            foreach ($invoices as &$inv) {
                $inv['amount_minor'] = (int) $inv['amount_minor'];
                $inv['discount_minor'] = (int) $inv['discount_minor'];
            }
            unset($inv);
            $openInvoices = $this->db->table('invoices')->where(['workspace_id' => $wsId, 'status' => 'open'])->where('proof_uploaded_at IS NULL')
                ->where('due_at >', Util::now())->countAllResults();
        }

        $apiPlan = Entitlements::feature($wsId, 'api_access');

        return [
            'user'         => ['email' => $user['email'], 'role' => $user['role'], 'joined_at' => $user['created_at'] ?? null],
            'workspace'    => ['uuid' => $ws['uuid'], 'name' => $ws['name'], 'role' => $ws['role'], 'can_buy' => $canBuy, 'members' => $members],
            'subscription' => [
                'plan_code' => $active ? $sub['plan_code'] : 'free', 'plan_name' => $active ? $sub['plan_name'] : 'Free',
                'status' => $sub['status'] ?? 'active', 'period_end' => $periodEnd,
                'days_left' => $periodEnd ? (int) floor((strtotime($periodEnd . ' UTC') - time()) / 86400) : null,
            ],
            'plan_tokens'  => TokenWallet::plan($wsId),
            'wallet'       => ['balance' => TokenWallet::balance($wsId), 'next_expiry' => TokenWallet::nextExpiry($wsId)],
            'personal'     => Quota::status($user),
            'me'           => ['tokens' => (int) $mine['t'], 'requests' => (int) $mine['n'], 'messages' => $msgs, 'conversations' => $convCount],
            'features'     => $features,
            'daily'        => $daily,
            'recent'       => $recent,
            'invoices'     => $invoices,
            'open_invoices' => $openInvoices,
            'api'          => [
                'enabled' => ApiKeys::enabled() && $apiPlan['enabled'], 'service' => ApiKeys::enabled(),
                'keys' => $this->db->table('api_keys')->where(['user_id' => $uid, 'workspace_id' => $wsId])->where('revoked_at IS NULL')
                    ->groupStart()->where('expires_at IS NULL')->orWhere('expires_at >', Util::now())->groupEnd()->countAllResults(),
                'requests' => $used['api_access'], 'limit' => $apiPlan['limit'],
                'credit' => Credit::mode() === 'credit' ? ['balance_micros' => Credit::balance($wsId)] : null,
            ],
            'month'        => \App\Libraries\Util::localMonth(),
            'period'       => ['kind' => $period['kind'], 'started' => $period['started'], 'start' => $period['start'], 'end' => $period['end'], 'timezone' => 'WIB'],
        ];
    }
}
