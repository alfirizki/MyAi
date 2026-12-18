<?php

namespace App\Controllers;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Auth;
use App\Libraries\GoogleAuth;
use App\Libraries\RateLimiter;
use App\Libraries\Util;
use CodeIgniter\HTTP\ResponseInterface;

/** GET /auth/google → Google; GET /auth/google/callback → masuk/daftar lalu kembali ke aplikasi. */
class GoogleLogin extends BaseController
{
    private function back(string $hash): ResponseInterface
    {
        return $this->response->setHeader('Cache-Control', 'no-store')->redirect(rtrim(base_url(), '/') . '/' . $hash);
    }

    private function fail(string $message): ResponseInterface
    {
        return $this->back('masuk#google_error=' . rawurlencode($message));
    }

    public function start(): ResponseInterface
    {
        if (! GoogleAuth::configured()) {
            return $this->fail('Login Google belum diaktifkan oleh admin.');
        }
        try {
            RateLimiter::hit('login', Util::clientIp() . '|google');
        } catch (ApiException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->response->setHeader('Cache-Control', 'no-store')->redirect(GoogleAuth::authorizationUrl());
    }

    public function callback(): ResponseInterface
    {
        if (! GoogleAuth::configured()) {
            return $this->fail('Login Google belum diaktifkan oleh admin.');
        }
        $error = (string) $this->request->getGet('error');
        if ($error !== '') {
            return $this->fail($error === 'access_denied' ? 'Login Google dibatalkan.' : 'Google mengembalikan galat: ' . mb_substr($error, 0, 60));
        }
        try {
            $identity = GoogleAuth::handleCallback((string) $this->request->getGet('state'), (string) $this->request->getGet('code'));
            ['user' => $user, 'created' => $created] = GoogleAuth::resolveUser($identity);
            if ((int) $user['active'] !== 1) {
                Auth::history((int) $user['id'], $user['email'], 'locked');

                return $this->fail('Akun dinonaktifkan. Hubungi admin.');
            }
            if ((int) $user['totp_enabled'] === 1) {
                session()->regenerate(true);
                session()->set('pending_2fa', ['uid' => (int) $user['id'], 'exp' => time() + 300]);

                return $this->back('masuk#google=2fa');
            }
            Auth::completeLogin($user, $created ? 'registered' : 'google');
            if ($created) {
                Audit::log((int) $user['id'], 'auth.google_register', 'user', (int) $user['id'], []);
            }

            return $this->back($created ? '#welcome' : '');
        } catch (ApiException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            log_message('error', '[google] {e}', ['e' => $e->getMessage()]);

            return $this->fail('Login Google gagal. Coba lagi.');
        }
    }
}
