<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Toko: paket token tambahan (dibeli per workspace, dipakai setelah kuota token paket bulanan habis).
 * - token_packs: katalog yang diatur admin.
 * - token_grants: token yang dimiliki workspace (pembelian / pemberian admin), dengan sisa & masa berlaku.
 * - invoices.kind += 'tokens'; token_usage.pack_tokens = token yang dibebankan ke paket token.
 */
class TokenStore extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'code'        => ['type' => 'VARCHAR', 'constraint' => 40],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 80],
            'description' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'tokens'      => ['type' => 'BIGINT', 'unsigned' => true],
            'price_minor' => ['type' => 'INT', 'unsigned' => true],
            'currency'    => ['type' => 'CHAR', 'constraint' => 3, 'default' => 'IDR'],
            'valid_days'  => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true],
            'highlight'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'active'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'sort_order'  => ['type' => 'INT', 'default' => 0],
            'created_at'  => ['type' => 'DATETIME'],
            'updated_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('code');
        $this->forge->createTable('token_packs', true, ['ENGINE' => 'InnoDB']);

        $this->db->query("ALTER TABLE invoices MODIFY kind ENUM('subscription','topup','tokens') NOT NULL DEFAULT 'subscription'");
        $this->forge->addColumn('invoices', [
            'token_pack_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'credit_micros'],
            'tokens'        => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true, 'after' => 'token_pack_id'],
        ]);
        $this->db->query('ALTER TABLE invoices ADD CONSTRAINT invoices_token_pack_fk FOREIGN KEY (token_pack_id) REFERENCES token_packs(id) ON DELETE SET NULL ON UPDATE CASCADE');

        $this->forge->addField([
            'id'           => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'workspace_id' => ['type' => 'INT', 'unsigned' => true],
            'kind'         => ['type' => 'ENUM', 'constraint' => ['purchase', 'adjustment'], 'default' => 'purchase'],
            'pack_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'invoice_id'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'tokens'       => ['type' => 'BIGINT'],
            'tokens_left'  => ['type' => 'BIGINT', 'default' => 0],
            'expires_at'   => ['type' => 'DATETIME', 'null' => true],
            'actor_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'note'         => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['workspace_id', 'expires_at']);
        $this->forge->addUniqueKey('invoice_id');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('pack_id', 'token_packs', 'id', 'SET NULL', 'CASCADE');
        $this->forge->addForeignKey('invoice_id', 'invoices', 'id', 'SET NULL', 'CASCADE');
        $this->forge->addForeignKey('actor_id', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('token_grants', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addColumn('token_usage', [
            'pack_tokens' => ['type' => 'BIGINT', 'null' => true, 'after' => 'charged'],
        ]);

        // Katalog awal — ubah harga/isi di Dashboard → Toko.
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('token_packs')->insertBatch([
            ['code' => 'token-200k', 'name' => 'Paket Hemat', 'description' => 'Cocok untuk kebutuhan ringan saat kuota bulanan habis.', 'tokens' => 200000, 'price_minor' => 20000, 'currency' => 'IDR', 'valid_days' => 30, 'highlight' => 0, 'active' => 1, 'sort_order' => 1, 'created_at' => $now],
            ['code' => 'token-1m', 'name' => 'Paket Populer', 'description' => 'Pilihan paling banyak dibeli: hemat 15% per token.', 'tokens' => 1000000, 'price_minor' => 85000, 'currency' => 'IDR', 'valid_days' => 60, 'highlight' => 1, 'active' => 1, 'sort_order' => 2, 'created_at' => $now],
            ['code' => 'token-5m', 'name' => 'Paket Bisnis', 'description' => 'Untuk tim dengan pemakaian tinggi: hemat 25% per token.', 'tokens' => 5000000, 'price_minor' => 375000, 'currency' => 'IDR', 'valid_days' => 90, 'highlight' => 0, 'active' => 1, 'sort_order' => 3, 'created_at' => $now],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('token_usage', ['pack_tokens']);
        $this->forge->dropTable('token_grants', true);
        $this->db->query('ALTER TABLE invoices DROP FOREIGN KEY invoices_token_pack_fk');
        $this->forge->dropColumn('invoices', ['token_pack_id', 'tokens']);
        $this->db->query("DELETE FROM invoices WHERE kind = 'tokens'");
        $this->db->query("ALTER TABLE invoices MODIFY kind ENUM('subscription','topup') NOT NULL DEFAULT 'subscription'");
        $this->forge->dropTable('token_packs', true);
    }
}
