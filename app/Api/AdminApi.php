<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Auth;
use App\Libraries\Ops;
use App\Libraries\ProviderClient;
use App\Libraries\Quota;
use App\Libraries\ProviderTariffs;
use App\Libraries\RateLimiter;
use App\Libraries\Secrets;
use App\Libraries\Settings;
use App\Libraries\Util;
use Config\ChatAI;

/** Endpoint khusus admin sistem. Semua perubahan dicatat di audit_logs (immutable). */
class AdminApi extends BaseApi
{
    public function list(): array
    {
        $users = $this->db->table('users')->select('id, email, role, active, monthly_token_limit, email_verified_at, verify_required, totp_enabled, created_at, gender, country, province, city, avatar')->orderBy('id')->get()->getResultArray();
        foreach ($users as &$u) {
            $u['avatar_url'] = \App\Libraries\Profile::avatarUrl($u);
            $u['profile'] = \App\Libraries\Profile::summary($u);
            unset($u['avatar']);
            foreach (['id', 'active', 'totp_enabled'] as $k) {
                $u[$k] = (int) $u[$k];
            }
            $u['monthly_token_limit'] = $u['monthly_token_limit'] === null ? null : (int) $u['monthly_token_limit'];
        }
        unset($u);
        if ($this->user()['role'] !== 'admin') {
            // Staf hanya melihat daftar pengguna (tanpa penyedia/model/tarif).
            return ['users' => $users, 'providers' => [], 'models' => [], 'markup_percent' => 0, 'tariff_providers' => [], 'limited' => true];
        }
        $providers = $this->db->table('providers')->select('id, name, url, active, last_status, last_error, last_checked_at, api_key_enc IS NOT NULL AS has_key', false)->orderBy('id')->get()->getResultArray();
        foreach ($providers as &$p) {
            $p['id'] = (int) $p['id'];
            $p['active'] = (int) $p['active'];
            $p['has_key'] = (int) $p['has_key'];
        }
        $models = $this->db->table('models m')->select('m.id, m.name, m.upstream, m.provider_id, m.active, m.is_default, m.vision_enabled, m.user_selectable, m.fallback_order, m.kind, m.price_input, m.price_output, m.cost_input, m.cost_output, m.price_request, m.cost_request, m.synced_at, p.name AS provider_name, p.active AS provider_active')
            ->join('providers p', 'p.id = m.provider_id')->orderBy('p.name')->orderBy('m.upstream')->get()->getResultArray();
        foreach ($models as &$m) {
            foreach (['id', 'provider_id', 'active', 'is_default', 'vision_enabled', 'provider_active', 'user_selectable'] as $k) {
                $m[$k] = (int) $m[$k];
            }
            $m['fallback_order'] = $m['fallback_order'] === null ? null : (int) $m['fallback_order'];
        }

        return ['users' => $users, 'providers' => $providers, 'models' => $models, 'markup_percent' => ProviderTariffs::markupPercent(),
            'tariff_providers' => array_values(array_map(static fn ($p) => $p['name'], array_filter($providers, static fn ($p) => ProviderTariffs::isTokenku($p))))];
    }

    private function target(int $id): array
    {
        $row = $this->db->table('users')->where('id', $id)->get()->getRowArray();
        if (! $row) {
            throw new ApiException('Pengguna tidak ditemukan.', 404);
        }

        return $row;
    }

