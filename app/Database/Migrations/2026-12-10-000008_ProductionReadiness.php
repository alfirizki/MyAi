<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Kesiapan produksi: pengaturan sistem terenkripsi, rate limit bersama (MariaDB),
 * metrik API per menit, skills AI, metadata pesan, checkout billing.
 */
class ProductionReadiness extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'key'        => ['type' => 'VARCHAR', 'constraint' => 80],
            'value'      => ['type' => 'MEDIUMTEXT', 'null' => true],
            'is_secret'  => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'updated_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('key');
        $this->forge->createTable('settings', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'bucket_key'   => ['type' => 'CHAR', 'constraint' => 64],
            'hits'         => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'window_start' => ['type' => 'INT', 'unsigned' => true],
            'expires_at'   => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addPrimaryKey('bucket_key');
        $this->forge->addKey('expires_at');
        $this->forge->createTable('rate_limits', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'bucket'       => ['type' => 'DATETIME'],
            'action'       => ['type' => 'VARCHAR', 'constraint' => 60],
            'status_class' => ['type' => 'CHAR', 'constraint' => 3],
            'count'        => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'total_ms'     => ['type' => 'BIGINT', 'unsigned' => true, 'default' => 0],
            'max_ms'       => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'slow'         => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
        ]);
        $this->forge->addPrimaryKey(['bucket', 'action', 'status_class']);
        $this->forge->createTable('api_metrics', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'code'            => ['type' => 'VARCHAR', 'constraint' => 40],
            'name'            => ['type' => 'VARCHAR', 'constraint' => 80],
            'icon'            => ['type' => 'VARCHAR', 'constraint' => 40, 'default' => 'wand-magic-sparkles'],
            'description'     => ['type' => 'VARCHAR', 'constraint' => 255],
            'system_prompt'   => ['type' => 'TEXT'],
            'capability'      => ['type' => 'ENUM', 'constraint' => ['chat', 'image', 'research'], 'default' => 'chat'],
            'default_format'  => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'allowed_formats' => ['type' => 'VARCHAR', 'constraint' => 80, 'default' => ''],
            'plan_feature'    => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
            'placeholder'     => ['type' => 'VARCHAR', 'constraint' => 160, 'null' => true],
            'active'          => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'sort_order'      => ['type' => 'INT', 'default' => 0],
            'updated_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('code');
        $this->forge->createTable('skills', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addColumn('messages', [
            'skill_code' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true, 'after' => 'model_id'],
            'meta_json'  => ['type' => 'TEXT', 'null' => true, 'after' => 'skill_code'],
        ]);
        $this->forge->addColumn('generated_documents', [
            'kind' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'document', 'after' => 'name'],
        ]);
        $this->forge->addColumn('invoices', [
            'plan_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'workspace_id'],
            'gateway'      => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true, 'after' => 'status'],
            'months'       => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 1, 'after' => 'gateway'],
            'checkout_url' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true, 'after' => 'external_id'],
            'created_by'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('invoices', ['plan_id', 'gateway', 'months', 'checkout_url', 'created_by']);
        $this->forge->dropColumn('generated_documents', 'kind');
        $this->forge->dropColumn('messages', ['skill_code', 'meta_json']);
        foreach (['skills', 'api_metrics', 'rate_limits', 'settings'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
