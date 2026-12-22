<?php

namespace App\Database\Migrations;

use App\Libraries\UserStorage;
use CodeIgniter\Database\Migration;

/**
 * 1.22.0: file dipisah per akun. Lampiran & dokumen lama di folder bersama (uploads/attachments, uploads/documents)
 * dipindahkan ke writable/uploads/users/u{ID}/... milik pemiliknya. Aman dijalankan ulang; file yang belum
 * terpindah tetap ditemukan di lokasi lama.
 */
class UserFolders extends Migration
{
    public function up(): void
    {
        $r = UserStorage::migrateLegacy();
        log_message('info', '[storage] file dipindahkan ke folder akun: {m} (tidak ditemukan: {x}, gagal: {f})', ['m' => $r['moved'], 'x' => $r['missing'], 'f' => $r['failed']]);
        $this->db->query('CREATE INDEX IF NOT EXISTS idx_attachments_user_created ON attachments (user_id, created_at)');
        $this->db->query('CREATE INDEX IF NOT EXISTS idx_docs_user_created ON generated_documents (user_id, created_at)');
    }

    public function down(): void
    {
        // File tidak dikembalikan ke folder bersama; UserStorage::path() tetap membaca kedua lokasi.
        $this->db->query('DROP INDEX IF EXISTS idx_attachments_user_created ON attachments');
        $this->db->query('DROP INDEX IF EXISTS idx_docs_user_created ON generated_documents');
    }
}
