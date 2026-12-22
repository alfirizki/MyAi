<?php

namespace App\Commands;

use App\Libraries\Util;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\ChatAI;

/** Retensi data: riwayat login, token email, sesi dicabut, undangan/share kedaluwarsa, lampiran yatim, log file. */
class Retention extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:retention';
    protected $description = 'Bersihkan data kedaluwarsa sesuai kebijakan retensi. Jalankan via cron harian.';

    public function run(array $params)
    {
        $cfg = config(ChatAI::class);
        $db = db_connect();
        $out = [];
        $db->table('login_history')->where('created_at <', time() - $cfg->loginHistoryRetentionDays * 86400)->delete();
        $out['login_history'] = $db->affectedRows();
        $db->table('email_tokens')->where('expires_at <', Util::now(-86400))->delete();
        $out['email_tokens'] = $db->affectedRows();
        $db->table('user_sessions')->where('revoked_at <', time() - 30 * 86400)->delete();
        $out['user_sessions'] = $db->affectedRows();
        $db->table('workspace_invites')->where('expires_at <', Util::now(-30 * 86400))->delete();
        $out['workspace_invites'] = $db->affectedRows();
        $db->table('conversation_shares')->where('expires_at <', Util::now(-30 * 86400))->delete();
        $out['conversation_shares'] = $db->affectedRows();
        $db->table('ci_sessions')->where('timestamp <', gmdate('Y-m-d H:i:s', time() - 7 * 86400))->delete();
        $out['ci_sessions'] = $db->affectedRows();
        // Lampiran yang diunggah tapi tidak pernah dikirim (24 jam).
        $orphans = $db->table('attachments')->where('message_id', null)->where('created_at <', Util::now(-86400))->get()->getResultArray();
        foreach ($orphans as $a) {
            \App\Libraries\UserStorage::delete((int) $a['user_id'], 'attachments', $a['stored_name']);
            $db->table('attachments')->where('id', $a['id'])->delete();
        }
        $out['orphan_attachments'] = count($orphans);
        $logs = 0;
        foreach (glob(WRITEPATH . 'logs/log-*.log') ?: [] as $f) {
            if (filemtime($f) < time() - $cfg->logRetentionDays * 86400) {
                @unlink($f);
                $logs++;
            }
        }
        $out['log_files'] = $logs;
        $out['billing'] = \App\Libraries\Billing::lifecycle();
        try {
            $out['reminders'] = \App\Libraries\Reminders::run();
        } catch (\Throwable $e) {
            $out['reminders'] = ['error' => $e->getMessage()];
        }
        $out['metrics_pruned'] = \App\Libraries\Metrics::prune();
        $out['api_request_logs'] = \App\Libraries\ApiKeys::pruneLogs();
        $out['content_audit'] = \App\Libraries\ContentAudit::prune();
        $out['file_retention'] = \App\Libraries\StorageQuota::applyRetention();
        $out['notifications_pruned'] = \App\Libraries\Notify::prune();
        db_connect()->table('rate_limits')->where('expires_at <', time() - 3600)->delete();
        CLI::write(json_encode($out));

        return EXIT_SUCCESS;
    }
}
