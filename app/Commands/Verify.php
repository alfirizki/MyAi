<?php

namespace App\Commands;

use App\Libraries\SelfTest;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class Verify extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:verify';
    protected $description = 'Verifikasi end-to-end deployment (DB, storage, OCR, keamanan lampiran, semua format dokumen, cron, backup, email, PWA).';
    protected $usage = 'chatai:verify [--provider]';

    public function run(array $params)
    {
        $r = SelfTest::run((bool) CLI::getOption('provider'), 'cli');
        foreach ($r['checks'] as $c) {
            $color = ['pass' => 'green', 'warn' => 'yellow', 'fail' => 'red', 'skip' => 'light_gray'][$c['status']] ?? 'white';
            CLI::write(str_pad(strtoupper($c['status']), 5) . ' ' . str_pad($c['label'], 52) . ' ' . $c['note'], $color);
        }
        CLI::newLine();
        CLI::write($r['ok'] ? 'LULUS (' . $r['warnings'] . ' peringatan)' : 'GAGAL: ' . $r['failed'] . ' pemeriksaan', $r['ok'] ? 'green' : 'red');

        return $r['ok'] ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
