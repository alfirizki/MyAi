<?php

namespace App\Commands;

use App\Libraries\Reminders;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Kirim email pengingat paket/token sekarang (juga dijalankan otomatis oleh chatai:retention). */
class Remind extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:remind';
    protected $description = 'Kirim email pengingat paket & token yang hampir berakhir. --dry-run: hitung saja tanpa mengirim.';
    protected $usage = 'chatai:remind [--dry-run]';

    public function run(array $params)
    {
        $dry = array_key_exists('dry-run', $params) || CLI::getOption('dry-run') !== null;
        CLI::write(json_encode(Reminders::run($dry)));

        return EXIT_SUCCESS;
    }
}
