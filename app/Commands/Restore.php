<?php

namespace App\Commands;

use App\Libraries\Backup;
use App\Libraries\Ops;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Restore HANYA via CLI: verifikasi sha256 → maintenance → backup pengaman → import → migrate → matikan maintenance.
 */
class Restore extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:restore';
    protected $description = 'Pulihkan database dari backup (wajib --force).';
    protected $usage = 'chatai:restore <backup_id> --force';

    public function run(array $params)
    {
        $id = $params[0] ?? '';
        $backup = Backup::find($id);
        if (! $backup) {
            CLI::error('Backup tidak ditemukan. Daftar: ' . implode(', ', array_column(Ops::backups(), 'id')));

            return EXIT_ERROR;
        }
        if ($backup['status'] !== 'valid') {
            CLI::error('Checksum backup tidak valid (' . $backup['status'] . '). Restore dibatalkan.');

            return EXIT_ERROR;
        }
        if (! CLI::getOption('force')) {
            CLI::error('Restore menimpa seluruh data. Ulangi dengan --force.');

            return EXIT_ERROR;
        }
        file_put_contents(Ops::maintenanceFile(), gmdate('c') . ' restore ' . $id);
        Ops::event('restore', 'started', $id);
        try {
            $safety = Backup::create('pre-restore');
            CLI::write('Backup pengaman: ' . $safety['id']);
            $n = Backup::import($backup['path'], db_connect());
            command('migrate --all');
            Ops::event('restore', 'succeeded', $id, ['safety_backup' => $safety['id'], 'statements' => $n]);
            CLI::write('Restore ' . $id . ' selesai (' . $n . ' pernyataan).', 'green');
        } catch (\Throwable $e) {
            Ops::event('restore', 'failed', $id, ['error' => $e->getMessage()]);
            CLI::error('Restore gagal: ' . $e->getMessage() . ' — mode maintenance TETAP aktif. Periksa lalu hapus ' . Ops::maintenanceFile());

            return EXIT_ERROR;
        }
        @unlink(Ops::maintenanceFile());

        return EXIT_SUCCESS;
    }
}
