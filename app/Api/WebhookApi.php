<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Entitlements;
use App\Libraries\RateLimiter;
use App\Libraries\Secrets;
use App\Libraries\Util;
use App\Libraries\Webhooks;

/** Webhook milik workspace aktif (dikelola owner/admin workspace) untuk integrasi pengguna API. */
class WebhookApi extends BaseApi
{
    private function canManage(): array
    {
        $ws = $this->workspace();
        if (! in_array($ws['role'], ['owner', 'admin'], true)) {
            throw new ApiException('Hanya owner/admin workspace yang dapat mengelola webhook.', 403);
        }

        return $ws;
    }

    private function hook(array $ws): array
    {
        $row = $this->db->table('webhooks')->where(['id' => (int) $this->int('id', 0), 'workspace_id' => $ws['id']])->get()->getRowArray();
        if (! $row) {
            throw new ApiException('Webhook tidak ditemukan.', 404);
        }

        return $row;
    }

    public function list(): array
    {
        $ws = $this->workspace();
        $f = Entitlements::feature((int) $ws['id'], 'webhooks');
        $rows = $this->db->table('webhooks')->where('workspace_id', $ws['id'])->orderBy('id')->get()->getResultArray();

        return ['webhooks' => array_map([Webhooks::class, 'view'], $rows), 'events' => Webhooks::EVENTS, 'enabled' => $f['enabled'], 'limit' => $f['limit'],
            'can_manage' => in_array($ws['role'], ['owner', 'admin'], true)];
    }

    public function save(): array
    {
        $user = $this->user();
        $ws = $this->canManage();
        $id = (int) $this->int('id', 0);
        $existing = $id ? $this->hook($ws) : null;
        if (! $existing) {
            $used = $this->db->table('webhooks')->where('workspace_id', $ws['id'])->countAllResults();
            Entitlements::assert((int) $ws['id'], 'webhooks', $used, 1, 'Webhook');
        }
        $url = Webhooks::assertUrl($this->str('url', 500));
        $events = $this->input['events'] ?? [];
        if (! is_array($events)) {
            throw new ApiException('Daftar event tidak valid.', 422);
        }
        $events = array_values(array_unique(array_filter(array_map('strval', $events), static fn ($e) => isset(Webhooks::EVENTS[$e]))));
        if (! $events) {
            throw new ApiException('Pilih minimal satu event.', 422, ['field' => 'events']);
        }
        $data = ['url' => $url, 'events' => implode(',', $events), 'description' => trim($this->str('description', 120)) ?: null, 'updated_at' => Util::now()];
        if (($active = $this->bool('active')) !== null) {
            $data['active'] = $active ? 1 : 0;
            if ($active) {
                $data += ['failures' => 0, 'disabled_reason' => null];
            }
        }
        $secret = null;
        if ($existing) {
            $this->db->table('webhooks')->where('id', $existing['id'])->update($data);
        } else {
            $secret = Webhooks::newSecret();
            $this->db->table('webhooks')->insert($data + ['user_id' => $user['id'], 'workspace_id' => $ws['id'], 'secret_enc' => Secrets::encrypt($secret),
                'active' => 1, 'failures' => 0, 'created_at' => Util::now()]);
            $id = (int) $this->db->insertID();
        }
        Audit::log((int) $user['id'], $existing ? 'webhook.update' : 'webhook.create', 'webhook', $id, ['host' => parse_url($url, PHP_URL_HOST), 'events' => $events]);
        $row = $this->db->table('webhooks')->where('id', $id)->get()->getRowArray();

        return ['webhook' => Webhooks::view($row), 'secret' => $secret];
    }

    public function delete(): array
    {
        $user = $this->user();
        $ws = $this->canManage();
        $h = $this->hook($ws);
        $this->db->table('webhooks')->where('id', $h['id'])->delete();
        Audit::log((int) $user['id'], 'webhook.delete', 'webhook', (int) $h['id'], ['host' => parse_url($h['url'], PHP_URL_HOST)]);

        return ['ok' => true];
    }

    public function rotate(): array
    {
        $user = $this->user();
        $ws = $this->canManage();
        $h = $this->hook($ws);
        $secret = Webhooks::newSecret();
        $this->db->table('webhooks')->where('id', $h['id'])->update(['secret_enc' => Secrets::encrypt($secret), 'updated_at' => Util::now()]);
        Audit::log((int) $user['id'], 'webhook.rotate', 'webhook', (int) $h['id']);

        return ['secret' => $secret];
    }

    /** Kirim event "ping" langsung (tanpa menunggu cron) dan tampilkan hasilnya. */
    public function test(): array
    {
        $user = $this->user();
        RateLimiter::hit('webhook_test', (string) $user['id']);
        $ws = $this->canManage();
        $h = $this->hook($ws);
        $did = Webhooks::enqueue($h, 'ping', ['message' => 'Uji webhook dari ' . Util::appName(), 'workspace' => $ws['name']]);
        $this->db->table('webhook_deliveries')->where('id', $did)->update(['status' => 'sending']);
        $r = Webhooks::deliver($did);
        if (! $r['ok']) {
            // Uji manual tidak diulang otomatis.
            $this->db->table('webhook_deliveries')->where('id', $did)->update(['status' => 'failed']);
        }

        return $r;
    }

    public function deliveries(): array
    {
        $ws = $this->workspace();
        $h = $this->hook($ws);
        $rows = $this->db->table('webhook_deliveries')->select('id, event_id, event, status, attempts, response_code, response_body, duration_ms, next_attempt_at, created_at, delivered_at, payload')
            ->where('webhook_id', $h['id'])->orderBy('id', 'DESC')->limit(50)->get()->getResultArray();

        return ['deliveries' => array_map(static fn ($d) => ['id' => (int) $d['id'], 'event_id' => $d['event_id'], 'event' => $d['event'], 'status' => $d['status'],
            'attempts' => (int) $d['attempts'], 'response_code' => $d['response_code'] === null ? null : (int) $d['response_code'], 'response' => $d['response_body'],
            'duration_ms' => $d['duration_ms'] === null ? null : (int) $d['duration_ms'], 'next_attempt_at' => (int) $d['next_attempt_at'] ? gmdate('Y-m-d H:i:s', (int) $d['next_attempt_at']) : null,
            'created_at' => $d['created_at'], 'delivered_at' => $d['delivered_at'], 'payload' => $d['payload']], $rows)];
    }

    public function redeliver(): array
    {
        $ws = $this->canManage();
        $h = $this->hook($ws);
        $d = $this->db->table('webhook_deliveries')->where(['id' => (int) $this->int('delivery_id', 0), 'webhook_id' => $h['id']])->get()->getRowArray();
        if (! $d) {
            throw new ApiException('Riwayat pengiriman tidak ditemukan.', 404);
        }
        $this->db->table('webhook_deliveries')->where('id', $d['id'])->update(['status' => 'retry', 'next_attempt_at' => 0, 'attempts' => max(0, min((int) $d['attempts'], 5))]);

        return ['ok' => true];
    }
}
