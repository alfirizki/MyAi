<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Auth;
use App\Libraries\Csrf;
use App\Libraries\Mailer;
use App\Libraries\RateLimiter;
use App\Libraries\Totp;
use App\Libraries\Util;
use App\Libraries\Workspaces;
use Config\ChatAI;

/** Registrasi, login (+2FA), logout, kata sandi, verifikasi email. */
class AuthApi extends BaseApi
{
    public function session(): array
    {
        return ['csrf' => Csrf::token(), 'user' => Auth::publicUser(Auth::user()),
            'app' => ['name' => \App\Libraries\Util::appName(), 'version' => \App\Libraries\Version::current(), 'registration_open' => (bool) \App\Libraries\Settings::get('app.registration_open'),
                'google_login' => \App\Libraries\GoogleAuth::configured(), 'captcha_site_key' => \App\Libraries\Captcha::siteKey(), 'referral' => \App\Libraries\Referrals::enabled(),
                'voice' => (bool) \App\Libraries\Settings::get('ai.voice_enabled'), 'memory' => (bool) \App\Libraries\Settings::get('ai.memory_enabled'),
                'cookie_banner' => (bool) \App\Libraries\Settings::get('privacy.cookie_banner'), 'cookie_text' => (string) \App\Libraries\Settings::get('privacy.cookie_text')]];
    }

    public function mailStatus(): array
    {
        return Mailer::status();
    }

    public function login(): array
    {
        $email = Util::normalizeEmail($this->str('email', 190));
        $password = $this->str('password', 1024);
        RateLimiter::hit('login', Util::clientIp() . '|' . $email);
        \App\Libraries\Captcha::check($this->input, 'login');
        $user = Auth::findByEmail($email);
        if (! $user || ! password_verify($password, $user['password_hash'])) {
            if (! $user) {
                password_verify($password, '$2y$10$usesomesillystringforsaltuhKQbJbXl3Q7u7W5f5p8jJ9GdJbVg2'); // samakan waktu respons
            }
            Auth::history($user['id'] ?? null, $email, 'failed');
            throw new ApiException('Email atau kata sandi salah.', 401);
        }
        if ((int) $user['active'] !== 1) {
            Auth::history((int) $user['id'], $email, 'locked');
            throw new ApiException('Akun dinonaktifkan. Hubungi admin.', 403);
        }
        if (Auth::awaitingVerification($user)) {
            Auth::history((int) $user['id'], $email, 'failed');
            throw new ApiException('Email belum diverifikasi. Buka tautan verifikasi yang kami kirim ke ' . $user['email'] . ' untuk mengaktifkan akun.', 403, ['code' => 'email_unverified', 'email' => $user['email']]);
        }
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        if (password_needs_rehash($user['password_hash'], $algo)) {
            $this->db->table('users')->where('id', $user['id'])->update(['password_hash' => Auth::hashPassword($password)]);
            $user['password_hash'] = Auth::hashPassword($password);
        }
        if ((int) $user['totp_enabled'] === 1) {
            session()->regenerate(true);
            session()->set('pending_2fa', ['uid' => (int) $user['id'], 'exp' => time() + 300]);

            return ['ok' => true, 'two_factor_required' => true, 'csrf' => Csrf::rotate()];
        }
        Auth::completeLogin($user);

        return ['ok' => true, 'csrf' => Csrf::token()];
    }

    public function totpChallenge(): array
    {
        $pending = session()->get('pending_2fa');
        if (! is_array($pending) || ($pending['exp'] ?? 0) < time()) {
            session()->remove('pending_2fa');
            throw new ApiException('Sesi verifikasi kedaluwarsa. Silakan masuk ulang.', 401);
        }
        RateLimiter::hit('totp', Util::clientIp() . '|' . $pending['uid']);
        $user = $this->db->table('users')->where('id', $pending['uid'])->get()->getRowArray();
        if (! $user || (int) $user['active'] !== 1) {
            throw new ApiException('Akun tidak tersedia.', 403);
        }
        if (! SecurityApi::verifySecondFactor($user, trim($this->str('code', 64)))) {
            Auth::history((int) $user['id'], $user['email'], 'two_factor_failed');
            throw new ApiException('Kode verifikasi salah atau sudah dipakai.', 401);
        }
        Auth::completeLogin($user);

        return ['ok' => true, 'csrf' => Csrf::token()];
    }

