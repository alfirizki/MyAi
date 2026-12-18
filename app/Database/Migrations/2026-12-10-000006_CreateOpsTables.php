<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Audit log admin immutable (dijaga trigger MariaDB) dan event operasi (backup/restore). */
class CreateOpsTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'             => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'actor_user_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'action'         => ['type' => 'VARCHAR', 'constraint' => 60],
            'target_type'    => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'target_id'      => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'details_json'   => ['type' => 'TEXT'],
            'correlation_id' => ['type' => 'CHAR', 'constraint' => 32],
            'ip'             => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'created_at'     => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['action', 'created_at']);
        $this->forge->addKey(['actor_user_id', 'created_at']);
        $this->forge->addKey(['target_type', 'target_id']);
        $this->forge->createTable('audit_logs', true, ['ENGINE' => 'InnoDB']);

        // Immutable: tolak UPDATE/DELETE di level database.
        $this->db->query("CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs bersifat immutable'");
        $this->db->query("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs bersifat immutable'");

        $this->forge->addField([
            'id'           => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'operation'    => ['type' => 'VARCHAR', 'constraint' => 30],
            'status'       => ['type' => 'ENUM', 'constraint' => ['started', 'succeeded', 'failed']],
            'backup_id'    => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'details_json' => ['type' => 'TEXT'],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('created_at');
        $this->forge->createTable('ops_events', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->db->query('DROP TRIGGER IF EXISTS audit_logs_no_update');
        $this->db->query('DROP TRIGGER IF EXISTS audit_logs_no_delete');
        $this->forge->dropTable('ops_events', true);
        $this->forge->dropTable('audit_logs', true);
    }
}
