<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Paket, entitlement, langganan workspace, invoice, dan event webhook pembayaran. */
class CreateBillingTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'code'             => ['type' => 'VARCHAR', 'constraint' => 40],
            'name'             => ['type' => 'VARCHAR', 'constraint' => 80],
            'description'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'price_minor'      => ['type' => 'BIGINT', 'unsigned' => true, 'default' => 0],
            'currency'         => ['type' => 'CHAR', 'constraint' => 3, 'default' => 'IDR'],
            'billing_interval' => ['type' => 'ENUM', 'constraint' => ['none', 'month', 'year'], 'default' => 'month'],
            'active'           => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'sort_order'       => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('code');
        $this->forge->createTable('plans', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'plan_id'      => ['type' => 'INT', 'unsigned' => true],
            'feature_key'  => ['type' => 'VARCHAR', 'constraint' => 60],
            'enabled'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'quota_limit'  => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'quota_period' => ['type' => 'ENUM', 'constraint' => ['month', 'total'], 'default' => 'month'],
        ]);
        $this->forge->addPrimaryKey(['plan_id', 'feature_key']);
        $this->forge->addForeignKey('plan_id', 'plans', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('plan_features', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'                   => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'workspace_id'         => ['type' => 'INT', 'unsigned' => true],
            'plan_id'              => ['type' => 'INT', 'unsigned' => true],
            'status'               => ['type' => 'ENUM', 'constraint' => ['trialing', 'active', 'past_due', 'grace', 'canceled', 'expired'], 'default' => 'active'],
            'starts_at'            => ['type' => 'DATETIME'],
            'current_period_start' => ['type' => 'DATETIME', 'null' => true],
            'current_period_end'   => ['type' => 'DATETIME', 'null' => true],
            'trial_ends_at'        => ['type' => 'DATETIME', 'null' => true],
            'grace_ends_at'        => ['type' => 'DATETIME', 'null' => true],
            'canceled_at'          => ['type' => 'DATETIME', 'null' => true],
            'created_at'           => ['type' => 'DATETIME', 'null' => true],
            'updated_at'           => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('workspace_id');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('plan_id', 'plans', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('subscriptions', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'workspace_id'   => ['type' => 'INT', 'unsigned' => true],
            'invoice_number' => ['type' => 'VARCHAR', 'constraint' => 40],
            'amount_minor'   => ['type' => 'BIGINT', 'unsigned' => true],
            'currency'       => ['type' => 'CHAR', 'constraint' => 3, 'default' => 'IDR'],
            'status'         => ['type' => 'ENUM', 'constraint' => ['draft', 'open', 'paid', 'void', 'uncollectible', 'refunded'], 'default' => 'open'],
            'external_id'    => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'due_at'         => ['type' => 'DATETIME', 'null' => true],
            'paid_at'        => ['type' => 'DATETIME', 'null' => true],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('invoice_number');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('invoices', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'          => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'provider'    => ['type' => 'VARCHAR', 'constraint' => 40],
            'event_id'    => ['type' => 'VARCHAR', 'constraint' => 120],
            'event_type'  => ['type' => 'VARCHAR', 'constraint' => 80],
            'status'      => ['type' => 'ENUM', 'constraint' => ['received', 'processed', 'ignored', 'failed'], 'default' => 'received'],
            'payload'     => ['type' => 'MEDIUMTEXT'],
            'error'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'received_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['provider', 'event_id']);
        $this->forge->createTable('payment_events', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        foreach (['payment_events', 'invoices', 'subscriptions', 'plan_features', 'plans'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}
