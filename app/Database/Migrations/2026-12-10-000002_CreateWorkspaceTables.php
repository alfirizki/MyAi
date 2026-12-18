<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Workspace multi-tenant: workspace, anggota, undangan. */
class CreateWorkspaceTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'uuid'       => ['type' => 'CHAR', 'constraint' => 36],
            'slug'       => ['type' => 'VARCHAR', 'constraint' => 120],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 120],
            'created_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('uuid');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('workspaces', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'workspace_id' => ['type' => 'INT', 'unsigned' => true],
            'user_id'      => ['type' => 'INT', 'unsigned' => true],
            'role'         => ['type' => 'ENUM', 'constraint' => ['owner', 'admin', 'member'], 'default' => 'member'],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey(['workspace_id', 'user_id']);
        $this->forge->addKey('user_id');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('workspace_members', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'workspace_id' => ['type' => 'INT', 'unsigned' => true],
            'email'        => ['type' => 'VARCHAR', 'constraint' => 190],
            'role'         => ['type' => 'ENUM', 'constraint' => ['admin', 'member'], 'default' => 'member'],
            'token_hash'   => ['type' => 'CHAR', 'constraint' => 64],
            'expires_at'   => ['type' => 'DATETIME'],
            'accepted_at'  => ['type' => 'DATETIME', 'null' => true],
            'created_by'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('workspace_invites', true, ['ENGINE' => 'InnoDB']);

        $this->db->query('ALTER TABLE users ADD CONSTRAINT fk_users_workspace FOREIGN KEY (current_workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL ON UPDATE CASCADE');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE users DROP FOREIGN KEY fk_users_workspace');
        foreach (['workspace_invites', 'workspace_members', 'workspaces'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}
