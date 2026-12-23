<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 1.25.0: profil wajib (jenis kelamin, negara, provinsi, kab/kota), foto profil,
 * dan awal siklus kuota paket Free (dihitung sejak pemakaian pertama).
 */
class UserProfileWib extends Migration
{
    private const USER_COLUMNS = [
        'gender'               => ['type' => 'ENUM', 'constraint' => ['male', 'female'], 'null' => true],
        'country'              => ['type' => 'CHAR', 'constraint' => 2, 'null' => true],
        'province'             => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
        'province_code'        => ['type' => 'VARCHAR', 'constraint' => 2, 'null' => true],
        'city'                 => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
        'city_code'            => ['type' => 'VARCHAR', 'constraint' => 4, 'null' => true],
        'avatar'               => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
        'avatar_updated_at'    => ['type' => 'DATETIME', 'null' => true],
        'profile_completed_at' => ['type' => 'DATETIME', 'null' => true],
        // 1 = akun daftar manual yang wajib verifikasi email sebelum bisa masuk (akun lama tidak terdampak).
        'verify_required'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
    ];

    public function up(): void
    {
        foreach (self::USER_COLUMNS as $col => $def) {
            if (! $this->hasColumn('users', $col)) {
                $this->forge->addColumn('users', [$col => $def]);
            }
        }
        if (! $this->hasColumn('workspaces', 'free_cycle_start')) {
            $this->forge->addColumn('workspaces', ['free_cycle_start' => ['type' => 'DATETIME', 'null' => true]]);
        }
        // Workspace yang sudah pernah memakai token: siklus dimulai dari pemakaian pertamanya.
        $ws = $this->db->prefixTable('workspaces');
        $tu = $this->db->prefixTable('token_usage');
        $this->db->query("UPDATE {$ws} w JOIN (SELECT workspace_id, MIN(created_at) AS first_use FROM {$tu} WHERE workspace_id IS NOT NULL GROUP BY workspace_id) t
            ON t.workspace_id = w.id SET w.free_cycle_start = t.first_use WHERE w.free_cycle_start IS NULL");
    }

    public function down(): void
    {
        if ($this->hasColumn('workspaces', 'free_cycle_start')) {
            $this->forge->dropColumn('workspaces', 'free_cycle_start');
        }
        foreach (array_keys(self::USER_COLUMNS) as $col) {
            if ($this->hasColumn('users', $col)) {
                $this->forge->dropColumn('users', $col);
            }
        }
    }

    /** Cek kolom langsung ke information_schema (fieldExists() memakai cache yang basi saat rollback + migrasi ulang dalam satu proses). */
    private function hasColumn(string $table, string $column): bool
    {
        return (bool) $this->db->query('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->db->prefixTable($table), $column])->getRowArray();
    }
}
