<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 1.26.0: OCR lampiran di latar belakang. extract_status: done (siap), pending (menunggu/diproses), failed.
 * Lampiran lama otomatis "done".
 */
class AttachmentBackgroundExtract extends Migration
{
    private const COLUMNS = [
        'extract_status'     => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'done'],
        'extract_ocr'        => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], // OCR diizinkan paket saat upload
        'extract_started_at' => ['type' => 'DATETIME', 'null' => true],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $col => $def) {
            if (! $this->hasColumn('attachments', $col)) {
                $this->forge->addColumn('attachments', [$col => $def]);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $col) {
            if ($this->hasColumn('attachments', $col)) {
                $this->forge->dropColumn('attachments', $col);
            }
        }
    }

    /** Cek kolom langsung ke information_schema (fieldExists() memakai cache yang basi saat rollback + migrasi ulang dalam satu proses). */
    private function hasColumn(string $table, string $column): bool
    {
        return (bool) $this->db->query('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->db->prefixTable($table), $column])->getRowArray();
    }
}
