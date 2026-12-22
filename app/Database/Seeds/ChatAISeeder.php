<?php

namespace App\Database\Seeds;

use App\Libraries\Util;
use CodeIgniter\Database\Seeder;

/**
 * Data awal: paket free/pro/business beserta fitur (entitlement).
 * Idempoten: aman dijalankan ulang. Admin dibuat terpisah dengan `php spark chatai:create-admin`.
 */
class ChatAISeeder extends Seeder
{
    private const MIB = 1024 * 1024;

    public function run(): void
    {
        $plans = [
            ['free', 'Free', 'Paket awal dengan batas aman.', 0, 'none', 1, [
                'tokens' => 100000, 'attachments' => 20, 'attachment_bytes' => 10 * self::MIB, 'ocr' => 5,
                'generated_documents' => 5, 'members' => 3, 'conversation_share' => false, 'chat' => null, 'api_access' => false, 'model_choice' => false,
                'storage_mb' => 200, 'file_retention_days' => 90, 'projects' => 3, 'webhooks' => false]],
            ['pro', 'Pro', 'Kapasitas lebih besar untuk tim kecil.', 0, 'month', 2, [
                'tokens' => 1000000, 'attachments' => 500, 'attachment_bytes' => 25 * self::MIB, 'ocr' => 200,
                'generated_documents' => 200, 'members' => 15, 'conversation_share' => null, 'chat' => null, 'api_access' => 20000, 'model_choice' => null,
                'storage_mb' => 5120, 'file_retention_days' => 365, 'projects' => 50, 'webhooks' => 5]],
            ['business', 'Business', 'Kapasitas besar dan seluruh fitur.', 0, 'month', 3, [
                'tokens' => null, 'attachments' => null, 'attachment_bytes' => null, 'ocr' => null,
                'generated_documents' => null, 'members' => null, 'conversation_share' => null, 'chat' => null, 'api_access' => null, 'model_choice' => null,
                'storage_mb' => null, 'file_retention_days' => null, 'projects' => null, 'webhooks' => 20]],
        ];
        foreach ($plans as [$code, $name, $desc, $price, $interval, $sort, $features]) {
            $row = $this->db->table('plans')->where('code', $code)->get()->getRowArray();
            $data = ['code' => $code, 'name' => $name, 'description' => $desc, 'price_minor' => $price, 'currency' => 'IDR', 'billing_interval' => $interval, 'active' => 1, 'sort_order' => $sort];
            if ($row) {
                $planId = (int) $row['id'];
            } else {
                $this->db->table('plans')->insert($data);
                $planId = (int) $this->db->insertID();
            }
            foreach ($features as $key => $limit) {
                $f = ['plan_id' => $planId, 'feature_key' => $key, 'enabled' => $limit === false ? 0 : 1,
                    'quota_limit' => is_int($limit) ? $limit : null, 'quota_period' => in_array($key, ['members', 'storage_mb', 'file_retention_days', 'projects', 'webhooks'], true) ? 'total' : 'month'];
                if (! $this->db->table('plan_features')->where(['plan_id' => $planId, 'feature_key' => $key])->countAllResults()) {
                    $this->db->table('plan_features')->insert($f);
                }
            }
        }
        \App\Libraries\Skills::ensureDefaults();
        echo 'Paket: ' . $this->db->table('plans')->countAllResults() . ' · fitur: ' . $this->db->table('plan_features')->countAllResults() . ' · ' . Util::now() . " UTC\n";
    }
}
