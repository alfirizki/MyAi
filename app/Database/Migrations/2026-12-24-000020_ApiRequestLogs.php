<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 1.20.0: riwayat permintaan API per kunci (termasuk yang gagal), batas biaya bulanan
 * dan daftar IP yang diizinkan per API key.
 */
class ApiRequestLogs extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'api_key_id'        => ['type' => 'INT', 'unsigned' => true],
            'user_id'           => ['type' => 'INT', 'unsigned' => true],
            'workspace_id'      => ['type' => 'INT', 'unsigned' => true],
            'usage_id'          => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'endpoint'          => ['type' => 'VARCHAR', 'constraint' => 32],
            'model'             => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'status'            => ['type' => 'SMALLINT', 'unsigned' => true],
            'error_code'        => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
            'error_message'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'stream'            => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'prompt_tokens'     => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'completion_tokens' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'cost_micros'       => ['type' => 'BIGINT', 'default' => 0],
            'duration_ms'       => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'ip'                => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'request_id'        => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'created_at'        => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['api_key_id', 'created_at']);
        $this->forge->addKey(['workspace_id', 'created_at']);
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addKey('created_at');
        $this->forge->addForeignKey('api_key_id', 'api_keys', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('api_request_logs', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addColumn('api_keys', [
            'monthly_cost_limit' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true, 'after' => 'monthly_token_limit'],
            'allowed_ips'        => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true, 'after' => 'allowed_models'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('api_keys', ['monthly_cost_limit', 'allowed_ips']);
        $this->forge->dropTable('api_request_logs', true);
    }
}