    public function userUpdate(): array
    {
        $admin = $this->user();
        $target = $this->target((int) $this->int('id'));
        $role = $this->str('role', 10) ?: $target['role'];
        $active = $this->bool('active') ?? (bool) $target['active'];
        if (! isset(\App\Libraries\Roles::LABELS[$role])) {
            throw new ApiException('Peran tidak valid.', 422);
        }
        if ((int) $target['id'] === (int) $admin['id'] && ($role !== 'admin' || ! $active)) {
            throw new ApiException('Anda tidak dapat menurunkan peran atau menonaktifkan akun sendiri.', 409);
        }
        if ($target['role'] === 'admin' && ($role !== 'admin' || ! $active)
            && $this->db->table('users')->where(['role' => 'admin', 'active' => 1])->countAllResults() <= 1) {
            throw new ApiException('Minimal harus ada satu admin aktif.', 409);
        }
        $this->db->table('users')->where('id', $target['id'])->update(['role' => $role, 'active' => $active ? 1 : 0, 'updated_at' => Util::now()]);
        if (! $active || $role !== $target['role']) {
            Auth::bumpVersion((int) $target['id'], false);
        }
        Audit::log((int) $admin['id'], 'user_update', 'user', (int) $target['id'], ['from' => ['role' => $target['role'], 'active' => (int) $target['active']], 'to' => ['role' => $role, 'active' => (int) $active]]);

        return ['ok' => true];
    }

    /** Tandai email pengguna terverifikasi secara manual (mis. pengguna tidak menerima email). */
    public function userVerify(): array
    {
        $admin = $this->user();
        $target = $this->target((int) $this->int('id'));
        if ($target['email_verified_at']) {
            return ['ok' => true, 'already' => true];
        }
        $this->db->table('users')->where('id', $target['id'])->update(['email_verified_at' => Util::now(), 'updated_at' => Util::now()]);
        $this->db->table('email_tokens')->where(['user_id' => $target['id'], 'type' => 'verify', 'used_at' => null])->delete();
        Audit::log((int) $admin['id'], 'admin.user_email_verified', 'user', (int) $target['id'], ['email' => $target['email']]);

        return ['ok' => true];
    }

    public function tokenLimitSet(): array
    {
        $admin = $this->user();
        $target = $this->target((int) $this->int('user_id'));
        $limit = (int) $this->int('monthly_token_limit', 0);
        if ($limit < 0 || $limit > 1_000_000_000_000) {
            throw new ApiException('Batas token tidak valid.', 422);
        }
        $this->db->table('users')->where('id', $target['id'])->update(['monthly_token_limit' => $limit ?: null]);
        Audit::log((int) $admin['id'], 'token_limit_set', 'user', (int) $target['id'], ['from' => $target['monthly_token_limit'], 'to' => $limit ?: null]);

        return ['ok' => true, 'quota' => ['monthly_token_limit' => $limit ?: null]];
    }

    public function passwordReset(): array
    {
        $admin = $this->user();
        $target = $this->target((int) $this->int('id'));
        $password = $this->str('new_password', 1024);
        Auth::assertPasswordPolicy($password, $target['email']);
        $this->db->table('users')->where('id', $target['id'])->update(['password_hash' => Auth::hashPassword($password), 'updated_at' => Util::now()]);
        Auth::bumpVersion((int) $target['id'], (int) $target['id'] === (int) $admin['id']);
        Audit::log((int) $admin['id'], 'admin_password_reset', 'user', (int) $target['id']);

        return ['ok' => true];
    }

