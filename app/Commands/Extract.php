<?php

namespace App\Commands;

use App\Libraries\AttachmentService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Pekerja OCR latar belakang untuk satu lampiran (dijalankan otomatis saat upload). */
class Extract extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:extract';
    protected $description = 'Kerjakan OCR lampiran yang menunggu (dipanggil otomatis saat upload). Tanpa argumen: semua yang tertinggal.';
    protected $usage = 'chatai:extract [public_id]';

    public function run(array $params)
    {
        $id = (string) ($params[0] ?? '');
        if ($id !== '') {
            $done = AttachmentService::completeExtraction($id);
            CLI::write($done ? 'OCR selesai: ' . $id : 'Tidak ada yang dikerjakan (sudah selesai atau sedang diproses).');

            return EXIT_SUCCESS;
        }
        CLI::write('Dikerjakan: ' . AttachmentService::reconcileStale(50));

        return EXIT_SUCCESS;
    }
}
