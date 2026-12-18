<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Login dengan Google (OpenID Connect): tautan akun Google + penanda akun tanpa kata sandi. */
class GoogleLogin extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('users', [
            'google_sub'   => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true, 'after' => 'password_hash'],
            'password_set' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'after' => 'google_sub'],
        ]);
        $this->db->query('CREATE UNIQUE INDEX uniq_users_google_sub ON ' . $this->db->prefixTable('users') . ' (google_sub)');
        $this->db->query("ALTER TABLE " . $this->db->prefixTable('login_history') . " MODIFY outcome ENUM('success','failed','registered','locked','two_factor_failed','google') NOT NULL");
    }

    public function down(): void
    {
        $this->db->query("UPDATE " . $this->db->prefixTable('login_history') . " SET outcome = 'success' WHERE outcome = 'google'");
        $this->db->query("ALTER TABLE " . $this->db->prefixTable('login_history') . " MODIFY outcome ENUM('success','failed','registered','locked','two_factor_failed') NOT NULL");
        $this->db->query('DROP INDEX uniq_users_google_sub ON ' . $this->db->prefixTable('users'));
        $this->forge->dropColumn('users', ['google_sub', 'password_set']);
    }
}
