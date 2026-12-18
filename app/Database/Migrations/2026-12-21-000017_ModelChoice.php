<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Fitur paket "model_choice": boleh memilih model AI di chat. Free nonaktif (model otomatis), paket lain aktif. */
class ModelChoice extends Migration
{
    public function up(): void
    {
        foreach ($this->db->table('plans')->select('id, code')->get()->getResultArray() as $plan) {
            if (! $this->db->table('plan_features')->where(['plan_id' => $plan['id'], 'feature_key' => 'model_choice'])->countAllResults()) {
                $this->db->table('plan_features')->insert(['plan_id' => $plan['id'], 'feature_key' => 'model_choice',
                    'enabled' => $plan['code'] === 'free' ? 0 : 1, 'quota_limit' => null, 'quota_period' => 'month']);
            }
        }
    }

    public function down(): void
    {
        $this->db->table('plan_features')->where('feature_key', 'model_choice')->delete();
    }
}
