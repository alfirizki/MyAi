<?php

namespace App\Commands;

use App\Libraries\Backup as BackupService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Backup database terverifikasi (sha256 + jumlah baris) dan retensi. Opsi --test menjalankan uji restore sesudahnya. */
class Backup extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:backup';
    protected $description = 'Buat backup database terverifikasi (sha256), terapkan retensi; --test untuk uji restore.';
    protected $usage = 'chatai:backup [--test]';

    public function run(array $params)
    {
        try {
            $meta = BackupService::create('cli');
            CLI::write('Backup ' . $meta['id'] . ' (' . number_format($meta['size']) . ' B, ' . $meta['engine'] . ') selesai.', 'green');
            if (CLI::getOption('test')) {
                $r = BackupService::restoreTest($meta['id'], 'cli');
                CLI::write('Uji restore: ' . ($r['ok'] ? 'BERHASIL' : 'GAGAL') . ' · ' . json_encode($r, JSON_UNESCAPED_UNICODE), $r['ok'] ? 'green' : 'red');

                return $r['ok'] ? EXIT_SUCCESS : EXIT_ERROR;
            }
        } catch (\Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        return EXIT_SUCCESS;
    }
}
