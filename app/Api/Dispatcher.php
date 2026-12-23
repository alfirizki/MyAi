<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Auth;
use App\Libraries\Csrf;
use App\Libraries\Ops;
use App\Libraries\Util;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Router API `?action=...` (kontrak identik dengan frontend).
 * - GET hanya untuk session & mail_status; aksi lain wajib POST + header X-CSRF-Token.
 * - Akses: public | user | admin (admin = administrator atau staf yang perannya mengizinkan aksi itu, lihat Roles).
 */
final class Dispatcher
{
    /** action => [class, method, access, http] */
    private const ROUTES = [
        'session'                       => [AuthApi::class, 'session', 'public', 'GET'],
        'mail_status'                   => [AuthApi::class, 'mailStatus', 'public', 'GET'],
        'login'                         => [AuthApi::class, 'login', 'public', 'POST'],
        'register'                      => [AuthApi::class, 'register', 'public', 'POST'],
        'logout'                        => [AuthApi::class, 'logout', 'public', 'POST'],
        'totp_challenge'                => [AuthApi::class, 'totpChallenge', 'public', 'POST'],
        'password_reset_request'        => [AuthApi::class, 'passwordResetRequest', 'public', 'POST'],
        'password_reset'                => [AuthApi::class, 'passwordReset', 'public', 'POST'],
        'email_verify'                  => [AuthApi::class, 'emailVerify', 'public', 'POST'],
        'email_verify_resend'           => [AuthApi::class, 'emailVerifyResend', 'public', 'POST'],
        'email_verify_request'          => [AuthApi::class, 'emailVerifyRequest', 'user', 'POST'],
        'password_change'               => [AuthApi::class, 'passwordChange', 'user', 'POST'],

        'totp_status'                   => [SecurityApi::class, 'totpStatus', 'user', 'POST'],
        'totp_begin'                    => [SecurityApi::class, 'totpBegin', 'user', 'POST'],
        'totp_qr'                       => [SecurityApi::class, 'totpQr', 'user', 'POST'],
        'totp_enable'                   => [SecurityApi::class, 'totpEnable', 'user', 'POST'],
        'totp_disable'                  => [SecurityApi::class, 'totpDisable', 'user', 'POST'],
        'session_devices'               => [SecurityApi::class, 'sessionDevices', 'user', 'POST'],
        'session_revoke'                => [SecurityApi::class, 'sessionRevoke', 'user', 'POST'],
        'session_revoke_all'            => [SecurityApi::class, 'sessionRevokeAll', 'user', 'POST'],
        'login_history'                 => [SecurityApi::class, 'loginHistory', 'user', 'POST'],
        'account_export'                => [SecurityApi::class, 'accountExport', 'user', 'POST'],
        'account_delete'                => [SecurityApi::class, 'accountDelete', 'user', 'POST'],

        'list'                          => [ChatApi::class, 'list', 'user', 'POST'],
        'messages'                      => [ChatApi::class, 'messages', 'user', 'POST'],
        'delete'                        => [ChatApi::class, 'delete', 'user', 'POST'],
        'chat'                          => [ChatApi::class, 'chat', 'user', 'POST'],
        'chat_stream'                   => [ChatApi::class, 'chatStream', 'user', 'POST'],
        'skill_list'                    => [ChatApi::class, 'skills', 'user', 'POST'],
        'message_feedback'              => [ChatApi::class, 'feedback', 'user', 'POST'],
        'conversation_update'           => [ChatApi::class, 'conversationUpdate', 'user', 'POST'],
        'conversation_share_create'     => [ChatApi::class, 'shareCreate', 'user', 'POST'],
        'conversation_share_revoke'     => [ChatApi::class, 'shareRevoke', 'user', 'POST'],
        'attachment_upload'             => [ChatApi::class, 'attachmentUpload', 'user', 'POST'],
        'attachment_status'             => [ChatApi::class, 'attachmentStatus', 'user', 'GET'],
        'document_download'             => [ChatApi::class, 'documentDownload', 'user', 'POST'],
        'files_list'                    => [FilesApi::class, 'list', 'user', 'POST'],
        'file_download'                 => [FilesApi::class, 'download', 'user', 'POST'],
        'file_delete'                   => [FilesApi::class, 'delete', 'user', 'POST'],
        'token_status'                  => [ChatApi::class, 'tokenStatus', 'user', 'POST'],

        'workspace_list'                => [WorkspaceApi::class, 'list', 'user', 'POST'],
        'workspace_create'              => [WorkspaceApi::class, 'create', 'user', 'POST'],
        'workspace_switch'              => [WorkspaceApi::class, 'switch', 'user', 'POST'],
        'workspace_members'             => [WorkspaceApi::class, 'members', 'user', 'POST'],
        'workspace_member_update'       => [WorkspaceApi::class, 'memberUpdate', 'user', 'POST'],
        'workspace_invite_create'       => [WorkspaceApi::class, 'inviteCreate', 'user', 'POST'],
        'workspace_invite_accept'       => [WorkspaceApi::class, 'inviteAccept', 'user', 'POST'],
        'billing_workspace_status'      => [WorkspaceApi::class, 'billingStatus', 'user', 'POST'],
        'billing_checkout'              => [BillingApi::class, 'checkout', 'user', 'POST'],
        'billing_invoice_status'        => [BillingApi::class, 'invoiceStatus', 'user', 'POST'],
        'billing_invoice'               => [BillingApi::class, 'invoiceDetail', 'user', 'POST'],
        'billing_qris'                  => [BillingApi::class, 'invoiceQris', 'user', 'POST'],
        'billing_proof_upload'          => [BillingApi::class, 'proofUpload', 'user', 'POST'],
        'billing_invoice_cancel'        => [BillingApi::class, 'invoiceCancel', 'user', 'POST'],
        'workspace_billing_profile'     => [WorkspaceApi::class, 'billingProfile', 'user', 'POST'],
        'workspace_billing_profile_save' => [WorkspaceApi::class, 'billingProfileSave', 'user', 'POST'],
        'support_list'                  => [SupportApi::class, 'list', 'user', 'POST'],
        'support_get'                   => [SupportApi::class, 'get', 'user', 'POST'],
        'support_create'                => [SupportApi::class, 'create', 'user', 'POST'],
        'support_reply'                 => [SupportApi::class, 'reply', 'user', 'POST'],
        'support_close'                 => [SupportApi::class, 'close', 'user', 'POST'],
        'referral_overview'             => [SupportApi::class, 'referral', 'user', 'POST'],
        'admin_support_list'            => [SupportApi::class, 'adminList', 'admin', 'POST'],
        'admin_support_get'             => [SupportApi::class, 'adminGet', 'admin', 'POST'],
        'admin_support_reply'           => [SupportApi::class, 'adminReply', 'admin', 'POST'],
        'admin_support_status'          => [SupportApi::class, 'adminStatus', 'admin', 'POST'],
        'admin_invoice_refund'          => [BillingApi::class, 'invoiceRefund', 'admin', 'POST'],
        'admin_payment_list'            => [BillingApi::class, 'paymentList', 'admin', 'POST'],
        'admin_payment_proof'           => [BillingApi::class, 'paymentProof', 'admin', 'POST'],
        'admin_payment_confirm'         => [BillingApi::class, 'paymentConfirm', 'admin', 'POST'],
        'admin_payment_reject'          => [BillingApi::class, 'paymentReject', 'admin', 'POST'],
        'admin_qris_decode'             => [BillingApi::class, 'qrisDecode', 'admin', 'POST'],
        'admin_plan_save'               => [BillingApi::class, 'planSave', 'admin', 'POST'],
        'admin_subscription_set'        => [BillingApi::class, 'subscriptionSet', 'admin', 'POST'],

        'admin_list'                    => [AdminApi::class, 'list', 'admin', 'POST'],
        'user_update'                   => [AdminApi::class, 'userUpdate', 'admin', 'POST'],
        'token_limit_set'               => [AdminApi::class, 'tokenLimitSet', 'admin', 'POST'],
        'admin_password_reset'          => [AdminApi::class, 'passwordReset', 'admin', 'POST'],
        'provider_save'                 => [AdminApi::class, 'providerSave', 'admin', 'POST'],
        'provider_sync'                 => [AdminApi::class, 'providerSync', 'admin', 'POST'],
        'provider_delete'               => [AdminApi::class, 'providerDelete', 'admin', 'POST'],
        'model_active'                  => [AdminApi::class, 'modelActive', 'admin', 'POST'],
        'model_default'                 => [AdminApi::class, 'modelDefault', 'admin', 'POST'],
        'model_options'                 => [AdminApi::class, 'modelOptions', 'admin', 'POST'],
        'models_reprice'                => [AdminApi::class, 'modelsReprice', 'admin', 'POST'],
        'token_report'                  => [AdminApi::class, 'tokenReport', 'admin', 'POST'],
        'admin_audit'                   => [AdminApi::class, 'audit', 'admin', 'POST'],
        'admin_caudit_status'           => [ContentAuditApi::class, 'status', 'admin', 'POST'],
        'admin_caudit_start'            => [ContentAuditApi::class, 'start', 'admin', 'POST'],
        'admin_caudit_end'              => [ContentAuditApi::class, 'end', 'admin', 'POST'],
        'admin_caudit_overview'         => [ContentAuditApi::class, 'overview', 'admin', 'POST'],
        'admin_caudit_users'            => [ContentAuditApi::class, 'users', 'admin', 'POST'],
        'admin_caudit_user'             => [ContentAuditApi::class, 'userDetail', 'admin', 'POST'],
        'admin_caudit_conversation'     => [ContentAuditApi::class, 'conversation', 'admin', 'POST'],
        'admin_caudit_api_logs'         => [ContentAuditApi::class, 'apiLogs', 'admin', 'POST'],
        'admin_caudit_search'           => [ContentAuditApi::class, 'search', 'admin', 'POST'],
        'admin_caudit_flags'            => [ContentAuditApi::class, 'flags', 'admin', 'POST'],
        'admin_caudit_flag_update'      => [ContentAuditApi::class, 'flagUpdate', 'admin', 'POST'],
        'admin_caudit_rescan'           => [ContentAuditApi::class, 'rescan', 'admin', 'POST'],
        'admin_caudit_export'           => [ContentAuditApi::class, 'export', 'admin', 'POST'],
        'admin_health'                  => [AdminApi::class, 'health', 'admin', 'POST'],
        'admin_backup_migration_status' => [AdminApi::class, 'backupMigrationStatus', 'admin', 'POST'],
        'admin_token_inflight'          => [AdminApi::class, 'tokenInflight', 'admin', 'POST'],
        'billing_status'                => [AdminApi::class, 'billingStatus', 'admin', 'POST'],

        'admin_settings'                => [OpsApi::class, 'settingsGet', 'admin', 'POST'],
        'admin_settings_save'           => [OpsApi::class, 'settingsSave', 'admin', 'POST'],
        'admin_backup_remote_test'      => [OpsApi::class, 'backupRemoteTest', 'admin', 'POST'],
        'admin_research_test'           => [OpsApi::class, 'researchTest', 'admin', 'POST'],
        'admin_moderation_events'       => [OpsApi::class, 'moderationEvents', 'admin', 'POST'],
        'admin_dana_keygen'             => [OpsApi::class, 'danaKeygen', 'admin', 'POST'],
        'admin_dana_test'               => [OpsApi::class, 'danaTest', 'admin', 'POST'],
        'admin_test_email'              => [OpsApi::class, 'testEmail', 'admin', 'POST'],
        'admin_metrics'                 => [OpsApi::class, 'metrics', 'admin', 'POST'],
        'admin_backup_create'           => [OpsApi::class, 'backupCreate', 'admin', 'POST'],
        'admin_restore_test'            => [OpsApi::class, 'restoreTest', 'admin', 'POST'],
        'admin_verify'                  => [OpsApi::class, 'verify', 'admin', 'POST'],
        'admin_alert_test'              => [OpsApi::class, 'alertTest', 'admin', 'POST'],
        'admin_readiness'               => [OpsApi::class, 'readiness', 'admin', 'POST'],
        'admin_update_status'           => [UpdateApi::class, 'status', 'admin', 'POST'],
        'admin_update_check'            => [UpdateApi::class, 'check', 'admin', 'POST'],
        'admin_update_apply'            => [UpdateApi::class, 'apply', 'admin', 'POST'],
        'admin_update_rollback'         => [UpdateApi::class, 'rollback', 'admin', 'POST'],
        'admin_update_mark'             => [UpdateApi::class, 'mark', 'admin', 'POST'],
        'admin_skill_list'              => [AdminApi::class, 'skillList', 'admin', 'POST'],
        'admin_skill_save'              => [AdminApi::class, 'skillSave', 'admin', 'POST'],

        'api_key_list'                  => [ApiKeyApi::class, 'list', 'user', 'POST'],
        'api_key_create'                => [ApiKeyApi::class, 'create', 'user', 'POST'],
        'api_key_revoke'                => [ApiKeyApi::class, 'revoke', 'user', 'POST'],
        'api_key_update'                => [ApiKeyApi::class, 'update', 'user', 'POST'],
        'api_logs'                      => [ApiKeyApi::class, 'logs', 'user', 'POST'],
        'api_usage_daily'               => [ApiKeyApi::class, 'usageDaily', 'user', 'POST'],
        'admin_api_logs'                => [ApiKeyApi::class, 'adminLogs', 'admin', 'POST'],
        'admin_api_keys'                => [ApiKeyApi::class, 'adminList', 'admin', 'POST'],
        'admin_api_key_revoke'          => [ApiKeyApi::class, 'adminRevoke', 'admin', 'POST'],
        'admin_credit_adjust'           => [ApiKeyApi::class, 'adminCreditAdjust', 'admin', 'POST'],
        'store_overview'                => [StoreApi::class, 'overview', 'user', 'POST'],
        'member_dashboard'              => [DashboardApi::class, 'member', 'user', 'POST'],
        'store_buy_tokens'              => [StoreApi::class, 'buyTokens', 'user', 'POST'],
        'store_voucher_check'           => [StoreApi::class, 'voucherCheck', 'user', 'POST'],
        'billing_receipt'               => [BillingApi::class, 'receipt', 'user', 'POST'],
        'admin_store'                   => [StoreApi::class, 'adminOverview', 'admin', 'POST'],
        'admin_token_pack_save'         => [StoreApi::class, 'packSave', 'admin', 'POST'],
        'admin_token_pack_delete'       => [StoreApi::class, 'packDelete', 'admin', 'POST'],
        'admin_token_adjust'            => [StoreApi::class, 'tokenAdjust', 'admin', 'POST'],
        'admin_voucher_save'            => [StoreApi::class, 'voucherSave', 'admin', 'POST'],
        'admin_voucher_delete'          => [StoreApi::class, 'voucherDelete', 'admin', 'POST'],
        'admin_payment_receipt'         => [BillingApi::class, 'adminReceipt', 'admin', 'POST'],
        'credit_topup'                  => [BillingApi::class, 'topup', 'user', 'POST'],

        // 1.24.0
        'region_list'                   => [ProfileApi::class, 'regions', 'user', 'GET'],
        'profile_update'                => [ProfileApi::class, 'update', 'user', 'POST'],
        'avatar_upload'                 => [ProfileApi::class, 'avatarUpload', 'user', 'POST'],
        'avatar_delete'                 => [ProfileApi::class, 'avatarDelete', 'user', 'POST'],
        'avatar'                        => [ProfileApi::class, 'avatar', 'user', 'GET'],
        'admin_user_email'              => [ProfileApi::class, 'adminEmail', 'admin', 'POST'],
        'admin_user_verify'             => [AdminApi::class, 'userVerify', 'admin', 'POST'],
        'me_profile'                    => [PersonalApi::class, 'profile', 'user', 'POST'],
        'me_profile_save'               => [PersonalApi::class, 'profileSave', 'user', 'POST'],
        'memory_list'                   => [PersonalApi::class, 'memoryList', 'user', 'POST'],
        'memory_save'                   => [PersonalApi::class, 'memorySave', 'user', 'POST'],
        'memory_delete'                 => [PersonalApi::class, 'memoryDelete', 'user', 'POST'],
        'memory_clear'                  => [PersonalApi::class, 'memoryClear', 'user', 'POST'],
        'prompt_list'                   => [PersonalApi::class, 'promptList', 'user', 'POST'],
        'prompt_save'                   => [PersonalApi::class, 'promptSave', 'user', 'POST'],
        'prompt_delete'                 => [PersonalApi::class, 'promptDelete', 'user', 'POST'],
        'prompt_use'                    => [PersonalApi::class, 'promptUse', 'user', 'POST'],
        'notification_list'             => [PersonalApi::class, 'notifications', 'user', 'POST'],
        'notification_read'             => [PersonalApi::class, 'notificationRead', 'user', 'POST'],
        'announcement_dismiss'          => [PersonalApi::class, 'announcementDismiss', 'user', 'POST'],
        'storage_status'                => [PersonalApi::class, 'storage', 'user', 'POST'],
        'project_list'                  => [ProjectApi::class, 'list', 'user', 'POST'],
        'project_get'                   => [ProjectApi::class, 'get', 'user', 'POST'],
        'project_save'                  => [ProjectApi::class, 'save', 'user', 'POST'],
        'project_delete'                => [ProjectApi::class, 'delete', 'user', 'POST'],
        'project_file_upload'           => [ProjectApi::class, 'fileUpload', 'user', 'POST'],
        'project_file_delete'           => [ProjectApi::class, 'fileDelete', 'user', 'POST'],
        'project_search'                => [ProjectApi::class, 'search', 'user', 'POST'],
        'conversation_move'             => [ProjectApi::class, 'move', 'user', 'POST'],
        'webhook_list'                  => [WebhookApi::class, 'list', 'user', 'POST'],
        'webhook_save'                  => [WebhookApi::class, 'save', 'user', 'POST'],
        'webhook_delete'                => [WebhookApi::class, 'delete', 'user', 'POST'],
        'webhook_test'                  => [WebhookApi::class, 'test', 'user', 'POST'],
        'webhook_rotate'                => [WebhookApi::class, 'rotate', 'user', 'POST'],
        'webhook_deliveries'            => [WebhookApi::class, 'deliveries', 'user', 'POST'],
        'webhook_redeliver'             => [WebhookApi::class, 'redeliver', 'user', 'POST'],
        'admin_announcement_list'       => [StaffApi::class, 'announcementList', 'admin', 'POST'],
        'admin_announcement_save'       => [StaffApi::class, 'announcementSave', 'admin', 'POST'],
        'admin_announcement_delete'     => [StaffApi::class, 'announcementDelete', 'admin', 'POST'],
        'admin_email_templates'         => [StaffApi::class, 'emailTemplates', 'admin', 'POST'],
        'admin_email_template_save'     => [StaffApi::class, 'emailTemplateSave', 'admin', 'POST'],
        'admin_email_template_reset'    => [StaffApi::class, 'emailTemplateReset', 'admin', 'POST'],
        'admin_email_template_preview'  => [StaffApi::class, 'emailTemplatePreview', 'admin', 'POST'],
        'admin_email_template_test'     => [StaffApi::class, 'emailTemplateTest', 'admin', 'POST'],
        'admin_staff_home'              => [StaffApi::class, 'home', 'admin', 'POST'],
    ];