    /** Sinkron daftar model dari /models. Model baru masuk nonaktif; model hilang dinonaktifkan (kecuali default). */
    public static function syncProvider(array $provider): int
    {
        $db = db_connect();
        try {
            $ids = ProviderClient::listModels($provider);
        } catch (ApiException $e) {
            $db->table('providers')->where('id', $provider['id'])->update(['last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 255), 'last_checked_at' => Util::now()]);
            throw $e;
        }
        $now = Util::now();
        foreach ($ids as $id) {
            $exists = $db->table('models')->where(['provider_id' => $provider['id'], 'upstream' => $id])->countAllResults();
            if ($exists) {
                $db->table('models')->where(['provider_id' => $provider['id'], 'upstream' => $id])->update(['synced_at' => $now]);
            } else {
                // Nama awal = ID provider; bila sudah dipakai model lain (provider lain / nama kustom), beri akhiran agar tetap unik.
                $name = $id;
                for ($i = 2; $db->table('models')->where('name', $name)->countAllResults(); $i++) {
                    $name = mb_substr($id, 0, 180) . ' (' . $provider['name'] . ($i > 2 ? ' ' . $i : '') . ')';
                }
                $db->table('models')->insert(['provider_id' => $provider['id'], 'upstream' => $id, 'name' => $name, 'active' => 0, 'is_default' => 0,
                    'vision_enabled' => preg_match('/vision|vl|4o|gpt-4\.1|gemini|claude|llava|pixtral/i', $id) ? 1 : 0, 'synced_at' => $now]);
            }
        }
        $missing = $db->table('models')->where('provider_id', $provider['id'])->where('is_default', 0);
        if ($ids) {
            $missing->whereNotIn('upstream', $ids);
        }
        $missing->update(['active' => 0]);
        $db->table('providers')->where('id', $provider['id'])->update(['last_status' => 'ok', 'last_error' => null, 'last_checked_at' => $now]);
        // Modal (dan harga jual bila otomatis) dari katalog tarif provider, mis. Tokenku. Gagal = sinkron model tetap jalan.
        try {
            ProviderTariffs::syncProvider($provider);
        } catch (\Throwable $e) {
            log_message('warning', 'Tarif provider {id} gagal dibaca: {msg}', ['id' => $provider['id'], 'msg' => $e->getMessage()]);
        }

        return count($ids);
    }

    /**
     * Hapus provider beserta katalog modelnya. Riwayat pesan & laporan token tetap ada
     * (kolom provider/model menjadi kosong lewat FK SET NULL).
     */
    public function providerDelete(): array
    {
        $admin = $this->user();
        $p = $this->db->table('providers')->where('id', (int) $this->int('id', 0))->get()->getRowArray();
        if (! $p) {
            throw new ApiException('Provider tidak ditemukan.', 404);
        }
        if ($this->db->table('models')->where(['provider_id' => $p['id'], 'is_default' => 1])->countAllResults()) {
            throw new ApiException('Provider ini memegang model utama. Jadikan model dari provider lain sebagai model utama terlebih dahulu (Dashboard → Model).', 409);
        }
        $busy = $this->db->table('token_inflight f')->join('token_usage t', 't.id = f.usage_id')->where('t.provider_id', $p['id'])->where('f.expires_at >', Util::now())->countAllResults();
        if ($busy) {
            throw new ApiException('Provider sedang dipakai untuk ' . $busy . ' permintaan. Coba lagi sebentar.', 409);
        }
        $models = $this->db->table('models')->where('provider_id', $p['id'])->countAllResults();
        $this->db->transStart();
        $this->db->table('providers')->where('id', $p['id'])->delete(); // models ikut terhapus (FK CASCADE)
        $this->db->transComplete();
        if ((int) Settings::get('image.provider_id') === (int) $p['id']) {
            Settings::set('image.provider_id', 0, (int) $admin['id']);
        }
        Audit::log((int) $admin['id'], 'provider_delete', 'provider', (int) $p['id'], ['name' => $p['name'], 'url' => $p['url'], 'models' => $models]);

        return ['ok' => true, 'models_removed' => $models];
    }

    public function providerSave(): array
    {
        $admin = $this->user();
        $id = (int) $this->int('id', 0);
        $name = Util::title($this->str('name', 100), 100);
        $url = ProviderClient::normalizeUrl($this->str('url', 255));
        $key = trim($this->str('key', 4096));
        $active = $this->bool('active') ?? true;
        if ($name === '') {
            throw new ApiException('Nama provider wajib diisi.', 422);
        }
        $data = ['name' => $name, 'url' => $url, 'active' => $active ? 1 : 0, 'updated_at' => Util::now()];
        if ($key !== '') {
            $data['api_key_enc'] = Secrets::encrypt($key);
        }
        if ($id) {
            $old = $this->db->table('providers')->where('id', $id)->get()->getRowArray();
            if (! $old) {
                throw new ApiException('Provider tidak ditemukan.', 404);
            }
            $this->db->table('providers')->where('id', $id)->update($data);
        } else {
            if ($key === '') {
                throw new ApiException('API key wajib diisi untuk provider baru.', 422);
            }
            $data['created_at'] = Util::now();
            $this->db->table('providers')->insert($data);
            $id = (int) $this->db->insertID();
        }
        Audit::log((int) $admin['id'], 'provider_save', 'provider', $id, ['name' => $name, 'url' => $url, 'active' => (int) $active, 'key_changed' => $key !== '']);
        $provider = $this->db->table('providers')->where('id', $id)->get()->getRowArray();
        try {
            return ['ok' => true, 'id' => $id, 'synced' => self::syncProvider($provider)];
        } catch (ApiException $e) {
            return ['ok' => true, 'id' => $id, 'warning' => 'Provider tersimpan, tetapi sinkron model gagal: ' . $e->getMessage()];
        }
    }

    public function providerSync(): array
    {
        $admin = $this->user();
        RateLimiter::hit('provider_sync', (string) $admin['id']);
        $provider = $this->db->table('providers')->where('id', (int) $this->int('provider_id'))->get()->getRowArray();
        if (! $provider) {
            throw new ApiException('Provider tidak ditemukan.', 404);
        }
        $n = self::syncProvider($provider);
        Audit::log((int) $admin['id'], 'provider_sync', 'provider', (int) $provider['id'], ['models' => $n]);

        return ['ok' => true, 'synced' => $n];
    }

    /**
     * Hitung ulang harga jual = modal × (1 + markup%). Opsional ambil dulu modal terbaru
     * dari katalog tarif provider (Tokenku).
     */
    public function modelsReprice(): array
    {
        $admin = $this->user();
        RateLimiter::hit('provider_sync', (string) $admin['id']);
        $percent = $this->int('percent');
        if ($percent !== null) {
            if ($percent < 0 || $percent > 1000) {
                throw new ApiException('Markup harus 0 – 1000%.', 422);
            }
            Settings::set('billing.markup_percent', $percent, (int) $admin['id']);
        }
        $fetched = [];
        $warnings = [];
        if ($this->bool('fetch')) {
            foreach ($this->db->table('providers')->get()->getResultArray() as $p) {
                if (ProviderTariffs::isTokenku($p)) {
                    try {
                        $fetched[$p['name']] = ProviderTariffs::syncProvider($p);
                    } catch (\Throwable $e) {
                        $warnings[] = 'Tarif ' . $p['name'] . ' gagal diambil: ' . $e->getMessage() . ' Harga dihitung dari modal yang tersimpan.';
                    }
                }
            }
        }
        $n = ProviderTariffs::repriceAll();
        Audit::log((int) $admin['id'], 'models_reprice', 'model', null, ['percent' => ProviderTariffs::markupPercent(), 'models' => $n, 'fetched' => $fetched]);

        return ['ok' => true, 'repriced' => $n, 'percent' => ProviderTariffs::markupPercent(), 'fetched' => $fetched, 'warnings' => $warnings];
    }

    private function model(): array
    {
        $m = $this->db->table('models')->where('id', (int) $this->int('id'))->get()->getRowArray();
        if (! $m) {
            throw new ApiException('Model tidak ditemukan.', 404);
        }

        return $m;
    }

    public function modelActive(): array
    {
        $admin = $this->user();
        $m = $this->model();
        $active = (bool) $this->bool('active');
        if (! $active && (int) $m['is_default'] === 1) {
            throw new ApiException('Model default tidak dapat dinonaktifkan. Pilih model default lain terlebih dahulu.', 409);
        }
        $this->db->table('models')->where('id', $m['id'])->update(['active' => $active ? 1 : 0]);
        Audit::log((int) $admin['id'], 'model_active', 'model', (int) $m['id'], ['upstream' => $m['upstream'], 'active' => (int) $active]);

        return ['ok' => true];
    }

    public function modelDefault(): array
    {
        $admin = $this->user();
        $m = $this->model();
        if (($m['kind'] ?? 'chat') !== 'chat') {
            throw new ApiException('Model default chat harus berjenis Chat.', 422);
        }
        $this->db->transStart();
        $this->db->table('models')->where('is_default', 1)->update(['is_default' => 0]);
        $this->db->table('models')->where('id', $m['id'])->update(['is_default' => 1, 'active' => 1]);
        $this->db->transComplete();
        Audit::log((int) $admin['id'], 'model_default', 'model', (int) $m['id'], ['upstream' => $m['upstream']]);

        return ['ok' => true];
    }

    /** Opsi model: boleh dipilih pengguna, urutan cadangan (failover), dukungan gambar. */
    public function modelOptions(): array
    {
        $admin = $this->user();
        $m = $this->model();
        $data = [];
        if (array_key_exists('user_selectable', $this->input)) {
            $data['user_selectable'] = $this->bool('user_selectable') ? 1 : 0;
        }
        if (array_key_exists('vision_enabled', $this->input)) {
            $data['vision_enabled'] = $this->bool('vision_enabled') ? 1 : 0;
        }
        if (array_key_exists('fallback_order', $this->input)) {
            $order = $this->input['fallback_order'];
            if ($order === null || $order === '' || (int) $order === 0) {
                $data['fallback_order'] = null;
            } elseif (is_numeric($order) && (int) $order >= 1 && (int) $order <= 9) {
                $data['fallback_order'] = (int) $order;
            } else {
                throw new ApiException('Urutan cadangan harus 1–9 atau kosong.', 422);
            }
        }
        if (array_key_exists('name', $this->input)) {
            // Nama publik model: tampil di chat, riwayat, landing page, dan menjadi ID model di API /v1.
            // ID asli provider (upstream) tetap dipakai saat memanggil provider dan hanya terlihat oleh admin.
            $name = trim(preg_replace('/\s+/u', ' ', (string) $this->input['name']) ?? '');
            if ($name === '') {
                $name = (string) $m['upstream'];
            }
            if (! preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._:\/+()-]{0,63}$/u', $name)) {
                throw new ApiException('Nama model 1–64 karakter: huruf, angka, spasi, dan . _ - : / + ( ).', 422, ['field' => 'name']);
            }
            if (strcasecmp($name, 'auto') === 0) {
                throw new ApiException('"auto" dipakai untuk model otomatis. Pilih nama lain.', 422, ['field' => 'name']);
            }
            if ($this->db->table('models')->where('id !=', $m['id'])->where('name', $name)->countAllResults()) {
                throw new ApiException('Nama "' . $name . '" sudah dipakai model lain.', 409, ['field' => 'name']);
            }
            $data['name'] = $name;
        }
        if (array_key_exists('kind', $this->input)) {
            $kind = (string) $this->input['kind'];
            if (! in_array($kind, ['chat', 'embedding', 'image'], true)) {
                throw new ApiException('Jenis model harus chat, embedding, atau image.', 422);
            }
            if ($kind !== 'chat' && (int) $m['is_default'] === 1) {
                throw new ApiException('Model default chat tidak dapat diubah jenisnya. Pilih model default lain dulu.', 409);
            }
            $data['kind'] = $kind;
            if ($kind !== 'chat') {
                $data['fallback_order'] = null;
            }
        }
        // Harga per 1 juta token (Rupiah), atau per gambar untuk model gambar. Kosong = belum diberi harga.
        foreach (['price_input', 'price_output', 'cost_input', 'cost_output', 'price_request', 'cost_request'] as $f) {
            if (array_key_exists($f, $this->input)) {
                $v = $this->input[$f];
                if ($v === null || $v === '') {
                    $data[$f] = null;
                } elseif (is_numeric($v) && (float) $v >= 0 && (float) $v <= 100_000_000) {
                    $data[$f] = round((float) $v, 4);
                } else {
                    throw new ApiException('Harga harus angka 0 – 100.000.000 (Rupiah per 1 juta token).', 422);
                }
            }
        }
        if (! $data) {
            throw new ApiException('Tidak ada perubahan.', 422);
        }
        $this->db->table('models')->where('id', $m['id'])->update($data);
        Audit::log((int) $admin['id'], 'model_options', 'model', (int) $m['id'], ['upstream' => $m['upstream'], 'old_name' => $m['name']] + $data);

        return ['ok' => true, 'name' => $data['name'] ?? $m['name']];
    }

    public function tokenReport(): array
    {
        $this->user();
        $month = $this->str('month', 7) ?: null;
        if ($month !== null && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new ApiException('Format bulan harus YYYY-MM.', 422);
        }
        [$month, $start, $end] = Util::monthRange($month);
        $b = $this->db->table('token_usage t')
            ->select("t.user_id, u.email, t.provider_id, p.name AS provider_name, t.model_id, m.upstream,
                COUNT(*) AS requests, SUM(t.status='available') AS available_requests, SUM(t.status='unavailable') AS unavailable_requests, SUM(t.status='pending') AS pending_requests,
                COALESCE(SUM(t.prompt_tokens),0) AS prompt_tokens, COALESCE(SUM(t.completion_tokens),0) AS completion_tokens, COALESCE(SUM(t.total_tokens),0) AS total_tokens", false)
            ->join('users u', 'u.id = t.user_id')->join('providers p', 'p.id = t.provider_id', 'left')->join('models m', 'm.id = t.model_id', 'left')
            ->where('t.created_at >=', $start)->where('t.created_at <', $end);
        foreach (['user_id' => 't.user_id', 'provider_id' => 't.provider_id', 'model_id' => 't.model_id'] as $key => $col) {
            if ($v = $this->int($key)) {
                $b->where($col, $v);
            }
        }
        $rows = $b->groupBy('t.user_id, u.email, t.provider_id, p.name, t.model_id, m.upstream')->orderBy('total_tokens', 'DESC')->get()->getResultArray();
        foreach ($rows as &$r) {
            foreach ($r as $k => $v) {
                if ($k !== 'email' && $k !== 'provider_name' && $k !== 'upstream' && $v !== null) {
                    $r[$k] = (int) $v;
                }
            }
        }

        return ['month' => $month, 'timezone' => 'UTC', 'note' => 'Periode dihitung dalam UTC. Permintaan "unavailable" tidak mengembalikan usage dari provider sehingga tidak dihitung ke kuota.', 'rows' => $rows];
    }

    public function audit(): array
    {
        $this->user();
        $b = $this->db->table('audit_logs a')->select('a.id, a.actor_user_id, u.email AS actor_email, a.action, a.target_type, a.target_id, a.details_json, a.correlation_id, a.ip, a.created_at')
            ->join('users u', 'u.id = a.actor_user_id', 'left');
        if ($action = trim($this->str('action', 60))) {
            $b->like('a.action', $action, 'after');
        }
        if ($actor = $this->int('actor_user_id')) {
            $b->where('a.actor_user_id', $actor);
        }
        if ($type = trim($this->str('target_type', 40))) {
            $b->where('a.target_type', $type);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $v = trim($this->str($key, 20));
            if ($v !== '') {
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    throw new ApiException('Tanggal harus YYYY-MM-DD.', 422);
                }
                $b->where('a.created_at ' . $op, $v . ($key === 'to' ? ' 23:59:59' : ' 00:00:00'));
            }
        }

        return ['rows' => $b->orderBy('a.id', 'DESC')->limit(200)->get()->getResultArray()];
    }

    public function health(): array
    {
        $this->user();

        return Ops::health();
    }

    public function backupMigrationStatus(): array
    {
        $this->user();
        $backups = Ops::backups();
        $valid = array_values(array_filter($backups, static fn ($b) => $b['status'] === 'valid'));
        $recent = array_map(static function ($b) {
            unset($b['path']);

            return $b;
        }, array_slice($backups, 0, 10));

        return [
            'migration' => Ops::migrationStatus(),
            'backup' => ['retention' => config(ChatAI::class)->backupRetention, 'count' => count($valid), 'recent' => $recent],
            'events' => $this->db->table('ops_events')->orderBy('id', 'DESC')->limit(20)->get()->getResultArray(),
            'restore_mode' => 'cli_only',
            'maintenance' => Ops::maintenance(),
        ];
    }

    public function tokenInflight(): array
    {
        $admin = $this->user();
        $mode = $this->str('mode', 20) ?: 'inspect';
        if ($mode === 'reconcile') {
            $n = Quota::reconcileStale();
            Audit::log((int) $admin['id'], 'token_inflight_reconcile', 'token_inflight', null, ['reconciled' => $n]);

            return ['ok' => true, 'reconciled' => $n];
        }
        $all = $this->db->table('token_inflight i')->select('i.user_id, u.email, i.usage_id, i.reserved_tokens, i.created_at, i.expires_at')
            ->join('users u', 'u.id = i.user_id')->orderBy('i.expires_at')->get()->getResultArray();
        $now = Util::now();
        foreach ($all as &$r) {
            $r['stale'] = $r['expires_at'] < $now;
        }

        return ['rows' => $all, 'stale' => count(array_filter($all, static fn ($r) => $r['stale']))];
    }

    public function billingStatus(): array
    {
        $this->user();
        $subs = $this->db->table('subscriptions s')->select('s.id, w.name AS workspace, w.uuid AS workspace_uuid, p.name AS plan, p.code AS plan_code, s.status, s.starts_at, s.current_period_end, s.trial_ends_at, s.grace_ends_at, s.canceled_at')
            ->join('workspaces w', 'w.id = s.workspace_id')->join('plans p', 'p.id = s.plan_id')->orderBy('w.name')->get()->getResultArray();
        $invoices = $this->db->table('invoices i')->select('i.invoice_number, w.name AS workspace, i.amount_minor, i.currency, i.status, i.due_at, i.paid_at, i.created_at')
            ->join('workspaces w', 'w.id = i.workspace_id')->orderBy('i.id', 'DESC')->limit(50)->get()->getResultArray();
        $events = $this->db->table('payment_events')->select('provider, event_id, event_type, status, error, received_at')->orderBy('id', 'DESC')->limit(50)->get()->getResultArray();
        $plans = WorkspaceApi::plans(true);
        $workspaces = $this->db->table('workspaces')->select('uuid, name')->orderBy('name')->get()->getResultArray();

        return WorkspaceApi::gateway() + ['plans' => $plans, 'subscriptions' => $subs, 'invoices' => $invoices, 'events' => $events, 'workspaces' => $workspaces];
    }

    public function skillList(): array
    {
        $this->user();
        $rows = $this->db->table('skills')->orderBy('sort_order')->get()->getResultArray();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['active'] = (int) $r['active'];
            $r['used_month'] = (int) $this->db->table('messages')->where(['skill_code' => $r['code'], 'role' => 'assistant'])->where('created_at >=', Util::monthRange()[1])->countAllResults();
        }

        return ['skills' => $rows, 'formats' => array_keys(\App\Libraries\DocumentService::FORMATS),
            'research_live' => \App\Libraries\Research::configured(), 'image_model' => \App\Libraries\Settings::get('image.model')];
    }

