<?php

namespace App\Libraries;

/**
 * Masuk dengan Google (OAuth 2.0 Authorization Code + PKCE, OpenID Connect).
 *
 * ID token diterima langsung dari endpoint token Google lewat TLS (bukan dari browser),
 * sehingga sesuai OIDC Core §3.1.3.7 tanda tangannya tidak perlu diverifikasi ulang;
 * klaim iss, aud, exp, nonce, dan email_verified tetap diperiksa.
 */
final class GoogleAuth
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const SESSION_KEY = 'google_oauth';

    public static function configured(): bool
    {
        return self::clientId() !== '' && (string) Settings::get('auth.google_client_secret') !== '';
    }

    private static function clientId(): string
    {
        return trim((string) Settings::get('auth.google_client_id'));
    }

    public static function redirectUri(): string
    {
        return rtrim(base_url(), '/') . '/auth/google/callback';
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** URL tujuan untuk memulai login; state, nonce, dan PKCE verifier disimpan di sesi. */
    public static function authorizationUrl(): string
    {
        $state = Util::token(24);
        $nonce = Util::token(24);
        $verifier = self::b64url(random_bytes(48));
        session()->set(self::SESSION_KEY, ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'exp' => time() + 600]);

        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => self::clientId(), 'redirect_uri' => self::redirectUri(), 'response_type' => 'code',
            'scope' => 'openid email profile', 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Tukar kode otorisasi → klaim identitas yang sudah divalidasi.
     * @return array{sub:string, email:string, name:string}
     */
    public static function handleCallback(string $state, string $code): array
    {
        $saved = session()->get(self::SESSION_KEY);
        session()->remove(self::SESSION_KEY); // sekali pakai
        if (! is_array($saved) || ($saved['exp'] ?? 0) < time() || $state === '' || ! hash_equals((string) $saved['state'], $state)) {
            throw new ApiException('Sesi login Google kedaluwarsa atau tidak valid. Coba lagi.', 400);
        }
        if ($code === '' || strlen($code) > 2048) {
            throw new ApiException('Kode otorisasi Google tidak valid.', 400);
        }
        $cfg = config(\Config\ChatAI::class);
        $res = SafeHttp::send('POST', $cfg->googleTokenUrl, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
            'code' => $code, 'client_id' => self::clientId(), 'client_secret' => (string) Settings::get('auth.google_client_secret'),
            'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code', 'code_verifier' => $saved['verifier'],
        ]), 15, $cfg->allowPrivateProviderHosts, null, 'http.google_token');
        $json = json_decode($res['body'], true);
        if ($res['status'] !== 200 || ! is_array($json) || empty($json['id_token'])) {
            log_message('warning', '[google] token gagal: HTTP {s} {e}', ['s' => $res['status'], 'e' => is_array($json) ? ($json['error'] ?? '') : '']);
            throw new ApiException('Google menolak permintaan login. Periksa Client ID/Secret dan Redirect URI.', 502);
        }
        $parts = explode('.', (string) $json['id_token']);
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        if (! is_array($claims)) {
            throw new ApiException('ID token Google tidak valid.', 502);
        }
        $issOk = in_array($claims['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true);
        $audOk = ($claims['aud'] ?? '') === self::clientId();
        $timeOk = (int) ($claims['exp'] ?? 0) > time() - 60 && (int) ($claims['iat'] ?? 0) < time() + 300;
        $nonceOk = isset($claims['nonce']) && hash_equals((string) $saved['nonce'], (string) $claims['nonce']);
        if (! $issOk || ! $audOk || ! $timeOk || ! $nonceOk || ! preg_match('/^\d{1,64}$/', (string) ($claims['sub'] ?? ''))) {
            throw new ApiException('ID token Google gagal diverifikasi.', 400);
        }
        $email = Util::normalizeEmail((string) ($claims['email'] ?? ''));
        if (! Util::validEmail($email) || ($claims['email_verified'] ?? false) !== true) {
            throw new ApiException('Email akun Google belum terverifikasi.', 403);
        }

        return ['sub' => (string) $claims['sub'], 'email' => $email, 'name' => mb_substr((string) ($claims['name'] ?? ''), 0, 120)];
    }

    /**
     * Cari / tautkan / buat pengguna dari identitas Google.
     * @return array{user:array, created:bool}
     */
    public static function resolveUser(array $id): array
    {
        $db = db_connect();
        $user = $db->table('users')->where('google_sub', $id['sub'])->get()->getRowArray();
        if ($user) {
            return ['user' => $user, 'created' => false];
        }
        $user = Auth::findByEmail($id['email']);
        if ($user) {
            if ($user['google_sub'] !== null && $user['google_sub'] !== $id['sub']) {
                throw new ApiException('Email ini sudah tertaut ke akun Google lain.', 409);
            }
            // Email sudah diverifikasi Google → aman ditautkan ke akun yang ada.
            $db->table('users')->where('id', $user['id'])->update(['google_sub' => $id['sub'], 'email_verified_at' => $user['email_verified_at'] ?? Util::now(), 'updated_at' => Util::now()]);
            Audit::log((int) $user['id'], 'auth.google_link', 'user', (int) $user['id'], []);

            return ['user' => $db->table('users')->where('id', $user['id'])->get()->getRowArray(), 'created' => false];
        }
        if (! Settings::get('app.registration_open')) {
            throw new ApiException('Pendaftaran akun baru sedang ditutup. Hubungi admin untuk undangan.', 403);
        }
        $db->transStart();
        $db->table('users')->insert([
            'email' => $id['email'], 'password_hash' => Auth::hashPassword(Util::token(32)), 'google_sub' => $id['sub'], 'password_set' => 0,
            'role' => 'user', 'active' => 1, 'auth_version' => 1, 'email_verified_at' => Util::now(), 'created_at' => Util::now(), 'updated_at' => Util::now(),
        ]);
        $uid = (int) $db->insertID();
        $ws = Workspaces::create($uid, 'Workspace ' . ($id['name'] !== '' ? $id['name'] : explode('@', $id['email'])[0]));
        $db->table('users')->where('id', $uid)->update(['current_workspace_id' => $ws['id']]);
        $db->transComplete();
        Referrals::attach($uid, (string) ($_COOKIE['chatai_ref'] ?? ''));

        return ['user' => $db->table('users')->where('id', $uid)->get()->getRowArray(), 'created' => true];
    }
}
