<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\ApiKeys;
use App\Libraries\Audit;
use App\Libraries\Credit;
use App\Libraries\Entitlements;
use App\Libraries\Settings;
use App\Libraries\Util;

/** Kelola API key layanan /v1 (pengguna: miliknya sendiri; admin: semua). */
final class ApiKeyApi extends BaseApi
{
    public function list(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $rows = $this->db->table('api_keys k')->select('k.*, w.name AS workspace_name, w.uuid AS workspace_uuid')
            ->join('workspaces w', 'w.id = k.workspace_id')->where('k.user_id', $user['id'])
            ->orderBy('k.revoked_at IS NULL', 'DESC', false)->orderBy('k.id', 'DESC')->limit(100)->get()->getResultArray();
        $usage = ApiKeys::usageByKey(array_map('intval', array_column($rows, 'id')));
        $plan = Entitlements::feature((int) $ws['id'], 'api_access');
        $ledger = $this->db->table('credit_ledger')->select('amount_micros, balance_after, kind, note, created_at')->where('workspace_id', $ws['id'])
            ->orderBy('id', 'DESC')->limit(30)->get()->getResultArray();
        $pending = $this->db->table('invoices')->select('invoice_number, amount_minor, status, gateway, checkout_url, proof_uploaded_at, created_at, due_at')
            ->where(['workspace_id' => $ws['id'], 'kind' => 'topup', 'status' => 'open'])->orderBy('id', 'DESC')->limit(5)->get()->getResultArray();

        return [
            'billing'   => [
                'mode' => Credit::mode(), 'balance_micros' => Credit::balance((int) $ws['id']), 'month' => Credit::monthSummary((int) $ws['id']),
                'can_topup' => in_array($ws['role'], ['owner', 'admin'], true), 'topup_min' => (int) Settings::get('api.topup_min'), 'topup_max' => (int) Settings::get('api.topup_max'),
                'ledger' => array_map(static fn ($l) => ['amount_micros' => (int) $l['amount_micros'], 'balance_after' => (int) $l['balance_after'], 'kind' => $l['kind'], 'note' => $l['note'], 'created_at' => $l['created_at']], $ledger),
                'pending_topups' => array_map(static fn ($i) => $i + ['amount_minor' => (int) $i['amount_minor']], $pending),
            ],
            'keys'      => array_map(static fn ($k) => ApiKeys::publicView($k, $usage[(int) $k['id']] ?? []), $rows),
            'enabled'   => ApiKeys::enabled(),
            'base_url'  => rtrim(base_url('v1'), '/'),
            'plan'      => ['enabled' => $plan['enabled'], 'limit' => $plan['limit'], 'used' => ApiKeys::workspaceRequestsThisMonth((int) $ws['id'])],
            'workspace' => ['uuid' => $ws['uuid'], 'name' => $ws['name']],
            'limits'    => ['rpm' => (int) Settings::get('api.rpm'), 'concurrency' => (int) Settings::get('api.concurrency'),
                'max_keys' => (int) Settings::get('api.max_keys'), 'max_output_tokens' => (int) Settings::get('api.max_output_tokens')],
            'models'    => array_map(static fn ($m) => ['id' => (int) $m['id'], 'name' => $m['name'], 'vision' => (bool) $m['vision_enabled'], 'is_default' => (bool) $m['is_default']] + Credit::priceView($m), ApiKeys::allModels()),
        ];
    }

