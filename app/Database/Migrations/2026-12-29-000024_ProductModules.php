<?php

namespace App\Database\Migrations;

use App\Libraries\Skills;
use CodeIgniter\Database\Migration;

/**
 * 1.24.0: modul produk baru.
 * - Kuota penyimpanan & masa simpan file per paket (plan_features storage_mb, file_retention_days, projects).
 * - Instruksi khusus & memori pengguna, template prompt.
 * - Proyek percakapan + basis pengetahuan (file proyek dipotong per bagian, dicari dengan FULLTEXT).
 * - Peran staf (support, finance, moderator), pengumuman, pusat notifikasi.
 * - Template email yang bisa diubah, webhook untuk pengguna API.
 */
class ProductModules extends Migration
{
    private const OLD_OFFICE = "Anda adalah penulis dokumen bisnis profesional.\n- Ikuti kaidah bahasa Indonesia baku dan format resmi (surat dinas: kop, nomor, lampiran, perihal, salam, isi, penutup, tanda tangan; laporan: ringkasan eksekutif, latar belakang, analisis, rekomendasi).\n- Gunakan judul berjenjang, daftar, dan tabel Markdown untuk data.\n- Untuk spreadsheet (XLSX): keluarkan tabel Markdown bersih per sheet dengan judul \"## Nama sheet\", header jelas, angka tanpa pemisah ribuan, sertakan baris total yang sudah dihitung.\n- Isi placeholder yang belum diketahui dengan [kurung siku].";

    public function up(): void
    {
        $db = $this->db;
        $id = ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true];
        $uid = ['type' => 'INT', 'unsigned' => true];

