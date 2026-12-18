<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\ApiKeys;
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

        return [
            'keys'      => array_map(static fn ($k) => ApiKeys::publicView($k, $usage[(int) $k['id']] ?? []), $rows),
            'enabled'   => ApiKeys::enabled(),
            'base_url'  => rtrim(base_url('v1'), '/'),
            'plan'      => ['enabled' => $plan['enabled'], 'limit' => $plan['limit'], 'used' => ApiKeys::workspaceRequestsThisMonth((int) $ws['id'])],
            'workspace' => ['uuid' => $ws['uuid'], 'name' => $ws['name']],
            'limits'    => ['rpm' => (int) Settings::get('api.rpm'), 'concurrency' => (int) Settings::get('api.concurrency'),
                'max_keys' => (int) Settings::get('api.max_keys'), 'max_output_tokens' => (int) Settings::get('api.max_output_tokens')],
            'models'    => array_map(static fn ($m) => ['id' => (int) $m['id'], 'name' => $m['name'], 'vision' => (bool) $m['vision_enabled'], 'is_default' => (bool) $m['is_default']], ApiKeys::models()),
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
        $valid = array_map(static fn ($m) => (int) $m['id'], ApiKeys::models());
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

        return [
            'keys'     => array_map(static fn ($k) => ApiKeys::publicView($k, $usage[(int) $k['id']] ?? []), $rows),
            'enabled'  => ApiKeys::enabled(),
            'base_url' => rtrim(base_url('v1'), '/'),
            'totals'   => ['requests' => (int) $totals['requests'], 'tokens' => (int) $totals['tokens'], 'failed' => (int) $totals['failed']],
        ];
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
