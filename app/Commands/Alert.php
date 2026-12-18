<?php

namespace App\Commands;

use App\Libraries\Alerts;
use App\Libraries\Metrics;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class Alert extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:alert';
    protected $description = 'Evaluasi kondisi layanan & kirim alert (webhook/email) bila berubah. Jalankan via cron tiap 5 menit.';
    protected $usage = 'chatai:alert [--force]';

    public function run(array $params)
    {
        $r = Alerts::notify((bool) CLI::getOption('force'));
        Metrics::prune();
        CLI::write(json_encode($r, JSON_UNESCAPED_UNICODE));

        return EXIT_SUCCESS;
    }
}
