<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Auth;
use App\Libraries\Csrf;
use App\Libraries\Secrets;
use App\Libraries\Totp;
use App\Libraries\Util;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use CodeIgniter\HTTP\ResponseInterface;
use Config\ChatAI;

/** 2FA, sesi perangkat, riwayat login, ekspor & hapus akun. */
class SecurityApi extends BaseApi
{
    /** Verifikasi kode TOTP (anti-replay) atau recovery code sekali pakai. */
    public static function verifySecondFactor(array $user, string $code): bool
    {
        $db = db_connect();
        $secret = Secrets::decrypt($user['totp_secret']);
        if ($secret && preg_match('/^\d{6}$/', $code)) {
            $step = Totp::verify($secret, $code, $user['totp_last_step'] !== null ? (int) $user['totp_last_step'] : null);
            if ($step !== null) {
                $db->table('users')->where('id', $user['id'])->update(['totp_last_step' => $step]);

                return true;
            }

            return false;
        }
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $code) ?? '');
        if (strlen($normalized) !== 10) {
            return false;
        }
        foreach ($db->table('totp_recovery_codes')->where(['user_id' => $user['id'], 'used_at' => null])->get()->getResultArray() as $row) {
            if (hash_equals($row['code_hash'], Util::hash($normalized))) {
                $db->table('totp_recovery_codes')->where('id', $row['id'])->update(['used_at' => Util::now()]);

                return true;
            }
        }

        return false;
    }

    public function totpStatus(): array
    {
        $user = $this->user();

        return [
            'enabled'            => (int) $user['totp_enabled'] === 1,
            'recovery_remaining' => $this->db->table('totp_recovery_codes')->where(['user_id' => $user['id'], 'used_at' => null])->countAllResults(),
        ];
    }

    public function totpBegin(): array
    {
        $user = $this->user();
        $this->requirePassword($user, $this->str('current_password', 1024));
        if ((int) $user['totp_enabled'] === 1) {
            throw new ApiException('2FA sudah aktif.', 409);
        }
        $secret = Totp::generateSecret();
        $this->db->table('users')->where('id', $user['id'])->update(['totp_pending_secret' => Secrets::encrypt($secret)]);

        return ['secret' => $secret, 'otpauth_uri' => Totp::uri(\App\Libraries\Util::appName(), $user['email'], $secret)];
    }

    public function totpQr(): ResponseInterface
    {
        $user = $this->user();
        $secret = Secrets::decrypt($user['totp_pending_secret']);
        if (! $secret) {
            throw new ApiException('Mulai setup 2FA terlebih dahulu.', 409);
        }
        $options = new QROptions(['outputInterface' => QRGdImagePNG::class, 'outputBase64' => false, 'scale' => 6, 'quietzoneSize' => 2]);
        $png = (new QRCode($options))->render(Totp::uri(\App\Libraries\Util::appName(), $user['email'], $secret));

        return service('response')->setHeader('Content-Type', 'image/png')->setHeader('Cache-Control', 'no-store')->setBody($png);
    }

    public function totpEnable(): array
    {
        $user = $this->user();
        $secret = Secrets::decrypt($user['totp_pending_secret']);
        if (! $secret) {
            throw new ApiException('Mulai setup 2FA terlebih dahulu.', 409);
        }
        $step = Totp::verify($secret, trim($this->str('code', 10)));
        if ($step === null) {
            throw new ApiException('Kode tidak valid. Pastikan jam perangkat Anda tepat.', 422);
        }
        $codes = [];
        $this->db->transStart();
        $this->db->table('totp_recovery_codes')->where('user_id', $user['id'])->delete();
        for ($i = 0; $i < 8; $i++) {
            $raw = bin2hex(random_bytes(5));
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
            $this->db->table('totp_recovery_codes')->insert(['user_id' => $user['id'], 'code_hash' => Util::hash($raw)]);
        }
        $this->db->table('users')->where('id', $user['id'])->update([
            'totp_secret' => Secrets::encrypt($secret), 'totp_pending_secret' => null, 'totp_enabled' => 1, 'totp_last_step' => $step,
        ]);
        $this->db->transComplete();

        return ['ok' => true, 'recovery_codes' => $codes];
    }

    public function totpDisable(): array
    {
        $user = $this->user();
        $this->requirePassword($user, $this->str('current_password', 1024));
        if (! self::verifySecondFactor($user, trim($this->str('code', 64)))) {
            throw new ApiException('Kode Authenticator atau recovery salah.', 403);
        }
        $this->db->table('users')->where('id', $user['id'])->update(['totp_secret' => null, 'totp_pending_secret' => null, 'totp_enabled' => 0, 'totp_last_step' => null]);
        $this->db->table('totp_recovery_codes')->where('user_id', $user['id'])->delete();
        Auth::bumpVersion((int) $user['id'], false);
        Auth::clearSession();

        return ['ok' => true, 'csrf' => Csrf::token()];
    }

    public function sessionDevices(): array
    {
        $user = $this->user();
        $current = (int) session()->get('sid');
        $rows = $this->db->table('user_sessions')->select('id, device, created_at, last_seen_at, revoked_at')
            ->where('user_id', $user['id'])->groupStart()->where('revoked_at', null)->orWhere('revoked_at >', time() - 7 * 86400)->groupEnd()
            ->orderBy('revoked_at IS NULL', 'DESC', false)->orderBy('last_seen_at', 'DESC')->limit(30)->get()->getResultArray();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['is_current'] = $row['id'] === $current ? 1 : 0;
        }

        return ['devices' => $rows];
    }

    public function sessionRevoke(): array
    {
        $user = $this->user();
        $id = $this->int('id');
        if ($id === (int) session()->get('sid')) {
            throw new ApiException('Gunakan Keluar untuk mengakhiri sesi saat ini.', 422);
        }
        $this->db->table('user_sessions')->where(['id' => $id, 'user_id' => $user['id'], 'revoked_at' => null])->update(['revoked_at' => time()]);

        return ['ok' => true];
    }

    public function sessionRevokeAll(): array
    {
        $user = $this->user();
        $this->db->table('user_sessions')->where(['user_id' => $user['id'], 'revoked_at' => null])->where('id !=', (int) session()->get('sid'))->update(['revoked_at' => time()]);

        return ['ok' => true];
    }

    public function loginHistory(): array
    {
        $user = $this->user();

        return ['rows' => $this->db->table('login_history')->select('outcome, device, ip, created_at')
            ->where('user_id', $user['id'])->orderBy('id', 'DESC')->limit(50)->get()->getResultArray()];
    }

    public function accountExport(): ResponseInterface
    {
        $user = $this->user();
        $convs = $this->db->table('conversations')->where('user_id', $user['id'])->orderBy('id')->get()->getResultArray();
        foreach ($convs as &$c) {
            $c['messages'] = $this->db->table('messages')->select('id, role, content, created_at')->where('conversation_id', $c['id'])->orderBy('id')->get()->getResultArray();
        }
        $data = [
            'exported_at' => gmdate('c'),
            'profile' => Auth::publicUser($user) + ['created_at' => $user['created_at'], 'two_factor_enabled' => (bool) $user['totp_enabled']],
            'workspaces' => $this->db->table('workspace_members m')->select('w.uuid, w.name, m.role, m.created_at')->join('workspaces w', 'w.id = m.workspace_id')->where('m.user_id', $user['id'])->get()->getResultArray(),
            'conversations' => $convs,
            'attachments' => $this->db->table('attachments')->select('public_id, message_id, original_name, mime, size, kind, created_at')->where('user_id', $user['id'])->get()->getResultArray(),
            'generated_documents' => $this->db->table('generated_documents')->select('message_id, name, size, created_at')->where('user_id', $user['id'])->get()->getResultArray(),
            'token_usage' => $this->db->table('token_usage')->select('created_at, status, prompt_tokens, completion_tokens, total_tokens')->where('user_id', $user['id'])->orderBy('id')->get()->getResultArray(),
            'login_history' => $this->db->table('login_history')->select('outcome, device, ip, created_at')->where('user_id', $user['id'])->orderBy('id')->get()->getResultArray(),
        ];

        return service('response')->setHeader('Content-Type', 'application/json; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="chatai-ekspor.json"')
            ->setBody(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function accountDelete(): array
    {
        $user = $this->user();
        $this->requirePassword($user, $this->str('current_password', 1024));
        if ($user['role'] === 'admin' && $this->db->table('users')->where(['role' => 'admin', 'active' => 1])->countAllResults() <= 1) {
            throw new ApiException('Admin aktif terakhir tidak dapat menghapus akunnya.', 409);
        }
        $owned = $this->db->query("SELECT m.workspace_id, (SELECT COUNT(*) FROM workspace_members x WHERE x.workspace_id = m.workspace_id) AS members,
            (SELECT COUNT(*) FROM workspace_members o WHERE o.workspace_id = m.workspace_id AND o.role = 'owner') AS owners
            FROM workspace_members m WHERE m.user_id = ? AND m.role = 'owner'", [$user['id']])->getResultArray();
        foreach ($owned as $ws) {
            if ((int) $ws['owners'] === 1 && (int) $ws['members'] > 1) {
                throw new ApiException('Anda owner tunggal di workspace yang masih punya anggota. Alihkan kepemilikan terlebih dahulu.', 409);
            }
        }
        \App\Libraries\ContentAudit::archiveUser((int) $user['id']);
        ChatApi::deleteUserFiles((int) $user['id']);
        $this->db->transStart();
        foreach ($owned as $ws) {
            if ((int) $ws['members'] === 1) {
                $this->db->table('workspaces')->where('id', $ws['workspace_id'])->delete();
            }
        }
        $this->db->table('users')->where('id', $user['id'])->delete();
        $this->db->transComplete();
        Auth::clearSession();

        return ['ok' => true, 'csrf' => Csrf::token()];
    }
}