    public function create(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $opts = [];
        $days = (int) $this->int('expires_days', 0);
        if (! in_array($days, [0, 7, 30, 90, 180, 365], true)) {
            throw new ApiException('Masa berlaku tidak valid.', 422);
        }
        if ($days) {
            $opts['expires_at'] = Util::now($days * 86400);
        }
        $rpm = (int) $this->int('rpm_limit', 0);
        $globalRpm = max(1, (int) Settings::get('api.rpm'));
        if ($rpm < 0 || $rpm > $globalRpm) {
            throw new ApiException('Batas request per menit maksimal ' . $globalRpm . '.', 422);
        }
        $opts['rpm_limit'] = $rpm ?: null;
        $tokens = (int) $this->int('monthly_token_limit', 0);
        if ($tokens < 0 || $tokens > 1_000_000_000_000) {
            throw new ApiException('Batas token bulanan tidak valid.', 422);
        }
        $opts['monthly_token_limit'] = $tokens ?: null;
        $models = $this->input['allowed_models'] ?? [];
        if (! is_array($models)) {
            throw new ApiException('Daftar model tidak valid.', 422);
        }
        $valid = array_map(static fn ($m) => (int) $m['id'], ApiKeys::allModels());
        $picked = array_values(array_unique(array_filter(array_map('intval', $models), static fn ($id) => in_array($id, $valid, true))));
        $opts['allowed_models'] = $picked ? implode(',', $picked) : null;

        $created = ApiKeys::create($user, (int) $ws['id'], $this->str('name', 200), $opts);
        $row = $created['row'] + ['workspace_name' => $ws['name'], 'workspace_uuid' => $ws['uuid'], 'last_used_at' => null, 'last_ip' => null, 'revoked_at' => null, 'expires_at' => $opts['expires_at'] ?? null];

        return ['key' => $created['key'], 'item' => ApiKeys::publicView($row)];
    }

    public function revoke(): array
    {
        $user = $this->user();
        $key = $this->db->table('api_keys')->where(['public_id' => $this->str('id', 32), 'user_id' => $user['id']])->get()->getRowArray();
        if (! $key) {
            throw new ApiException('API key tidak ditemukan.', 404);
        }
        ApiKeys::revoke((int) $key['id'], (int) $user['id']);

        return ['ok' => true];
    }

