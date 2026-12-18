<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Checksum file migrasi (sha256) untuk mendeteksi file migrasi yang diubah setelah diterapkan. */
class CreateMigrationChecksums extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'version'     => ['type' => 'VARCHAR', 'constraint' => 32],
            'class'       => ['type' => 'VARCHAR', 'constraint' => 190],
            'checksum'    => ['type' => 'CHAR', 'constraint' => 64],
            'recorded_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('version');
        $this->forge->createTable('migration_checksums', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('migration_checksums', true);
    }
}
