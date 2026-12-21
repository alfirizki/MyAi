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
        // Cadangan bila notifikasi DANA tidak sampai: cek invoice QRIS DANA yang masih terbuka.
        try {
            $r['dana_paid'] = \App\Libraries\DanaPayment::sweep();
        } catch (\Throwable $e) {
            log_message('warning', '[dana] sweep gagal: {e}', ['e' => $e->getMessage()]);
        }
        CLI::write(json_encode($r, JSON_UNESCAPED_UNICODE));

        return EXIT_SUCCESS;
    }
}
