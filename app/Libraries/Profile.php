<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * Profil pengguna (1.25.0): jenis kelamin, negara, provinsi & kabupaten/kota tinggal, foto profil.
 * Data wilayah Indonesia: Kepmendagri No 300.2.2-2138 Tahun 2025 (38 provinsi, 514 kab/kota),
 * sumber github.com/cahyadsn/wilayah (MIT). Negara: daftar ISO 3166 dari ICU.
 */
final class Profile
{
    public const GENDERS = ['male' => 'Laki-laki', 'female' => 'Perempuan'];
    public const AVATAR_MAX_BYTES = 5 * 1024 * 1024;
    public const AVATAR_SIZE = 256;

    private static ?array $countries = null;
    private static ?array $provinces = null;

    /** @return array<string,string> kode ISO2 → nama negara (bahasa Indonesia) */
    public static function countries(): array
    {
        if (self::$countries === null) {
            self::$countries = [];
            foreach (json_decode((string) file_get_contents(APPPATH . 'Data/countries.json'), true) as [$code, $name]) {
                self::$countries[$code] = $name;
            }
        }

        return self::$countries;
    }

    /** @return list<array{code:string,name:string,cities:list<array{0:string,1:string}>}> */
    public static function provinces(): array
    {
        return self::$provinces ??= json_decode((string) file_get_contents(APPPATH . 'Data/wilayah_id.json'), true);
    }

    /** Data untuk formulir: negara + provinsi/kab-kota Indonesia. */
    public static function regions(): array
    {
        $countries = [];
        foreach (self::countries() as $code => $name) {
            $countries[] = [$code, $name];
        }

        return ['countries' => $countries, 'provinces' => self::provinces(), 'genders' => self::GENDERS];
    }

    /** Profil sudah lengkap (wajib untuk memakai layanan). */
    public static function isComplete(?array $user): bool
    {
        return $user !== null && ! empty($user['gender']) && ! empty($user['country']) && trim((string) ($user['province'] ?? '')) !== '' && trim((string) ($user['city'] ?? '')) !== '';
    }

    /** Admin tidak wajib mengisi profil (akun teknis, mis. dibuat lewat CLI). */
    public static function required(?array $user): bool
    {
        return $user !== null && $user['role'] !== 'admin' && ! self::isComplete($user);
    }

    /**
     * Validasi & normalisasi isian profil.
     * @return array<string,?string> kolom users yang siap disimpan
     */
    public static function validate(array $in): array
    {
        $gender = (string) ($in['gender'] ?? '');
        if (! isset(self::GENDERS[$gender])) {
            throw new ApiException('Pilih jenis kelamin.', 422, ['field' => 'gender']);
        }
        $country = strtoupper(trim((string) ($in['country'] ?? '')));
        if (! isset(self::countries()[$country])) {
            throw new ApiException('Pilih negara tempat tinggal.', 422, ['field' => 'country']);
        }
        if ($country === 'ID') {
            $pcode = preg_replace('/\D/', '', (string) ($in['province_code'] ?? ''));
            $ccode = preg_replace('/\D/', '', (string) ($in['city_code'] ?? ''));
            $prov = null;
            foreach (self::provinces() as $p) {
                if ($p['code'] === $pcode) {
                    $prov = $p;
                    break;
                }
            }
            if (! $prov) {
                throw new ApiException('Pilih provinsi tempat tinggal.', 422, ['field' => 'province_code']);
            }
            $city = null;
            foreach ($prov['cities'] as [$code, $name]) {
                if ($code === $ccode) {
                    $city = $name;
                    break;
                }
            }
            if ($city === null) {
                throw new ApiException('Pilih kabupaten/kota tempat tinggal di ' . $prov['name'] . '.', 422, ['field' => 'city_code']);
            }

            return ['gender' => $gender, 'country' => 'ID', 'province' => $prov['name'], 'province_code' => $pcode, 'city' => $city, 'city_code' => $ccode];
        }
        $province = self::cleanText($in['province'] ?? '', 100);
        $city = self::cleanText($in['city'] ?? '', 120);
        if ($province === '') {
            throw new ApiException('Isi provinsi/negara bagian tempat tinggal.', 422, ['field' => 'province']);
        }
        if ($city === '') {
            throw new ApiException('Isi kota/kabupaten tempat tinggal.', 422, ['field' => 'city']);
        }

        return ['gender' => $gender, 'country' => $country, 'province' => $province, 'province_code' => null, 'city' => $city, 'city_code' => null];
    }

    /** Simpan isian profil; tandai lengkap pada pengisian pertama. */
    public static function save(int $userId, array $in): array
    {
        $data = self::validate($in);
        $db = db_connect();
        $row = $db->table('users')->select('profile_completed_at')->where('id', $userId)->get()->getRowArray();
        $data['updated_at'] = Util::now();
        if (empty($row['profile_completed_at'])) {
            $data['profile_completed_at'] = Util::now();
        }
        $db->table('users')->where('id', $userId)->update($data);

        return $data;
    }

