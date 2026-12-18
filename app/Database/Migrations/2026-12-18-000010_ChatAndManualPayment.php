<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Penyempurnaan chat (umpan balik jawaban, model cadangan/failover, pilihan model)
 * dan pembayaran manual (QRIS DANA / transfer bank) dengan bukti bayar & verifikasi admin.
 */
class ChatAndManualPayment extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('messages', [
            'feedback' => ['type' => 'TINYINT', 'null' => true, 'after' => 'skill_code'],
        ]);
        $this->forge->addColumn('models', [
            'fallback_order' => ['type' => 'TINYINT', 'unsigned' => true, 'null' => true, 'after' => 'is_default'],
            'user_selectable' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'after' => 'fallback_order'],
        ]);
        $this->forge->addColumn('invoices', [
            'unique_code'       => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true, 'after' => 'amount_minor'],
            'proof_stored'      => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'proof_mime'        => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
            'proof_uploaded_at' => ['type' => 'DATETIME', 'null' => true],
            'payer_note'        => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'pay_method'        => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'review_note'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'reviewed_by'       => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'reviewed_at'       => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->db->query('CREATE INDEX idx_invoices_review ON invoices (status, proof_uploaded_at)');
        $this->db->query('CREATE INDEX idx_messages_conv_role ON messages (conversation_id, role, id)');
    }

    public function down(): void
    {
        $this->db->query('DROP INDEX idx_invoices_review ON invoices');
        $this->db->query('DROP INDEX idx_messages_conv_role ON messages');
        $this->forge->dropColumn('messages', ['feedback']);
        $this->forge->dropColumn('models', ['fallback_order', 'user_selectable']);
        $this->forge->dropColumn('invoices', ['unique_code', 'proof_stored', 'proof_mime', 'proof_uploaded_at', 'payer_note', 'pay_method', 'review_note', 'reviewed_by', 'reviewed_at']);
    }
}
