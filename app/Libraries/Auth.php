<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Autentikasi berbasis session + baris user_sessions (manajemen perangkat).
 * - Session ID diregenerasi saat login / 2FA.
 * - auth_version menutup semua sesi lama saat kata sandi diganti/direset.
 * - Sesi perangkat dapat dicabut satu per satu.
 */
final class Auth
{
    private static ?array $user = null;
    private static bool $resolved = false;

    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }
        self::$resolved = true;
        $session = session();
        $uid = (int) $session->get('uid');
        $sid = (int) $session->get('sid');
        $token = (string) $session->get('stoken');
        if (! $uid || ! $sid || $token === '') {
            return null;
        }
        $db = db_connect();
        $row = $db->table('user_sessions s')
            ->select('s.id AS sid, s.token_hash, s.auth_version AS s_version, s.revoked_at, s.last_seen_at, u.*')
            ->join('users u', 'u.id = s.user_id')
            ->where('s.id', $sid)->where('s.user_id', $uid)
            ->get()->getRowArray();
        if (! $row || $row['revoked_at'] !== null || ! hash_equals($row['token_hash'], Util::hash($token))
            || (int) $row['active'] !== 1 || (int) $row['s_version'] !== (int) $row['auth_version'] || self::awaitingVerification($row)) {
            self::clearSession();

            return null;
        }
        if (time() - (int) $row['last_seen_at'] > 60) {
            $db->table('user_sessions')->where('id', $sid)->update(['last_seen_at' => time()]);
        }
        unset($row['token_hash'], $row['s_version'], $row['revoked_at'], $row['last_seen_at']);
        self::$user = $row;

        return $row;
    }

    public static function publicUser(?array $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id'                => (int) $user['id'],
            'email'             => $user['email'],
            'role'              => $user['role'],
            'auth_version'      => (int) $user['auth_version'],
            'email_verified_at' => $user['email_verified_at'],
            'has_password'      => (int) ($user['password_set'] ?? 1) === 1,
            'google_linked'     => ! empty($user['google_sub']),
            'role_label'        => Roles::LABELS[$user['role']] ?? $user['role'],
            'staff'             => Roles::isStaff($user),
            'staff_pages'       => Roles::pages($user),
            'gender'            => $user['gender'] ?? null,
            'country'           => $user['country'] ?? null,
            'province'          => $user['province'] ?? null,
            'province_code'     => $user['province_code'] ?? null,
            'city'              => $user['city'] ?? null,
            'city_code'         => $user['city_code'] ?? null,
            'avatar_url'        => Profile::avatarUrl($user),
            'profile_complete'  => Profile::isComplete($user),
            'profile_required'  => Profile::required($user),
        ];
    }

    public static function findByEmail(string $email): ?array
    {
        return db_connect()->table('users')->where('email', $email)->get()->getRowArray() ?: null;
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }

    public static function assertPasswordPolicy(string $password, string $email = ''): void
    {
        $min = config(ChatAI::class)->minPasswordLength;
        if (mb_strlen($password) < $min) {
            throw new ApiException('Kata sandi minimal ' . $min . ' karakter.', 422);
        }
        if (strlen($password) > 1024) {
            throw new ApiException('Kata sandi terlalu panjang.', 422);
        }
        if ($email !== '' && stripos($password, explode('@', $email)[0]) !== false && strlen(explode('@', $email)[0]) >= 4) {
            throw new ApiException('Kata sandi tidak boleh memuat nama email Anda.', 422);
        }
    }

    /** Membuat sesi perangkat baru setelah kredensial (dan 2FA) valid. */
    /** Verifikasi email wajib untuk pendaftaran manual baru (butuh layanan email agar tautan bisa dikirim). */
    public static function verificationEnforced(): bool
    {
        return (bool) Settings::get('auth.require_email_verification') && Mailer::configured();
    }

    /** Akun daftar manual yang belum memverifikasi email: belum boleh masuk. */
    public static function awaitingVerification(array $user): bool
    {
        return (int) ($user['verify_required'] ?? 0) === 1 && empty($user['email_verified_at']) && ($user['role'] ?? '') !== 'admin';
    }

    public static function completeLogin(array $user, string $outcome = 'success'): void
    {
        $session = session();
        $session->regenerate(true);
        $token = Util::token();
        $db = db_connect();
        $db->table('user_sessions')->insert([
            'user_id'      => $user['id'],
            'token_hash'   => Util::hash($token),
            'auth_version' => $user['auth_version'],
            'device'       => Util::userAgent(),
            'ip'           => Util::clientIp(),
            'created_at'   => time(),
            'last_seen_at' => time(),
        ]);
        $session->remove('pending_2fa');
        $session->set(['uid' => (int) $user['id'], 'sid' => (int) $db->insertID(), 'stoken' => $token]);
        Csrf::rotate();
        self::history((int) $user['id'], $user['email'], $outcome);
        self::$resolved = false;
    }

    public static function history(?int $userId, string $email, string $outcome): void
    {
        db_connect()->table('login_history')->insert([
            'user_id'    => $userId,
            'email'      => mb_substr($email, 0, 190),
            'outcome'    => $outcome,
            'device'     => Util::userAgent(),
            'ip'         => Util::clientIp(),
            'created_at' => time(),
        ]);
    }

    public static function logout(): void
    {
        $sid = (int) session()->get('sid');
        if ($sid) {
            db_connect()->table('user_sessions')->where('id', $sid)->where('revoked_at', null)->update(['revoked_at' => time()]);
        }
        self::clearSession();
    }

    public static function clearSession(): void
    {
        $session = session();
        $session->remove(['uid', 'sid', 'stoken', 'pending_2fa']);
        $session->regenerate(true);
        Csrf::rotate();
        self::$user = null;
        self::$resolved = true;
    }

    /** Naikkan auth_version (membatalkan semua sesi), opsional mempertahankan sesi saat ini. */
    public static function bumpVersion(int $userId, bool $keepCurrent): void
    {
        $db = db_connect();
        $db->table('users')->set('auth_version', 'auth_version + 1', false)->where('id', $userId)->update();
        $version = (int) $db->table('users')->select('auth_version')->where('id', $userId)->get()->getRow()->auth_version;
        $currentSid = $keepCurrent ? (int) session()->get('sid') : 0;
        $builder = $db->table('user_sessions')->where('user_id', $userId)->where('revoked_at', null);
        if ($currentSid) {
            $builder->where('id !=', $currentSid);
        }
        $builder->update(['revoked_at' => time()]);
        if ($currentSid) {
            $db->table('user_sessions')->where('id', $currentSid)->update(['auth_version' => $version]);
            $token = Util::token();
            $db->table('user_sessions')->where('id', $currentSid)->update(['token_hash' => Util::hash($token)]);
            session()->regenerate(true);
            session()->set('stoken', $token);
        }
        self::$resolved = false;
    }
}
