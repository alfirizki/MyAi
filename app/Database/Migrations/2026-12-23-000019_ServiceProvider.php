<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Kelengkapan penyedia layanan AI (1.14.0):
 * jenis model (chat/embedding/gambar) + harga per gambar, tiket bantuan, refund invoice,
 * referral, data penagihan & PPN untuk faktur, dan catatan moderasi konten.
 */
class ServiceProvider extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('models', [
            'kind' => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'chat', 'after' => 'name'],
            'price_request' => ['type' => 'DECIMAL', 'constraint' => '14,4', 'null' => true, 'after' => 'cost_output'],
            'cost_request' => ['type' => 'DECIMAL', 'constraint' => '14,4', 'null' => true, 'after' => 'price_request'],
        ]);

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'number'        => ['type' => 'VARCHAR', 'constraint' => 20],
            'workspace_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'user_id'       => ['type' => 'INT', 'unsigned' => true],
            'subject'       => ['type' => 'VARCHAR', 'constraint' => 160],
            'category'      => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'general'],
            'status'        => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'open'],
            'invoice_number' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'last_reply_at' => ['type' => 'DATETIME', 'null' => true],
            'last_reply_staff' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'created_at'    => ['type' => 'DATETIME'],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('number');
        $this->forge->addKey(['user_id', 'status']);
        $this->forge->addKey(['status', 'last_reply_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('support_tickets', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'ticket_id'  => ['type' => 'INT', 'unsigned' => true],
            'user_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'is_staff'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'body'       => ['type' => 'TEXT'],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('ticket_id');
        $this->forge->addForeignKey('ticket_id', 'support_tickets', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('support_messages', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addColumn('invoices', [
            'refunded_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'paid_at'],
            'refund_minor' => ['type' => 'BIGINT', 'null' => true, 'after' => 'refunded_at'],
            'refund_note' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'refund_minor'],
            'refunded_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'refund_note'],
            'tax_minor' => ['type' => 'BIGINT', 'null' => true, 'after' => 'discount_minor'],
            'tax_rate' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true, 'after' => 'tax_minor'],
            'billing_snapshot' => ['type' => 'TEXT', 'null' => true, 'after' => 'tax_rate'],
        ]);

        $this->forge->addColumn('workspaces', [
            'billing_name' => ['type' => 'VARCHAR', 'constraint' => 160, 'null' => true],
            'billing_npwp' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            'billing_address' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'billing_email' => ['type' => 'VARCHAR', 'constraint' => 190, 'null' => true],
        ]);

        $this->forge->addColumn('users', [
            'referral_code' => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true],
            'referred_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ]);
        $this->db->query('CREATE UNIQUE INDEX uniq_users_referral ON ' . $this->db->prefixTable('users') . ' (referral_code)');

        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'referrer_id'      => ['type' => 'INT', 'unsigned' => true],
            'referred_id'      => ['type' => 'INT', 'unsigned' => true],
            'invoice_id'       => ['type' => 'INT', 'unsigned' => true],
            'workspace_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'amount_micros'    => ['type' => 'BIGINT', 'default' => 0],
            'status'           => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'credited'],
            'created_at'       => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('invoice_id');
        $this->forge->addKey('referrer_id');
        $this->forge->createTable('referral_rewards', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'workspace_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'source'       => ['type' => 'VARCHAR', 'constraint' => 10],
            'category'     => ['type' => 'VARCHAR', 'constraint' => 60],
            'action'       => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'blocked'],
            'excerpt'      => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('created_at');
        $this->forge->addKey('user_id');
        $this->forge->createTable('moderation_events', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('moderation_events', true);
        $this->forge->dropTable('referral_rewards', true);
        $this->db->query('DROP INDEX uniq_users_referral ON ' . $this->db->prefixTable('users'));
        $this->forge->dropColumn('users', ['referral_code', 'referred_by']);
        $this->forge->dropColumn('workspaces', ['billing_name', 'billing_npwp', 'billing_address', 'billing_email']);
        $this->forge->dropColumn('invoices', ['refunded_at', 'refund_minor', 'refund_note', 'refunded_by', 'tax_minor', 'tax_rate', 'billing_snapshot']);
        $this->forge->dropTable('support_messages', true);
        $this->forge->dropTable('support_tickets', true);
        $this->forge->dropColumn('models', ['kind', 'price_request', 'cost_request']);
    }
}
