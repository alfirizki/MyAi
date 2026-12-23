<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\Auth;
use App\Libraries\Mailer;
use App\Libraries\Profile;
use App\Libraries\UserStorage;
use App\Libraries\Util;
use CodeIgniter\HTTP\ResponseInterface;

/** Profil pengguna: data wajib, foto profil, dan ganti email oleh admin (1.25.0). */
final class ProfileApi extends BaseApi
{
    public function regions(): array
    {
        return Profile::regions();
    }

    public function update(): array
    {
        $u = $this->user();
        Profile::save((int) $u['id'], $this->input);

        return ['ok' => true, 'user' => $this->fresh((int) $u['id'])];
    }

    public function avatarUpload(): array
    {
        $u = $this->user();
        $file = $this->request->getFile('avatar');
        if (! $file) {
            throw new ApiException('Pilih foto terlebih dahulu.', 422);
        }
        Profile::saveAvatar($u, $file);

        return ['ok' => true, 'user' => $this->fresh((int) $u['id'])];
    }

    public function avatarDelete(): array
    {
        $u = $this->user();
        Profile::deleteAvatar($u);

        return ['ok' => true, 'user' => $this->fresh((int) $u['id'])];
    }

    /** GET ?action=avatar&id=N — gambar foto profil (hanya untuk diri sendiri, staf, atau sesama anggota workspace). */
    public function avatar(): ResponseInterface
    {
        $viewer = $this->user();
        $id = (int) $this->int('id', 0);
        if ($id <= 0 || ! Profile::canView($viewer, $id)) {
            throw new ApiException('Tidak ditemukan.', 404);
        }
        $row = $this->db->table('users')->select('avatar')->where('id', $id)->get()->getRowArray();
        $path = ! empty($row['avatar']) ? UserStorage::path($id, 'profile', (string) $row['avatar']) : null;
        if (! $path || ! is_file($path)) {
            throw new ApiException('Tidak ditemukan.', 404);
        }

        return service('response')->setHeader('Content-Type', 'image/webp')
            ->setHeader('Content-Length', (string) filesize($path))
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Content-Security-Policy', "default-src 'none'")
            ->setHeader('Cache-Control', 'private, max-age=604800, immutable')
            ->setBody((string) file_get_contents($path));
    }

    /** Admin mengganti email pengguna. Pengguna sendiri tidak dapat mengganti email. */
    public function adminEmail(): array
    {
        $admin = $this->user();
        $id = (int) $this->int('id', 0);
        $email = Util::normalizeEmail($this->input['email'] ?? '');
        $target = $this->db->table('users')->where('id', $id)->get()->getRowArray();
        if (! $target) {
            throw new ApiException('Pengguna tidak ditemukan.', 404);
        }
        if (! Util::validEmail($email)) {
            throw new ApiException('Alamat email tidak valid.', 422, ['field' => 'email']);
        }
        if ($email === $target['email']) {
            throw new ApiException('Email baru sama dengan email saat ini.', 422, ['field' => 'email']);
        }
        if ($this->db->table('users')->where('email', $email)->where('id !=', $id)->countAllResults()) {
            throw new ApiException('Email sudah dipakai akun lain.', 409, ['field' => 'email']);
        }
        $this->requirePassword($admin, (string) ($this->input['password'] ?? ''));
        $old = $target['email'];
        // Email baru belum dibuktikan pemiliknya: status verifikasi diulang dan token email lama dibatalkan.
        $this->db->table('users')->where('id', $id)->update(['email' => $email, 'email_verified_at' => null, 'updated_at' => Util::now()]);
        if ($this->db->tableExists('email_tokens')) {
            $this->db->table('email_tokens')->where('user_id', $id)->where('used_at IS NULL')->update(['used_at' => Util::now()]);
        }
        Audit::log((int) $admin['id'], 'admin.user_email_changed', 'user', $id, ['old' => $old, 'new' => $email]);
        if (Mailer::configured()) {
            $app = Util::appName();
            $body = "Halo,\n\nAlamat email akun {$app} Anda telah diubah oleh administrator dari {$old} menjadi {$email}.\n\n"
                . "Mulai sekarang, masuk memakai {$email}. Bila Anda tidak meminta perubahan ini, segera hubungi tim dukungan {$app}.";
            Mailer::send($old, 'Email akun ' . $app . ' diubah', $body);
            Mailer::send($email, 'Email akun ' . $app . ' diubah', $body);
        }

        return ['ok' => true, 'email' => $email];
    }

    private function fresh(int $id): ?array
    {
        return Auth::publicUser($this->db->table('users')->where('id', $id)->get()->getRowArray() ?: null);
    }
}
