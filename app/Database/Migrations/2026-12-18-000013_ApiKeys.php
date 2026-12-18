<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Layanan API AI (OpenAI-compatible /v1): API key per pengguna & workspace,
 * pencatatan pemakaian token per key, dan fitur paket `api_access`.
 */
class ApiKeys extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                  => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'public_id'           => ['type' => 'CHAR', 'constraint' => 16],
            'user_id'             => ['type' => 'INT', 'unsigned' => true],
            'workspace_id'        => ['type' => 'INT', 'unsigned' => true],
            'name'                => ['type' => 'VARCHAR', 'constraint' => 80],
            'key_prefix'          => ['type' => 'VARCHAR', 'constraint' => 20],
            'key_hash'            => ['type' => 'CHAR', 'constraint' => 64],
            'rpm_limit'           => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true],
            'monthly_token_limit' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'allowed_models'      => ['type' => 'VARCHAR', 'constraint' => 1000, 'null' => true],
            'last_used_at'        => ['type' => 'DATETIME', 'null' => true],
            'last_ip'             => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'expires_at'          => ['type' => 'DATETIME', 'null' => true],
            'revoked_at'          => ['type' => 'DATETIME', 'null' => true],
            'created_at'          => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('public_id');
        $this->forge->addUniqueKey('key_hash');
        $this->forge->addKey(['user_id', 'revoked_at']);
        $this->forge->addKey('workspace_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('api_keys', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addColumn('token_usage', [
            'api_key_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'conversation_id'],
            'source'     => ['type' => 'ENUM', 'constraint' => ['chat', 'api'], 'default' => 'chat', 'after' => 'api_key_id'],
        ]);
        $usage = $this->db->prefixTable('token_usage');
        $this->db->query("CREATE INDEX api_key_id_created_at ON {$usage} (api_key_id, created_at)");
        $this->db->query("ALTER TABLE {$usage} ADD CONSTRAINT token_usage_api_key_id_foreign FOREIGN KEY (api_key_id) REFERENCES "
            . $this->db->prefixTable('api_keys') . ' (id) ON DELETE SET NULL ON UPDATE CASCADE');

        // Fitur paket: api_access. Batas = jumlah request API per bulan (NULL = tanpa batas).
        $defaults = ['free' => [0, null], 'pro' => [1, 20000], 'business' => [1, null]];
        foreach ($this->db->table('plans')->select('id, code')->get()->getResultArray() as $plan) {
            [$enabled, $limit] = $defaults[$plan['code']] ?? [1, null];
            if (! $this->db->table('plan_features')->where(['plan_id' => $plan['id'], 'feature_key' => 'api_access'])->countAllResults()) {
                $this->db->table('plan_features')->insert(['plan_id' => $plan['id'], 'feature_key' => 'api_access', 'enabled' => $enabled, 'quota_limit' => $limit, 'quota_period' => 'month']);
            }
        }
    }

    public function down(): void
    {
        $this->db->table('plan_features')->where('feature_key', 'api_access')->delete();
        $usage = $this->db->prefixTable('token_usage');
        $this->db->query("ALTER TABLE {$usage} DROP FOREIGN KEY token_usage_api_key_id_foreign");
        $this->db->query("DROP INDEX api_key_id_created_at ON {$usage}");
        $this->forge->dropColumn('token_usage', ['api_key_id', 'source']);
        $this->forge->dropTable('api_keys', true);
    }
}
