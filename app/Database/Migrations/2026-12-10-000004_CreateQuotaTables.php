<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Pemakaian token aktual dan kunci reservasi (inflight) per pengguna. */
class CreateQuotaTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'           => ['type' => 'INT', 'unsigned' => true],
            'workspace_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'provider_id'       => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'model_id'          => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'conversation_id'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'status'            => ['type' => 'ENUM', 'constraint' => ['pending', 'available', 'unavailable'], 'default' => 'pending'],
            'reserved_tokens'   => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'prompt_tokens'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'completion_tokens' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'total_tokens'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'        => ['type' => 'DATETIME'],
            'completed_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addKey(['workspace_id', 'created_at']);
        $this->forge->addKey(['created_at', 'provider_id', 'model_id']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'SET NULL');
        $this->forge->addForeignKey('provider_id', 'providers', 'id', 'CASCADE', 'SET NULL');
        $this->forge->addForeignKey('model_id', 'models', 'id', 'CASCADE', 'SET NULL');
        $this->forge->addForeignKey('conversation_id', 'conversations', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('token_usage', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'user_id'         => ['type' => 'INT', 'unsigned' => true],
            'usage_id'        => ['type' => 'BIGINT', 'unsigned' => true],
            'reserved_tokens' => ['type' => 'INT', 'unsigned' => true],
            'expires_at'      => ['type' => 'DATETIME'],
            'created_at'      => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('user_id');
        $this->forge->addKey('expires_at');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('usage_id', 'token_usage', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('token_inflight', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('token_inflight', true);
        $this->forge->dropTable('token_usage', true);
    }
}
