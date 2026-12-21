<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** QRIS otomatis lewat API DANA: referensi order DANA, kode QR, dan batas waktu per invoice. */
class DanaQris extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('invoices', [
            'dana_partner_ref' => ['type' => 'VARCHAR', 'constraint' => 25, 'null' => true, 'after' => 'unique_code'],
            'dana_reference_no' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true, 'after' => 'dana_partner_ref'],
            'dana_qr' => ['type' => 'TEXT', 'null' => true, 'after' => 'dana_reference_no'],
            'dana_valid_until' => ['type' => 'DATETIME', 'null' => true, 'after' => 'dana_qr'],
            'dana_checked_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'dana_valid_until'],
        ]);
        $this->db->query('CREATE UNIQUE INDEX uniq_invoices_dana_ref ON ' . $this->db->prefixTable('invoices') . ' (dana_partner_ref)');
    }

    public function down(): void
    {
        $this->db->query('DROP INDEX uniq_invoices_dana_ref ON ' . $this->db->prefixTable('invoices'));
        $this->forge->dropColumn('invoices', ['dana_partner_ref', 'dana_reference_no', 'dana_qr', 'dana_valid_until', 'dana_checked_at']);
    }
}
