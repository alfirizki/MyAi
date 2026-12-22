<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * API key untuk layanan /v1 (OpenAI-compatible).
 * - Kunci: "symdig-" + 48 hex (192 bit acak); kunci lama berawalan "mai-" tetap diterima. Hanya hash SHA-256 yang disimpan; kunci utuh ditampilkan sekali saat dibuat.
 * - Setiap kunci terikat ke satu pengguna + satu workspace; kuota token pengguna & paket workspace tetap berlaku.
 * - Reservasi kuota API tidak memakai kunci "satu permintaan per pengguna" milik chat, melainkan batas paralel per kunci.
 */
final class ApiKeys
{
    public const PREFIX = 'symdig-';

    /** Awalan kunci versi lama yang tetap diterima saat autentikasi. */
    public const LEGACY_PREFIXES = ['mai-'];

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    public static function enabled(): bool
    {
        return (bool) Settings::get('api.enabled');
    }

    /** @return array{key:string, row:array} */
    public static function create(array $user, int $workspaceId, string $name, array $opts = []): array
    {
        $db = db_connect();
        if (! self::enabled()) {
            throw new ApiException('Layanan API sedang dinonaktifkan admin.', 503);
        }
        if (Workspaces::role($workspaceId, (int) $user['id']) === null) {
            throw new ApiException('Anda bukan anggota workspace ini.', 403);
        }
        // Paket tanpa fitur "Akses API" (mis. Free) tidak dapat membuat API key, juga pada mode bayar per token.
        Entitlements::assert($workspaceId, 'api_access', 0, 0, 'Akses API');
        $max = max(1, (int) Settings::get('api.max_keys'));
        $active = $db->table('api_keys')->where('user_id', $user['id'])->where('revoked_at', null)
            ->groupStart()->where('expires_at', null)->orWhere('expires_at >', Util::now())->groupEnd()->countAllResults();
        if ($active >= $max) {
            throw new ApiException('Batas ' . $max . ' API key aktif tercapai. Cabut kunci yang tidak dipakai terlebih dahulu.', 422);
        }
        $name = Util::title($name, 80);
        if ($name === '') {
            throw new ApiException('Nama API key wajib diisi.', 422);
        }
        $key = self::PREFIX . bin2hex(random_bytes(24));
        $row = [
            'public_id'           => bin2hex(random_bytes(8)),
            'user_id'             => (int) $user['id'],
            'workspace_id'        => $workspaceId,
            'name'                => $name,
            'key_prefix'          => substr($key, 0, 14),
            'key_hash'            => self::hash($key),
            'rpm_limit'           => $opts['rpm_limit'] ?? null,
            'monthly_token_limit' => $opts['monthly_token_limit'] ?? null,
            'allowed_models'      => $opts['allowed_models'] ?? null,
            'expires_at'          => $opts['expires_at'] ?? null,
            'created_at'          => Util::now(),
        ];
        $db->table('api_keys')->insert($row);
        $row['id'] = (int) $db->insertID();
        Audit::log((int) $user['id'], 'api_key_create', 'api_key', $row['id'], ['name' => $name, 'workspace_id' => $workspaceId, 'prefix' => $row['key_prefix']]);

        return ['key' => $key, 'row' => $row];
    }

    public static function revoke(int $id, int $actorId): void
    {
        db_connect()->table('api_keys')->where('id', $id)->where('revoked_at', null)->update(['revoked_at' => Util::now()]);
        Audit::log($actorId, 'api_key_revoke', 'api_key', $id);
    }