    /** Normalisasi daftar kata kunci skill: huruf kecil, dipisah koma, tanpa duplikat, maks 600 karakter. */
    private static function cleanKeywords(string $raw): ?string
    {
        $out = [];
        foreach (preg_split('/[,\n;]+/u', mb_strtolower($raw)) as $kw) {
            $kw = trim(preg_replace('/\s+/u', ' ', $kw));
            if ($kw !== '' && mb_strlen($kw) <= 60 && ! in_array($kw, $out, true)) {
                $out[] = $kw;
            }
        }
        $joined = '';
        foreach ($out as $kw) {
            $next = $joined === '' ? $kw : $joined . ', ' . $kw;
            if (mb_strlen($next) > 600) {
                break;
            }
            $joined = $next;
        }

        return $joined !== '' ? $joined : null;
    }

    public function skillSave(): array
    {
        $admin = $this->user();
        $id = (int) $this->int('id', 0);
        $skill = $id ? $this->db->table('skills')->where('id', $id)->get()->getRowArray() : null;
        if ($id && ! $skill) {
            throw new ApiException('Skill tidak ditemukan.', 404);
        }
        if ($this->bool('reset') && $skill) {
            foreach (\App\Libraries\Skills::DEFAULTS as $d) {
                if ($d[0] === $skill['code']) {
                    $this->db->table('skills')->where('id', $id)->update(['name' => $d[1], 'icon' => $d[2], 'description' => $d[3], 'system_prompt' => $d[9], 'default_format' => $d[5], 'allowed_formats' => $d[6], 'placeholder' => $d[8], 'keywords' => \App\Libraries\Skills::DEFAULT_KEYWORDS[$d[0]] ?? null, 'updated_at' => Util::now()]);
                    Audit::log((int) $admin['id'], 'skill_reset', 'skill', $id, ['code' => $skill['code']]);

                    return ['ok' => true];
                }
            }
            throw new ApiException('Skill ini tidak punya nilai bawaan.', 422);
        }
        $formats = array_keys(\App\Libraries\DocumentService::FORMATS);
        $data = [
            'name' => Util::title($this->str('name', 80), 80),
            'icon' => preg_match('/^[a-z0-9-]{2,40}$/', $this->str('icon', 40)) ? $this->str('icon', 40) : 'wand-magic-sparkles',
            'description' => mb_substr(trim($this->str('description', 255)), 0, 255),
            'system_prompt' => trim($this->str('system_prompt', 8000)),
            'placeholder' => mb_substr(trim($this->str('placeholder', 160)), 0, 160) ?: null,
            'keywords' => self::cleanKeywords($this->str('keywords', 2000)),
            'default_format' => in_array($this->str('default_format', 10), $formats, true) ? $this->str('default_format', 10) : null,
            'active' => ($this->bool('active') ?? true) ? 1 : 0,
            'updated_at' => Util::now(),
        ];
        if ($data['name'] === '' || $data['system_prompt'] === '') {
            throw new ApiException('Nama dan instruksi skill wajib diisi.', 422);
        }
        if ($skill) {
            $this->db->table('skills')->where('id', $id)->update($data);
        } else {
            $code = strtolower(trim($this->str('code', 40)));
            if (! preg_match('/^[a-z0-9-]{2,40}$/', $code) || $this->db->table('skills')->where('code', $code)->countAllResults()) {
                throw new ApiException('Kode skill wajib unik (huruf kecil, angka, tanda minus).', 422);
            }
            $data += ['code' => $code, 'capability' => 'chat', 'allowed_formats' => implode(',', $formats), 'sort_order' => 100];
            $this->db->table('skills')->insert($data);
            $id = (int) $this->db->insertID();
        }
        Audit::log((int) $admin['id'], 'skill_save', 'skill', $id, ['name' => $data['name'], 'active' => $data['active']]);

        return ['ok' => true, 'id' => $id];
    }
}
