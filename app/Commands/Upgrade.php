<?php

namespace App\Commands;

use App\Libraries\AutoUpgrade;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Semua langkah pasca-update dalam satu perintah: migrasi, seeder, checksum, bersihkan cache. */
class Upgrade extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:upgrade';
    protected $description = 'Langkah pasca-update: migrasi database, lengkapi data bawaan, checksum, bersihkan cache.';
    protected $usage = 'chatai:upgrade [--skip-backup] [--if-needed]';
    protected $options = ['--skip-backup' => 'Jangan buat backup database sebelum migrasi', '--if-needed' => 'Hanya jalan bila kode berubah sejak upgrade terakhir'];

    public function run(array $params)
    {
        $force = ! (array_key_exists('if-needed', $params) || CLI::getOption('if-needed'));
        $backup = ! (array_key_exists('skip-backup', $params) || CLI::getOption('skip-backup'));
        $r = AutoUpgrade::run($force, $backup, 'cli');
        if (! $r['ran']) {
            CLI::write('Tidak ada yang perlu dijalankan (sudah terbaru).', 'green');

            return 0;
        }
        foreach ($r['steps'] ?? [] as $s) {
            CLI::write('  ✓ ' . $s);
        }
        if (! $r['ok']) {
            CLI::error('GAGAL: ' . $r['error']);

            return 1;
        }
        CLI::write('Selesai.', 'green');

        return 0;
    }
}