    /**
     * Aksi yang memakai/membuat sumber daya: ditolak (428) sampai profil wajib diisi.
     * Aksi baca, akun, keamanan, dan tiket bantuan tetap boleh agar pengguna bisa melengkapi profil atau minta bantuan.
     */
    private const PROFILE_REQUIRED = ['chat', 'chat_stream', 'attachment_upload', 'conversation_share_create', 'workspace_create', 'workspace_invite_create',
        'workspace_invite_accept', 'billing_checkout', 'billing_qris', 'store_buy_tokens', 'credit_topup', 'api_key_create', 'project_save',
        'project_file_upload', 'webhook_save', 'prompt_save', 'memory_save'];

    /** Aksi yang tetap boleh saat maintenance (agar admin bisa melihat status). */
    private const MAINTENANCE_ALLOW = ['session', 'mail_status', 'login', 'logout', 'totp_challenge', 'admin_health', 'admin_backup_migration_status'];

    public static function handle(IncomingRequest $request, ResponseInterface $response, string $action): ResponseInterface
    {
        $start = microtime(true);
        $cid = Util::correlationId();
        $response->setHeader('X-Correlation-ID', $cid)->setHeader('Cache-Control', 'no-store');
        $status = 200;
        try {
            $route = self::ROUTES[$action] ?? null;
            if (! $route) {
                throw new ApiException('Tidak ditemukan.', 404);
            }
            [$class, $method, $access, $http] = $route;
            if ($request->getMethod() !== $http) {
                throw new ApiException('Metode tidak diizinkan.', 405);
            }
            if ($http === 'POST' && ! Csrf::verify((string) $request->getHeaderLine('X-CSRF-Token'))) {
                throw new ApiException('Sesi keamanan kedaluwarsa. Muat ulang halaman.', 403, ['csrf' => Csrf::token()]);
            }
            $user = null;
            if ($access !== 'public') {
                $user = Auth::user();
                if (! $user) {
                    throw new ApiException('Silakan masuk terlebih dahulu.', 401);
                }
                if ($access === 'admin' && ! \App\Libraries\Roles::can($user, $action)) {
                    throw new ApiException(\App\Libraries\Roles::isStaff($user) ? 'Peran Anda tidak memiliki akses ke fitur ini.' : 'Akses khusus admin.', 403);
                }
                if (in_array($action, self::PROFILE_REQUIRED, true) && \App\Libraries\Profile::required($user)) {
                    throw new ApiException('Lengkapi profil Anda (jenis kelamin, negara, provinsi, dan kabupaten/kota) terlebih dahulu.', 428, ['profile_required' => true]);
                }
            }
            if (Ops::maintenance() && ! in_array($action, self::MAINTENANCE_ALLOW, true) && ($user['role'] ?? (Auth::user()['role'] ?? null)) !== 'admin') {
                throw new ApiException('Layanan sedang dalam pemeliharaan. Coba beberapa saat lagi.', 503);
            }
            $input = [];
            if ($http === 'POST' && str_contains(strtolower($request->getHeaderLine('Content-Type')), 'application/json')) {
                $raw = (string) $request->getBody();
                if (strlen($raw) > 1_000_000) {
                    throw new ApiException('Permintaan terlalu besar.', 413);
                }
                $input = $raw === '' ? [] : json_decode($raw, true);
                if (! is_array($input)) {
                    throw new ApiException('JSON tidak valid.', 400);
                }
            } elseif ($http === 'GET') {
                $input = $request->getGet();
            }
            $result = (new $class($request, $input))->{$method}();
            if ($result instanceof ResponseInterface) {
                self::log($action, $result->getStatusCode(), $start, $cid);

                return $result;
            }
            $body = $result;
        } catch (ApiException $e) {
            $status = $e->status();
            $body = ['error' => $e->getMessage()] + $e->extra();
            if ($status === 429 && isset($body['retry_after'])) {
                $response->setHeader('Retry-After', (string) $body['retry_after']);
            }
        } catch (\Throwable $e) {
            $status = 500;
            log_message('error', '[api] {cid} {action}: {msg} @ {file}:{line}', ['cid' => $cid, 'action' => $action, 'msg' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            $body = ['error' => 'Terjadi kesalahan pada server. Kode referensi: ' . $cid, 'correlation_id' => $cid];
            if (preg_match("/Unknown column|Table '.+' doesn't exist/i", $e->getMessage())) {
                // Kode sudah versi baru tetapi database belum dimigrasi (mis. update file tanpa `spark migrate`).
                $status = 503;
                $body = ['error' => 'Database belum diperbarui ke versi aplikasi ini (migrasi tertunda). Admin: jalankan "php spark migrate --all" lalu coba lagi. Kode referensi: ' . $cid,
                    'correlation_id' => $cid, 'code' => 'migration_pending'];
            }
        }
        self::log($action, $status, $start, $cid);

        return $response->setStatusCode($status)->setContentType('application/json', 'utf-8')
            ->setBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Log terstruktur (JSON per baris) untuk observability: action, status, durasi, correlation id. */
    private static function log(string $action, int $status, float $start, string $cid): void
    {
        \App\Libraries\Metrics::record(isset(self::ROUTES[$action]) ? $action : 'unknown', $status, (microtime(true) - $start) * 1000);
        log_message($status >= 500 ? 'error' : 'info', json_encode([
            'type' => 'api', 'action' => mb_substr($action, 0, 60), 'status' => $status,
            'ms' => round((microtime(true) - $start) * 1000, 1), 'cid' => $cid, 'uid' => session()->get('uid'),
        ]));
    }
}