    /**
     * Validasi header Authorization: Bearer <key>.
     * @return array{key:array, user:array, workspace_id:int}
     */
    public static function authenticate(string $authorization): array
    {
        $token = '';
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $m)) {
            $token = $m[1];
        }
        if ($token === '') {
            throw new ApiException('API key tidak ditemukan. Kirim header "Authorization: Bearer symdig-...".', 401, ['code' => 'missing_api_key']);
        }
        RateLimiter::limit('api_auth', Util::clientIp(), 120, 60);
        $prefix = null;
        foreach ([self::PREFIX, ...self::LEGACY_PREFIXES] as $p) {
            if (str_starts_with($token, $p)) {
                $prefix = $p;
                break;
            }
        }
        if ($prefix === null || strlen($token) !== strlen($prefix) + 48 || ! ctype_xdigit(substr($token, strlen($prefix)))) {
            throw new ApiException('API key tidak valid.', 401, ['code' => 'invalid_api_key']);
        }
        $db = db_connect();
        $key = $db->table('api_keys')->where('key_hash', self::hash($token))->get()->getRowArray();
        if (! $key || ! hash_equals($key['key_hash'], self::hash($token))) {
            throw new ApiException('API key tidak valid.', 401, ['code' => 'invalid_api_key']);
        }
        if ($key['revoked_at'] !== null) {
            throw new ApiException('API key sudah dicabut.', 401, ['code' => 'invalid_api_key']);
        }
        if ($key['expires_at'] !== null && $key['expires_at'] <= Util::now()) {
            throw new ApiException('API key sudah kedaluwarsa.', 401, ['code' => 'expired_api_key']);
        }
        $user = $db->table('users')->where('id', $key['user_id'])->get()->getRowArray();
        if (! $user || ! (int) $user['active']) {
            throw new ApiException('Akun pemilik API key tidak aktif.', 403, ['code' => 'account_disabled']);
        }
        $wsId = (int) $key['workspace_id'];
        if (Workspaces::role($wsId, (int) $user['id']) === null) {
            throw new ApiException('Pemilik API key bukan lagi anggota workspace-nya.', 403, ['code' => 'workspace_access_revoked']);
        }
        if (! self::enabled()) {
            throw new ApiException('Layanan API sedang dinonaktifkan.', 503, ['code' => 'service_disabled']);
        }
        if (Ops::maintenance()) {
            throw new ApiException('Layanan sedang dalam pemeliharaan. Coba beberapa saat lagi.', 503, ['code' => 'maintenance']);
        }
        if ($key['last_used_at'] === null || $key['last_used_at'] < Util::now(-60) || $key['last_ip'] !== Util::clientIp()) {
            $db->table('api_keys')->where('id', $key['id'])->update(['last_used_at' => Util::now(), 'last_ip' => mb_substr(Util::clientIp(), 0, 45)]);
        }

        return ['key' => $key, 'user' => $user, 'workspace_id' => $wsId];
    }

    /** RPM per kunci. @return array{limit:int, remaining:int, reset:int} */
    public static function throttle(array $key): array
    {
        $rpm = (int) ($key['rpm_limit'] ?: Settings::get('api.rpm'));

        return RateLimiter::limit('api_rpm', (string) $key['id'], $rpm > 0 ? $rpm : 60, 60);
    }

    /** Model yang dapat dipakai lewat API (sama dengan yang dapat dipilih di chat), disaring allowed_models kunci. */
    public static function models(?array $key = null, ?string $kind = 'chat'): array
    {
        $q = db_connect()->table('models m')->select('m.*, p.name AS provider_name, p.url, p.api_key_enc, p.id AS pid')
            ->join('providers p', 'p.id = m.provider_id')->where(['m.active' => 1, 'p.active' => 1]);
        if ($kind !== null) {
            $q->where('m.kind', $kind);
        }
        $rows = $q
            ->groupStart()->where('m.user_selectable', 1)->orWhere('m.is_default', 1)->groupEnd()
            ->orderBy('m.is_default', 'DESC')->orderBy('m.name')->get()->getResultArray();
        $allowed = self::allowedIds($key);
        $credit = Credit::mode() === 'credit';

        // Mode saldo: model tanpa harga tidak dijual lewat API (mencegah pemakaian gratis karena lupa mengisi harga).
        return array_values(array_filter($rows, static fn ($m) => ($allowed === null || in_array((int) $m['id'], $allowed, true)) && (! $credit || Credit::priced($m))));
    }

    /** Model chat, embedding, dan gambar yang dapat dipakai kunci ini (untuk GET /v1/models). */
    public static function allModels(?array $key = null): array
    {
        return self::models($key, null);
    }

    public static function allowedIds(?array $key): ?array
    {
        $raw = trim((string) ($key['allowed_models'] ?? ''));

        return $raw === '' ? null : array_map('intval', array_filter(explode(',', $raw)));
    }

    /** Request API bulan ini untuk workspace (fitur paket api_access). */
    public static function workspaceRequestsThisMonth(int $workspaceId): int
    {
        [, $start, $end] = Util::monthRange();

        return db_connect()->table('token_usage')->where(['workspace_id' => $workspaceId, 'source' => 'api'])
            ->where('created_at >=', $start)->where('created_at <', $end)->countAllResults();
    }

    /**
     * Reservasi kuota untuk satu request API. Mengunci baris pengguna agar pemeriksaan kuota + insert atomik,
     * menghitung token yang sedang dipesan (pending) agar request paralel tidak melampaui batas.
     */
    public static function reserve(array $ctx, array $model, int $estimate, int $holdMicros = 0): int
    {
        ['key' => $key, 'user' => $user, 'workspace_id' => $wsId] = $ctx;
        $db = db_connect();
        $credit = Credit::mode() === 'credit';
        // Request API yang macet melewati TTL dianggap gagal (tidak dihitung, hold saldo dikembalikan).
        Credit::releaseStale((int) $user['id']);
        $db->transException(true)->transStart();
        try {
            $db->query('SELECT id FROM users WHERE id = ? FOR UPDATE', [$user['id']]);
            $pending = $db->table('token_usage')->select('COUNT(*) AS n, COALESCE(SUM(reserved_tokens),0) AS r')
                ->where(['api_key_id' => $key['id'], 'status' => 'pending'])->get()->getRowArray();
            $maxParallel = max(1, (int) Settings::get('api.concurrency'));
            if ((int) $pending['n'] >= $maxParallel) {
                throw new ApiException('Terlalu banyak request paralel untuk API key ini (maks ' . $maxParallel . ').', 429, ['code' => 'concurrency_limit', 'retry_after' => 2]);
            }
            $userPending = (int) ($db->table('token_usage')->selectSum('reserved_tokens', 'r')->where(['user_id' => $user['id'], 'status' => 'pending'])->get()->getRow()->r ?? 0);
            $limit = (int) ($user['monthly_token_limit'] ?? 0);
            if ($limit > 0 && Quota::usedThisMonth((int) $user['id'])['used'] + $userPending >= $limit) {
                throw new ApiException('Kuota token bulanan akun telah habis.', 429, ['code' => 'insufficient_quota']);
            }
            $keyLimit = (int) ($key['monthly_token_limit'] ?? 0);
            if ($keyLimit > 0 && self::keyUsedThisMonth((int) $key['id']) + (int) $pending['r'] >= $keyLimit) {
                throw new ApiException('Batas token bulanan untuk API key ini telah habis.', 429, ['code' => 'insufficient_quota']);
            }
            // Kunci lama tetap ditolak bila workspace turun ke paket tanpa Akses API (mis. Free), di mode apa pun.
            $api = Entitlements::feature($wsId, 'api_access');
            if (! $api['enabled']) {
                throw new ApiException('Paket workspace tidak mencakup akses API. Tingkatkan paket untuk memakai API key.', 403, ['code' => 'plan_no_api']);
            }
            if (! $credit) {
                // Mode kuota: API memakai kuota token & batas request paket workspace. Mode saldo: dibayar per token dari saldo.
                if (! TokenWallet::canUse($wsId)) {
                    throw new ApiException(TokenWallet::exhaustedMessage(), 429, ['code' => 'insufficient_quota']);
                }
                if ($api['limit'] !== null && self::workspaceRequestsThisMonth($wsId) >= $api['limit']) {
                    throw new ApiException('Batas request API paket workspace bulan ini (' . $api['limit'] . ') telah tercapai.', 429, ['code' => 'insufficient_quota']);
                }
            }
            $db->table('token_usage')->insert([
                'user_id' => $user['id'], 'workspace_id' => $wsId, 'provider_id' => $model['pid'], 'model_id' => $model['id'],
                'api_key_id' => $key['id'], 'source' => 'api', 'status' => 'pending', 'reserved_tokens' => $estimate, 'created_at' => Util::now(),
            ]);
            $id = (int) $db->insertID();
            if ($credit) {
                Credit::hold($wsId, $id, $holdMicros);
            }
            $db->transComplete();

            return $id;
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        } finally {
            $db->transException(false);
        }
    }

    public static function keyUsedThisMonth(int $keyId): int
    {
        [, $start, $end] = Util::monthRange();

        return (int) (db_connect()->table('token_usage')->selectSum('total_tokens', 't')->where(['api_key_id' => $keyId, 'status' => 'available'])
            ->where('created_at >=', $start)->where('created_at <', $end)->get()->getRow()->t ?? 0);
    }

    /** Pemakaian bulan berjalan per kunci: [key_id => [requests, tokens]]. */
    public static function usageByKey(array $keyIds): array
    {
        if (! $keyIds) {
            return [];
        }
        [, $start, $end] = Util::monthRange();
        $rows = db_connect()->table('token_usage')->select("api_key_id, COUNT(*) AS requests, COALESCE(SUM(CASE WHEN status='available' THEN total_tokens END),0) AS tokens, COALESCE(SUM(cost_micros),0) AS cost")
            ->whereIn('api_key_id', $keyIds)->where('created_at >=', $start)->where('created_at <', $end)->groupBy('api_key_id')->get()->getResultArray();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['api_key_id']] = ['requests' => (int) $r['requests'], 'tokens' => (int) $r['tokens'], 'cost_micros' => (int) $r['cost']];
        }

        return $out;
    }

    /** Tampilan aman (tanpa hash). */
    public static function publicView(array $k, array $usage = []): array
    {
        $now = Util::now();
        $status = $k['revoked_at'] !== null ? 'revoked' : ($k['expires_at'] !== null && $k['expires_at'] <= $now ? 'expired' : 'active');

        return [
            'id' => $k['public_id'], 'name' => $k['name'], 'prefix' => $k['key_prefix'], 'status' => $status,
            'workspace' => $k['workspace_name'] ?? null, 'workspace_uuid' => $k['workspace_uuid'] ?? null, 'email' => $k['email'] ?? null,
            'rpm_limit' => $k['rpm_limit'] === null ? null : (int) $k['rpm_limit'],
            'monthly_token_limit' => $k['monthly_token_limit'] === null ? null : (int) $k['monthly_token_limit'],
            'allowed_models' => self::allowedIds($k),
            'last_used_at' => $k['last_used_at'], 'expires_at' => $k['expires_at'], 'revoked_at' => $k['revoked_at'], 'created_at' => $k['created_at'],
            'requests_month' => $usage['requests'] ?? 0, 'tokens_month' => $usage['tokens'] ?? 0, 'cost_month_micros' => $usage['cost_micros'] ?? 0,
        ];
    }
}
