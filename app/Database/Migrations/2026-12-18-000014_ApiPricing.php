<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Harga per token per model + saldo prabayar workspace untuk layanan API.
 * Satuan uang internal: micro-rupiah (1 Rupiah = 1.000.000) agar biaya per token tidak terpotong pembulatan.
 * Harga model disimpan sebagai Rupiah per 1 juta token, sehingga biaya (micro-rupiah) = token × harga.
 */
class ApiPricing extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('models', [
            'price_input'  => ['type' => 'DECIMAL', 'constraint' => '14,4', 'null' => true, 'after' => 'vision_enabled'],
            'price_output' => ['type' => 'DECIMAL', 'constraint' => '14,4', 'null' => true, 'after' => 'price_input'],
            'cost_input'   => ['type' => 'DECIMAL', 'constraint' => '14,4', 'null' => true, 'after' => 'price_output'],
            'cost_output'  => ['type' => 'DECIMAL', 'constraint' => '14,4', 'null' => true, 'after' => 'cost_input'],
        ]);
        $this->forge->addColumn('token_usage', [
            'cost_micros'          => ['type' => 'BIGINT', 'null' => true, 'after' => 'total_tokens'],
            'upstream_cost_micros' => ['type' => 'BIGINT', 'null' => true, 'after' => 'cost_micros'],
            'hold_micros'          => ['type' => 'BIGINT', 'null' => true, 'after' => 'upstream_cost_micros'],
            'charged'              => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'hold_micros'],
        ]);
        $this->forge->addColumn('workspaces', [
            'credit_micros' => ['type' => 'BIGINT', 'default' => 0, 'after' => 'name'],
        ]);
        $this->forge->addColumn('invoices', [
            'kind'          => ['type' => 'ENUM', 'constraint' => ['subscription', 'topup'], 'default' => 'subscription', 'after' => 'plan_id'],
            'credit_micros' => ['type' => 'BIGINT', 'null' => true, 'after' => 'kind'],
        ]);

        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'workspace_id'  => ['type' => 'INT', 'unsigned' => true],
            'amount_micros' => ['type' => 'BIGINT'],
            'balance_after' => ['type' => 'BIGINT'],
            'kind'          => ['type' => 'ENUM', 'constraint' => ['topup', 'adjustment', 'refund'], 'default' => 'topup'],
            'invoice_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'actor_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'note'          => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['workspace_id', 'id']);
        $this->forge->addUniqueKey('invoice_id');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('invoice_id', 'invoices', 'id', 'SET NULL', 'CASCADE');
        $this->forge->addForeignKey('actor_id', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('credit_ledger', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('credit_ledger', true);
        $this->forge->dropColumn('invoices', ['kind', 'credit_micros']);
        $this->forge->dropColumn('workspaces', ['credit_micros']);
        $this->forge->dropColumn('token_usage', ['cost_micros', 'upstream_cost_micros', 'hold_micros', 'charged']);
        $this->forge->dropColumn('models', ['price_input', 'price_output', 'cost_input', 'cost_output']);
    }
}
