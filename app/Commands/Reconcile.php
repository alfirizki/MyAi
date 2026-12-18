<?php

namespace App\Commands;

use App\Libraries\Quota;
use App\Libraries\Util;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class Reconcile extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:reconcile';
    protected $description = 'Lepaskan kunci kuota (token_inflight) yang kedaluwarsa. Jalankan via cron tiap menit.';

    public function run(array $params)
    {
        @touch(WRITEPATH . 'cron.heartbeat');
        $n = Quota::reconcileStale() + \App\Libraries\Credit::releaseStale();
        if ($n > 0) {
            db_connect()->table('audit_logs')->insert(['actor_user_id' => null, 'action' => 'cli.token_inflight_reconcile', 'target_type' => 'token_inflight', 'target_id' => null,
                'details_json' => json_encode(['reconciled' => $n]), 'correlation_id' => Util::token(16), 'ip' => 'cli', 'created_at' => Util::now()]);
        }
        CLI::write(json_encode(['reconciled' => $n, 'at' => gmdate('c')]));

        return EXIT_SUCCESS;
    }
}
