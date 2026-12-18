<?php

namespace App\Database\Migrations;

use App\Libraries\Skills;
use CodeIgniter\Database\Migration;

/** Data awal skills AI + fitur paket image_generation & web_research (idempoten). */
class SeedSkills extends Migration
{
    public function up(): void
    {
        Skills::ensureDefaults();
    }

    public function down(): void
    {
        $this->db->table('skills')->whereIn('code', array_column(Skills::DEFAULTS, 0))->delete();
        $this->db->table('plan_features')->whereIn('feature_key', array_keys(Skills::PLAN_FEATURES))->delete();
    }
}
