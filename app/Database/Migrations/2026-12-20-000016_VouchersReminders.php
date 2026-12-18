<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Voucher diskon (batas waktu + batas penggunaan) dan catatan pengingat email.
 * - vouchers: kode diskon persen/nominal untuk paket langganan dan/atau paket token.
 * - invoices.voucher_id + discount_minor: diskon yang dipakai pada invoice (dihitung saat invoice dibuat).
 * - reminders_sent: pengingat yang sudah dikirim (satu kali per kunci) agar cron tidak mengirim ulang.
 */
class VouchersReminders extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'code'           => ['type' => 'VARCHAR', 'constraint' => 32],
            'description'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'type'           => ['type' => 'ENUM', 'constraint' => ['percent', 'fixed'], 'default' => 'percent'],
            'value'          => ['type' => 'INT', 'unsigned' => true],
            'max_discount'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'min_amount'     => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'applies_to'     => ['type' => 'ENUM', 'constraint' => ['all', 'subscription', 'tokens'], 'default' => 'all'],
            'starts_at'      => ['type' => 'DATETIME', 'null' => true],
            'ends_at'        => ['type' => 'DATETIME', 'null' => true],
            'max_uses'       => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'max_per_workspace' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'default' => 1],
            'active'         => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_by'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'     => ['type' => 'DATETIME'],
            'updated_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('code');
        $this->forge->createTable('vouchers', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addColumn('invoices', [
            'voucher_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'tokens'],
            'discount_minor' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'voucher_id'],
        ]);
        $this->db->query('ALTER TABLE invoices ADD KEY invoices_voucher_idx (voucher_id, status)');
        $this->db->query('ALTER TABLE invoices ADD CONSTRAINT invoices_voucher_fk FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL ON UPDATE CASCADE');

        $this->forge->addField([
            'id'           => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'workspace_id' => ['type' => 'INT', 'unsigned' => true],
            'kind'         => ['type' => 'VARCHAR', 'constraint' => 40],
            'ref'          => ['type' => 'VARCHAR', 'constraint' => 80],
            'recipients'   => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0],
            'sent_at'      => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['workspace_id', 'kind', 'ref']);
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('reminders_sent', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('reminders_sent', true);
        $this->db->query('ALTER TABLE invoices DROP FOREIGN KEY invoices_voucher_fk');
        $this->db->query('ALTER TABLE invoices DROP KEY invoices_voucher_idx');
        $this->forge->dropColumn('invoices', ['voucher_id', 'discount_minor']);
        $this->forge->dropTable('vouchers', true);
    }
}