    public function register(): array
    {
        $email = Util::normalizeEmail($this->str('email', 190));
        $password = $this->str('password', 1024);
        RateLimiter::hit('register', Util::clientIp());
        if (! \App\Libraries\Settings::get('app.registration_open')) {
            throw new ApiException('Pendaftaran publik sedang ditutup. Hubungi admin untuk undangan.', 403);
        }
        \App\Libraries\Captcha::check($this->input, 'register');
        if (! Util::validEmail($email)) {
            throw new ApiException('Format email tidak valid.', 422);
        }
        if (\App\Libraries\Captcha::disposable($email)) {
            throw new ApiException('Gunakan alamat email tetap, bukan email sekali pakai.', 422);
        }
        Auth::assertPasswordPolicy($password, $email);
        if (Auth::findByEmail($email)) {
            throw new ApiException('Email sudah terdaftar. Silakan masuk.', 409);
        }
        $mustVerify = Auth::verificationEnforced();
        $this->db->transStart();
        $this->db->table('users')->insert([
            'email' => $email, 'password_hash' => Auth::hashPassword($password), 'role' => 'user', 'active' => 1,
            'auth_version' => 1, 'verify_required' => $mustVerify ? 1 : 0, 'created_at' => Util::now(), 'updated_at' => Util::now(),
        ]);
        $id = (int) $this->db->insertID();
        $ws = Workspaces::create($id, 'Workspace ' . explode('@', $email)[0]);
        $this->db->table('users')->where('id', $id)->update(['current_workspace_id' => $ws['id']]);
        $this->db->transComplete();
        \App\Libraries\Referrals::attach($id, $this->str('ref', 16) ?: (string) ($_COOKIE['chatai_ref'] ?? ''));
        $user = $this->db->table('users')->where('id', $id)->get()->getRowArray();
        if ($mustVerify) {
            // Akun baru aktif setelah email diverifikasi: kirim tautan, jangan login dulu.
            $this->sendToken($user, 'verify');
            Auth::history($id, $email, 'registered');

            return ['ok' => true, 'verification_required' => true, 'email' => $email, 'csrf' => Csrf::token()];
        }
        Auth::completeLogin($user, 'registered');
        if (Mailer::configured()) {
            $this->sendToken($user, 'verify');
        }

        return ['ok' => true, 'csrf' => Csrf::token()];
    }

    public function logout(): array
    {
        Auth::logout();

        return ['ok' => true, 'csrf' => Csrf::token()];
    }

    public function passwordChange(): array
    {
        $user = $this->user();
        $firstPassword = (int) ($user['password_set'] ?? 1) === 0; // akun dari Google: buat kata sandi pertama
        if (! $firstPassword) {
            $this->requirePassword($user, $this->str('current_password', 1024));
        }
        $new = $this->str('new_password', 1024);
        Auth::assertPasswordPolicy($new, $user['email']);
        if (password_verify($new, $user['password_hash'])) {
            throw new ApiException('Kata sandi baru harus berbeda dari yang lama.', 422);
        }
        $this->db->table('users')->where('id', $user['id'])->update(['password_hash' => Auth::hashPassword($new), 'password_set' => 1, 'updated_at' => Util::now()]);
        Auth::bumpVersion((int) $user['id'], true);
        if (Mailer::configured()) {
            \App\Libraries\EmailTemplates::send($user['email'], 'password_changed', ['email' => $user['email']]);
        }

        return ['ok' => true, 'csrf' => Csrf::rotate()];
    }

    public function passwordResetRequest(): array
    {
        $email = Util::normalizeEmail($this->str('email', 190));
        RateLimiter::hit('password_reset', Util::clientIp());
        \App\Libraries\Captcha::check($this->input, 'password_reset');
        if (! Mailer::configured()) {
            throw new ApiException('Layanan email belum dikonfigurasi.', 503);
        }
        $user = Auth::findByEmail($email);
        if ($user && (int) $user['active'] === 1) {
            $this->sendToken($user, 'reset');
        }

        return ['ok' => true, 'message' => 'Jika email terdaftar, tautan reset kata sandi telah dikirim. Periksa kotak masuk Anda.'];
    }

