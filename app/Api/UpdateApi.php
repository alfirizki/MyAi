<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\RateLimiter;
use App\Libraries\Updater;

/** Pembaruan aplikasi dari GitHub (khusus admin). */
class UpdateApi extends BaseApi
{
    public function status(): array
    {
        $this->user();

        return Updater::status((bool) $this->bool('auto'));
    }

    public function check(): array
    {
        $admin = $this->user();
        RateLimiter::hit('update_check', (string) $admin['id']);
        Updater::check();

        return Updater::status();
    }

    public function apply(): array
    {
        $admin = $this->user();
        $this->requirePassword($admin, $this->str('current_password', 1024));
        RateLimiter::hit('admin_ops', (string) $admin['id']);
        $job = Updater::prepare((int) $admin['id'], 'admin');
        Audit::log((int) $admin['id'], 'app_update_start', 'system', null, ['to' => Updater::state()['job']['to'] ?? null]);
        $background = function_exists('fastcgi_finish_request');
        // Jalankan setelah respons terkirim (PHP-FPM). Tanpa FPM, berjalan sebelum respons selesai (sinkron).
        register_shutdown_function(static function () use ($job, $background) {
            if ($background) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                fastcgi_finish_request();
            }
            $job();
        });

        return ['ok' => true, 'started' => true, 'background' => $background, 'job' => Updater::state()['job'] ?? null];
    }

    public function rollback(): array
    {
        $admin = $this->user();
        $this->requirePassword($admin, $this->str('current_password', 1024));
        RateLimiter::hit('admin_ops', (string) $admin['id']);
        $id = $this->str('snapshot', 80);
        if ($id === '') {
            throw new ApiException('Pilih snapshot.', 422);
        }

        return Updater::rollback($id, (int) $admin['id']) + ['status' => Updater::status()];
    }

    public function mark(): array
    {
        $admin = $this->user();
        Updater::markInstalled(strtolower(trim($this->str('sha', 64))), (int) $admin['id']);

        return Updater::status();
    }
}
