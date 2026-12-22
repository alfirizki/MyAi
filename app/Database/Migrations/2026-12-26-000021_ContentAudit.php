<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 1.21.0: audit konten khusus admin.
 * - content_flags: prompt yang cocok dengan kata kunci indikasi kejahatan siber (ditandai, tidak diblokir).
 * - conversation_archive: salinan percakapan/pesan yang dihapus pengguna, disimpan sementara untuk audit.
 * - api_request_logs.prompt_text/response_text: isi prompt & jawaban API (opsional).
 * Tabel audit sengaja tanpa foreign key ke users agar bukti tetap ada bila akun dihapus.
 */
class ContentAudit extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'              => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'         => ['type' => 'INT', 'unsigned' => true],
            'user_email'      => ['type' => 'VARCHAR', 'constraint' => 190],
            'workspace_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'source'          => ['type' => 'VARCHAR', 'constraint' => 10],
            'conversation_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'message_id'      => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'api_log_id'      => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'keywords'        => ['type' => 'VARCHAR', 'constraint' => 300],
            'excerpt'         => ['type' => 'VARCHAR', 'constraint' => 600],
            'status'          => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'open'],
            'note'            => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'reviewed_by'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'reviewed_at'     => ['type' => 'DATETIME', 'null' => true],
            'created_at'      => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['status', 'created_at']);
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addUniqueKey(['source', 'message_id', 'api_log_id'], 'uniq_flag_ref');
        $this->forge->createTable('content_flags', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'                => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'           => ['type' => 'INT', 'unsigned' => true],
            'user_email'        => ['type' => 'VARCHAR', 'constraint' => 190],
            'workspace_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'conversation_id'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'conversation_uuid' => ['type' => 'CHAR', 'constraint' => 36, 'null' => true],
            'title'             => ['type' => 'VARCHAR', 'constraint' => 190],
            'reason'            => ['type' => 'VARCHAR', 'constraint' => 20],
            'message_count'     => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'payload'           => ['type' => 'LONGTEXT'],
            'created_at'        => ['type' => 'DATETIME'],
            'purge_at'          => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addKey('purge_at');
        $this->forge->createTable('conversation_archive', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addColumn('api_request_logs', [
            'prompt_text'   => ['type' => 'MEDIUMTEXT', 'null' => true, 'after' => 'request_id'],
            'response_text' => ['type' => 'MEDIUMTEXT', 'null' => true, 'after' => 'prompt_text'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('api_request_logs', ['prompt_text', 'response_text']);
        $this->forge->dropTable('conversation_archive', true);
        $this->forge->dropTable('content_flags', true);
    }
}
