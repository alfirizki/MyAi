<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Auth;
use App\Libraries\Workspaces;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;

/** Basis handler API: akses input JSON, pengguna, workspace aktif. */
abstract class BaseApi
{
    protected BaseConnection $db;

    public function __construct(protected IncomingRequest $request, protected array $input)
    {
        $this->db = db_connect();
    }

    protected function str(string $key, int $max = 10000): string
    {
        $value = $this->input[$key] ?? '';
        if (! is_scalar($value)) {
            throw new ApiException('Input "' . $key . '" tidak valid.', 422);
        }
        $value = (string) $value;
        if (mb_strlen($value) > $max) {
            throw new ApiException('Input "' . $key . '" terlalu panjang.', 422);
        }

        return $value;
    }

    protected function int(string $key, ?int $default = null): ?int
    {
        $value = $this->input[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (! is_numeric($value) || (int) $value != $value) {
            throw new ApiException('Input "' . $key . '" harus bilangan bulat.', 422);
        }

        return (int) $value;
    }

    protected function bool(string $key): ?bool
    {
        if (! array_key_exists($key, $this->input)) {
            return null;
        }

        return filter_var($this->input[$key], FILTER_VALIDATE_BOOL);
    }

    protected function user(): array
    {
        $user = Auth::user();
        if (! $user) {
            throw new ApiException('Silakan masuk terlebih dahulu.', 401);
        }

        return $user;
    }

    protected function workspace(): array
    {
        return Workspaces::current($this->user());
    }

    protected function requirePassword(array $user, string $password): void
    {
        if ((int) ($user['password_set'] ?? 1) === 0) {
            throw new ApiException('Akun ini masuk dengan Google dan belum punya kata sandi. Buat kata sandi dulu di Akun → Keamanan.', 403);
        }
        if ($password === '' || ! password_verify($password, $user['password_hash'])) {
            throw new ApiException('Kata sandi saat ini salah.', 403);
        }
    }
}