    public function passwordReset(): array
    {
        $row = $this->consumeToken('reset');
        $user = $this->db->table('users')->where('id', $row['user_id'])->get()->getRowArray();
        $new = $this->str('new_password', 1024);
        Auth::assertPasswordPolicy($new, $user['email']);
        $this->db->table('users')->where('id', $user['id'])->update(['password_hash' => Auth::hashPassword($new), 'password_set' => 1, 'updated_at' => Util::now()]);
        $this->db->table('email_tokens')->where('id', $row['id'])->update(['used_at' => Util::now()]);
        Auth::bumpVersion((int) $user['id'], false);

        return ['ok' => true];
    }

    public function emailVerifyRequest(): array
    {
        $user = $this->user();
        RateLimiter::hit('password_reset', 'verify|' . $user['id']);
        if (! Mailer::configured()) {
            throw new ApiException('Layanan email belum dikonfigurasi.', 503);
        }
        if ($user['email_verified_at']) {
            return ['ok' => true, 'message' => 'Email sudah terverifikasi.'];
        }
        $this->sendToken($user, 'verify');

        return ['ok' => true, 'message' => 'Tautan verifikasi dikirim ke ' . $user['email'] . '.'];
    }

    /** Kirim ulang tautan verifikasi tanpa login (jawaban selalu sama agar email terdaftar tidak bisa ditebak). */
    public function emailVerifyResend(): array
    {
        $email = Util::normalizeEmail($this->str('email', 190));
        RateLimiter::hit('password_reset', Util::clientIp() . '|verify|' . $email);
        $user = Util::validEmail($email) ? Auth::findByEmail($email) : null;
        if ($user && (int) $user['active'] === 1 && Auth::awaitingVerification($user)) {
            $this->sendToken($user, 'verify');
        }

        return ['ok' => true, 'message' => 'Bila akun tersebut menunggu verifikasi, tautan baru telah dikirim. Periksa juga folder spam.'];
    }

    public function emailVerify(): array
    {
        $row = $this->consumeToken('verify');
        $this->db->table('users')->where('id', $row['user_id'])->update(['email_verified_at' => Util::now()]);
        $this->db->table('email_tokens')->where('id', $row['id'])->update(['used_at' => Util::now()]);

        return ['ok' => true];
    }

    private function sendToken(array $user, string $type): void
    {
        $cfg = config(ChatAI::class);
        $token = Util::token();
        $this->db->table('email_tokens')->where(['user_id' => $user['id'], 'type' => $type, 'used_at' => null])->delete();
        $this->db->table('email_tokens')->insert([
            'user_id' => $user['id'], 'type' => $type, 'token_hash' => Util::hash($token),
            'expires_at' => Util::now($type === 'reset' ? $cfg->resetTokenTtl : $cfg->verifyTokenTtl), 'created_at' => Util::now(),
        ]);
        $link = rtrim(base_url(), '/') . '/#' . $type . '=' . $token;
        if ($type === 'reset') {
            \App\Libraries\EmailTemplates::send($user['email'], 'password_reset', ['email' => $user['email'], 'link' => $link]);
        } else {
            \App\Libraries\EmailTemplates::send($user['email'], 'verify_email', ['email' => $user['email'], 'link' => $link]);
        }
    }

    private function consumeToken(string $type): array
    {
        $token = $this->str('token', 64);
        if (! preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new ApiException('Tautan tidak valid.', 422);
        }
        $row = $this->db->table('email_tokens')->where(['token_hash' => Util::hash($token), 'type' => $type])->get()->getRowArray();
        if (! $row || $row['used_at'] !== null || $row['expires_at'] < Util::now()) {
            throw new ApiException('Tautan tidak valid, sudah dipakai, atau kedaluwarsa.', 410);
        }

        return $row;
    }
}
