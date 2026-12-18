<?php

namespace App\Database\Migrations;

use App\Libraries\Skills;
use CodeIgniter\Database\Migration;

/** Kata kunci pemicu skill otomatis (skill & format dipilih dari isi pesan). */
class SkillKeywords extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('skills', [
            'keywords' => ['type' => 'VARCHAR', 'constraint' => 600, 'null' => true, 'after' => 'placeholder'],
        ]);
        foreach (Skills::DEFAULT_KEYWORDS as $code => $keywords) {
            $this->db->table('skills')->where('code', $code)->where('keywords IS NULL')->update(['keywords' => $keywords]);
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('skills', 'keywords');
    }
}