    public static function avatarUrl(?array $user): ?string
    {
        if (! $user || empty($user['avatar'])) {
            return null;
        }

        return '/?action=avatar&id=' . (int) $user['id'] . '&v=' . substr(hash('sha256', (string) $user['avatar']), 0, 10);
    }

    /**
     * Foto profil: JPG/PNG/WebP ≤ 5 MB, didekode ulang dengan GD (membuang metadata/EXIF & isi tersembunyi),
     * dipotong persegi di tengah lalu disimpan 256×256 WebP di folder pribadi akun.
     */
    public static function saveAvatar(array $user, UploadedFile $file): string
    {
        if (! $file->isValid()) {
            throw new ApiException('Unggahan foto gagal. Coba lagi.', 422);
        }
        if ($file->getSize() > self::AVATAR_MAX_BYTES) {
            throw new ApiException('Ukuran foto maksimal 5 MB.', 413);
        }
        $info = @getimagesize($file->getTempName());
        $types = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'];
        if (! $info || ! isset($types[$info[2]])) {
            throw new ApiException('Foto harus berupa gambar JPG, PNG, atau WebP.', 422);
        }
        [$w, $h] = $info;
        if ($w < 64 || $h < 64) {
            throw new ApiException('Foto terlalu kecil (minimal 64×64 piksel).', 422);
        }
        if ($w * $h > 40_000_000) {
            throw new ApiException('Resolusi foto terlalu besar (maksimal 40 megapiksel).', 422);
        }
        $src = @$types[$info[2]]($file->getTempName());
        if (! $src) {
            throw new ApiException('Foto tidak dapat dibaca. Gunakan file gambar lain.', 422);
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $src = self::orient($src, $file->getTempName());
            [$w, $h] = [imagesx($src), imagesy($src)];
        }
        $side = min($w, $h);
        $out = imagecreatetruecolor(self::AVATAR_SIZE, self::AVATAR_SIZE);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        imagecopyresampled($out, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), self::AVATAR_SIZE, self::AVATAR_SIZE, $side, $side);
        imagedestroy($src);

        $uid = (int) $user['id'];
        $name = 'avatar-' . bin2hex(random_bytes(8)) . '.webp';
        $path = UserStorage::dir($uid, 'profile') . DIRECTORY_SEPARATOR . $name;
        if (! imagewebp($out, $path, 86)) {
            imagedestroy($out);
            throw new ApiException('Foto gagal disimpan.', 500);
        }
        imagedestroy($out);
        if (! empty($user['avatar'])) {
            UserStorage::delete($uid, 'profile', (string) $user['avatar']);
        }
        db_connect()->table('users')->where('id', $uid)->update(['avatar' => $name, 'avatar_updated_at' => Util::now()]);

        return $name;
    }

    public static function deleteAvatar(array $user): void
    {
        if (! empty($user['avatar'])) {
            UserStorage::delete((int) $user['id'], 'profile', (string) $user['avatar']);
        }
        db_connect()->table('users')->where('id', $user['id'])->update(['avatar' => null, 'avatar_updated_at' => Util::now()]);
    }

    /** Boleh melihat foto profil: diri sendiri, staf/admin, atau sesama anggota workspace. */
    public static function canView(array $viewer, int $ownerId): bool
    {
        if ((int) $viewer['id'] === $ownerId || Roles::isStaff($viewer)) {
            return true;
        }

        return db_connect()->table('workspace_members a')->join('workspace_members b', 'b.workspace_id = a.workspace_id')
            ->where('a.user_id', $viewer['id'])->where('b.user_id', $ownerId)->countAllResults() > 0;
    }

    /** Ringkasan untuk ditampilkan (mis. "Laki-laki · Kota Medan, Sumatera Utara, Indonesia"). */
    public static function summary(array $user): string
    {
        if (! self::isComplete($user)) {
            return '';
        }

        return (self::GENDERS[$user['gender']] ?? '') . ' · ' . $user['city'] . ', ' . $user['province'] . ', ' . (self::countries()[$user['country']] ?? $user['country']);
    }

    private static function cleanText(mixed $v, int $max): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\P{C}]/u', '', (string) $v) ?? '') ?? '');

        return mb_substr(strip_tags($s), 0, $max);
    }

    /** Putar foto JPEG sesuai orientasi EXIF dari kamera ponsel. */
    private static function orient(\GdImage $img, string $path): \GdImage
    {
        $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($angle) {
            $r = imagerotate($img, $angle, 0);
            if ($r) {
                imagedestroy($img);

                return $r;
            }
        }

        return $img;
    }
}