    public function adminList(): array
    {
        $this->user();
        $rows = $this->db->table('api_keys k')->select('k.*, w.name AS workspace_name, w.uuid AS workspace_uuid, u.email')
            ->join('workspaces w', 'w.id = k.workspace_id')->join('users u', 'u.id = k.user_id')
            ->orderBy('k.revoked_at IS NULL', 'DESC', false)->orderBy('k.last_used_at', 'DESC')->orderBy('k.id', 'DESC')->limit(500)->get()->getResultArray();
        $usage = ApiKeys::usageByKey(array_map('intval', array_column($rows, 'id')));
        [, $start, $end] = Util::monthRange();
        $totals = $this->db->table('token_usage')->select("COUNT(*) AS requests, COALESCE(SUM(CASE WHEN status='available' THEN total_tokens END),0) AS tokens, SUM(status='unavailable') AS failed")
            ->where('source', 'api')->where('created_at >=', $start)->where('created_at <', $end)->get()->getRowArray();

        // Pendapatan (harga jual) vs modal per model, bulan berjalan.
        $byModel = $this->db->table('token_usage t')->select("COALESCE(m.name, '(model dihapus)') AS model, m.price_input, m.price_output, COUNT(*) AS requests,
                COALESCE(SUM(t.prompt_tokens),0) AS prompt_tokens, COALESCE(SUM(t.completion_tokens),0) AS completion_tokens,
                COALESCE(SUM(t.cost_micros),0) AS revenue, SUM(t.upstream_cost_micros) AS upstream", false)
            ->join('models m', 'm.id = t.model_id', 'left')->where(['t.source' => 'api', 't.status' => 'available'])
            ->where('t.created_at >=', $start)->where('t.created_at <', $end)->groupBy('t.model_id')->orderBy('revenue', 'DESC')->get()->getResultArray();
        $balances = $this->db->table('workspaces w')->select('w.uuid, w.name, w.credit_micros, (SELECT u.email FROM workspace_members wm JOIN users u ON u.id = wm.user_id WHERE wm.workspace_id = w.id AND wm.role = \'owner\' ORDER BY wm.user_id LIMIT 1) AS owner', false)
            ->groupStart()->where('w.credit_micros !=', 0)->orWhere('w.id IN (SELECT workspace_id FROM api_keys)', null, false)->orWhere('w.id IN (SELECT workspace_id FROM credit_ledger)', null, false)->groupEnd()
            ->orderBy('w.credit_micros', 'DESC')->limit(200)->get()->getResultArray();
        $topups = (int) ($this->db->table('credit_ledger')->selectSum('amount_micros', 's')->where('kind', 'topup')->where('created_at >=', $start)->where('created_at <', $end)->get()->getRow()->s ?? 0);

        return [
            'keys'     => array_map(static fn ($k) => ApiKeys::publicView($k, $usage[(int) $k['id']] ?? []), $rows),
            'enabled'  => ApiKeys::enabled(),
            'mode'     => Credit::mode(),
            'base_url' => rtrim(base_url('v1'), '/'),
            'totals'   => ['requests' => (int) $totals['requests'], 'tokens' => (int) $totals['tokens'], 'failed' => (int) $totals['failed'],
                'revenue_micros' => (int) array_sum(array_column($byModel, 'revenue')), 'topup_micros' => $topups,
                'balance_micros' => (int) ($this->db->table('workspaces')->selectSum('credit_micros', 's')->get()->getRow()->s ?? 0)],
            'by_model' => array_map(static fn ($r) => ['model' => $r['model'], 'requests' => (int) $r['requests'], 'prompt_tokens' => (int) $r['prompt_tokens'],
                'completion_tokens' => (int) $r['completion_tokens'], 'revenue_micros' => (int) $r['revenue'], 'upstream_micros' => $r['upstream'] === null ? null : (int) $r['upstream'],
                'priced' => (float) $r['price_input'] > 0 || (float) $r['price_output'] > 0], $byModel),
            'balances' => array_map(static fn ($w) => ['uuid' => $w['uuid'], 'name' => $w['name'], 'owner' => $w['owner'], 'balance_micros' => (int) $w['credit_micros']], $balances),
        ];
    }

    /** Admin: koreksi saldo workspace (bonus, kompensasi, refund) dengan catatan wajib. */
    public function adminCreditAdjust(): array
    {
        $admin = $this->user();
        $ws = $this->db->table('workspaces')->where('uuid', $this->str('workspace_uuid', 36))->get()->getRowArray();
        if (! $ws) {
            throw new ApiException('Workspace tidak ditemukan.', 404);
        }
        $raw = $this->input['amount'] ?? null;
        if (! is_numeric($raw) || (float) $raw === 0.0 || abs((float) $raw) > 1_000_000_000) {
            throw new ApiException('Nominal penyesuaian harus angka bukan nol (Rupiah, boleh negatif).', 422);
        }
        $note = trim($this->str('note', 255));
        if (mb_strlen($note) < 3) {
            throw new ApiException('Tuliskan alasan penyesuaian.', 422);
        }
        $kind = $this->str('kind', 20) === 'refund' ? 'refund' : 'adjustment';
        $micros = (int) round((float) $raw * Credit::MICRO);
        $balance = Credit::add((int) $ws['id'], $micros, $kind, $note, (int) $admin['id']);
        Audit::log((int) $admin['id'], 'credit_adjust', 'workspace', (int) $ws['id'], ['amount_micros' => $micros, 'kind' => $kind, 'note' => $note, 'balance_after' => $balance]);

        return ['ok' => true, 'balance_micros' => $balance];
    }

    public function adminRevoke(): array
    {
        $admin = $this->user();
        $key = $this->db->table('api_keys')->where('public_id', $this->str('id', 32))->get()->getRowArray();
        if (! $key) {
            throw new ApiException('API key tidak ditemukan.', 404);
        }
        ApiKeys::revoke((int) $key['id'], (int) $admin['id']);

        return ['ok' => true];
    }
}