        // Pengguna: instruksi khusus, memori, peran staf.
        $add = [];
        foreach ([
            'ai_about'       => ['type' => 'TEXT', 'null' => true],
            'ai_style'       => ['type' => 'TEXT', 'null' => true],
            'memory_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ] as $col => $def) {
            if (! $this->hasColumn('users', $col)) {
                $add[$col] = $def;
            }
        }
        if ($add) {
            $this->forge->addColumn('users', $add);
        }
        $db->query("ALTER TABLE users MODIFY role ENUM('user','admin','support','finance','moderator') NOT NULL DEFAULT 'user'");

        $this->forge->addField(['id' => $id, 'user_id' => $uid, 'content' => ['type' => 'VARCHAR', 'constraint' => 500],
            'source' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'manual'], 'created_at' => ['type' => 'DATETIME'], 'updated_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('user_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('user_memories', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField(['id' => $id, 'user_id' => $uid, 'title' => ['type' => 'VARCHAR', 'constraint' => 120], 'body' => ['type' => 'TEXT'],
            'uses' => ['type' => 'INT', 'unsigned' => true, 'default' => 0], 'created_at' => ['type' => 'DATETIME'], 'updated_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('user_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('prompt_templates', true, ['ENGINE' => 'InnoDB']);

        // Proyek & basis pengetahuan.
        $this->forge->addField(['id' => $id, 'uuid' => ['type' => 'CHAR', 'constraint' => 36], 'user_id' => $uid,
            'workspace_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true], 'name' => ['type' => 'VARCHAR', 'constraint' => 120],
            'description' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true], 'instructions' => ['type' => 'TEXT', 'null' => true],
            'color' => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'indigo'], 'created_at' => ['type' => 'DATETIME'], 'updated_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('uuid');
        $this->forge->addKey(['user_id', 'updated_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('projects', true, ['ENGINE' => 'InnoDB']);

        if (! $this->hasColumn('conversations', 'project_id')) {
            $this->forge->addColumn('conversations', ['project_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'workspace_id']]);
            $db->query('ALTER TABLE conversations ADD KEY conversations_project_id (project_id), ADD CONSTRAINT conversations_project_id_foreign FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL ON UPDATE CASCADE');
        }

        $this->forge->addField(['id' => $id, 'project_id' => $uid, 'user_id' => $uid, 'name' => ['type' => 'VARCHAR', 'constraint' => 190],
            'mime' => ['type' => 'VARCHAR', 'constraint' => 120], 'size' => ['type' => 'INT', 'unsigned' => true], 'stored_name' => ['type' => 'VARCHAR', 'constraint' => 80],
            'chars' => ['type' => 'INT', 'unsigned' => true, 'default' => 0], 'chunks' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'ocr_used' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], 'created_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('project_id');
        $this->forge->addKey('user_id');
        $this->forge->addForeignKey('project_id', 'projects', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('project_files', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField(['id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true], 'project_id' => $uid, 'file_id' => $uid,
            'idx' => ['type' => 'INT', 'unsigned' => true], 'content' => ['type' => 'TEXT']]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['project_id', 'file_id', 'idx']);
        $this->forge->addForeignKey('file_id', 'project_files', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('knowledge_chunks', true, ['ENGINE' => 'InnoDB']);
        $hasFt = $db->query("SHOW INDEX FROM knowledge_chunks WHERE Key_name = 'ft_content'")->getResultArray();
        if (! $hasFt) {
            $db->query('ALTER TABLE knowledge_chunks ADD FULLTEXT KEY ft_content (content)');
        }

        // Pengumuman & notifikasi.
        $this->forge->addField(['id' => $id, 'title' => ['type' => 'VARCHAR', 'constraint' => 160], 'body' => ['type' => 'TEXT'],
            'level' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'info'], 'audience' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'all'],
            'link' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true], 'starts_at' => ['type' => 'DATETIME', 'null' => true], 'ends_at' => ['type' => 'DATETIME', 'null' => true],
            'active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1], 'send_email' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'email_cursor' => ['type' => 'INT', 'unsigned' => true, 'default' => 0], 'email_sent' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'email_done_at' => ['type' => 'DATETIME', 'null' => true], 'created_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME'], 'updated_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['active', 'starts_at']);
        $this->forge->createTable('announcements', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField(['user_id' => $uid, 'announcement_id' => $uid, 'read_at' => ['type' => 'DATETIME', 'null' => true], 'dismissed_at' => ['type' => 'DATETIME', 'null' => true]]);
        $this->forge->addKey(['user_id', 'announcement_id'], true);
        $this->forge->addForeignKey('announcement_id', 'announcements', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('announcement_reads', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField(['id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true], 'user_id' => $uid,
            'type' => ['type' => 'VARCHAR', 'constraint' => 40], 'title' => ['type' => 'VARCHAR', 'constraint' => 160], 'body' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'link' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true], 'read_at' => ['type' => 'DATETIME', 'null' => true], 'created_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['user_id', 'read_at']);
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('notifications', true, ['ENGINE' => 'InnoDB']);

        // Template email.
        $this->forge->addField(['code' => ['type' => 'VARCHAR', 'constraint' => 40], 'subject' => ['type' => 'VARCHAR', 'constraint' => 200], 'body' => ['type' => 'TEXT'],
            'updated_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true], 'updated_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('code', true);
        $this->forge->createTable('email_templates', true, ['ENGINE' => 'InnoDB']);

        // Webhook pengguna API.
        $this->forge->addField(['id' => $id, 'user_id' => $uid, 'workspace_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'url' => ['type' => 'VARCHAR', 'constraint' => 500], 'secret_enc' => ['type' => 'TEXT'], 'events' => ['type' => 'VARCHAR', 'constraint' => 500],
            'description' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true], 'active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'failures' => ['type' => 'INT', 'unsigned' => true, 'default' => 0], 'last_status' => ['type' => 'INT', 'null' => true],
            'last_error' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true], 'last_delivery_at' => ['type' => 'DATETIME', 'null' => true],
            'disabled_reason' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true], 'created_at' => ['type' => 'DATETIME'], 'updated_at' => ['type' => 'DATETIME']]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('user_id');
        $this->forge->addKey('workspace_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('webhooks', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField(['id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true], 'webhook_id' => $uid,
            'event_id' => ['type' => 'CHAR', 'constraint' => 36], 'event' => ['type' => 'VARCHAR', 'constraint' => 60], 'payload' => ['type' => 'MEDIUMTEXT'],
            'status' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'pending'], 'attempts' => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 0],
            'response_code' => ['type' => 'INT', 'null' => true], 'response_body' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'duration_ms' => ['type' => 'INT', 'unsigned' => true, 'null' => true], 'next_attempt_at' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'created_at' => ['type' => 'DATETIME'], 'delivered_at' => ['type' => 'DATETIME', 'null' => true]]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['status', 'next_attempt_at']);
        $this->forge->addKey(['webhook_id', 'id']);
        $this->forge->addForeignKey('webhook_id', 'webhooks', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('webhook_deliveries', true, ['ENGINE' => 'InnoDB']);

        // Fitur paket baru (admin dapat mengubah di Dashboard → Billing).
        $plans = array_column($db->table('plans')->select('id, code')->get()->getResultArray(), 'id', 'code');
        $features = [
            'storage_mb'          => [['free' => 200, 'pro' => 5120, 'business' => null], 'total'],
            'file_retention_days' => [['free' => 90, 'pro' => 365, 'business' => null], 'total'],
            'projects'            => [['free' => 3, 'pro' => 50, 'business' => null], 'total'],
            'webhooks'            => [['free' => false, 'pro' => 5, 'business' => 20], 'total'],
        ];
        foreach ($features as $key => [$limits, $period]) {
            foreach ($plans as $code => $planId) {
                if ($db->table('plan_features')->where(['plan_id' => $planId, 'feature_key' => $key])->countAllResults()) {
                    continue;
                }
                $limit = array_key_exists($code, $limits) ? $limits[$code] : null;
                $db->table('plan_features')->insert(['plan_id' => $planId, 'feature_key' => $key, 'enabled' => $limit === false ? 0 : 1,
                    'quota_limit' => is_int($limit) ? $limit : null, 'quota_period' => $period]);
            }
        }

        // Prompt skill Office ikut diperbarui bila belum diubah admin.
        if ($db->tableExists('skills')) {
            foreach (Skills::DEFAULTS as $d) {
                if ($d[0] === 'office') {
                    $db->table('skills')->where(['code' => 'office', 'system_prompt' => self::OLD_OFFICE])->update(['system_prompt' => $d[9]]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['webhook_deliveries', 'webhooks', 'email_templates', 'notifications', 'announcement_reads', 'announcements', 'knowledge_chunks', 'project_files'] as $t) {
            $this->forge->dropTable($t, true);
        }
        if ($this->hasColumn('conversations', 'project_id')) {
            $fk = $this->db->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'conversations' AND CONSTRAINT_NAME = 'conversations_project_id_foreign'")->getRowArray();
            if ($fk) {
                $this->db->query('ALTER TABLE conversations DROP FOREIGN KEY conversations_project_id_foreign');
            }
            $this->forge->dropColumn('conversations', 'project_id');
        }
        foreach (['projects', 'prompt_templates', 'user_memories'] as $t) {
            $this->forge->dropTable($t, true);
        }
        $this->db->query("UPDATE users SET role = 'admin' WHERE role IN ('support','finance','moderator')");
        $this->db->query("ALTER TABLE users MODIFY role ENUM('user','admin') NOT NULL DEFAULT 'user'");
        foreach (['ai_about', 'ai_style', 'memory_enabled'] as $c) {
            if ($this->hasColumn('users', $c)) {
                $this->forge->dropColumn('users', $c);
            }
        }
        $this->db->table('plan_features')->whereIn('feature_key', ['storage_mb', 'file_retention_days', 'projects', 'webhooks'])->delete();
    }

    /** Cek kolom langsung ke information_schema (fieldExists() memakai cache yang basi saat rollback + migrasi ulang dalam satu proses). */
    private function hasColumn(string $table, string $column): bool
    {
        return (bool) $this->db->query('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->db->prefixTable($table), $column])->getRowArray();
    }
}
