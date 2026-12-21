<?php

namespace App\Commands;

use App\Libraries\DanaPayment;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Cek status invoice QRIS DANA yang masih terbuka (juga dijalankan otomatis oleh chatai:alert tiap 5 menit). */
class DanaCheck extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:dana-check';
    protected $description = 'Cek ke DANA status invoice QRIS yang masih terbuka dan tandai lunas bila sudah dibayar.';
    protected $usage = 'chatai:dana-check';

    public function run(array $params)
    {
        CLI::write(json_encode(['paid' => DanaPayment::sweep()]));

        return EXIT_SUCCESS;
    }
}
