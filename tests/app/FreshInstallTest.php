<?php

use App\Libraries\Entitlements;
use App\Libraries\Skills;
use Tests\Support\DbTestCase;

/**
 * Instalasi baru: migrate --all dari database kosong + ChatAISeeder harus menghasilkan data bawaan lengkap.
 *
 * @internal
 */
final class FreshInstallTest extends DbTestCase
{
    public function testDefaultPlanFeatures(): void
    {
        $f = [];
        foreach (db_connect()->table('plan_features f')->select('p.code, f.feature_key, f.enabled, f.quota_limit')->join('plans p', 'p.id = f.plan_id')->get()->getResultArray() as $r) {
            $f[$r['code']][$r['feature_key']] = $r;
        }
        $this->assertSame('0', (string) $f['free']['api_access']['enabled'], 'paket Free tanpa akses API');
        $this->assertSame('20000', (string) $f['pro']['api_access']['quota_limit']);
        $this->assertNull($f['business']['api_access']['quota_limit']);
        $this->assertSame('0', (string) $f['free']['model_choice']['enabled'], 'paket Free tidak bisa pilih model');
        $this->assertSame('1', (string) $f['pro']['model_choice']['enabled']);
        $this->assertSame('1', (string) $f['business']['model_choice']['enabled']);
        foreach (['free', 'pro', 'business'] as $plan) {
            $this->assertArrayHasKey('image_generation', $f[$plan]);
            $this->assertArrayHasKey('web_research', $f[$plan]);
            $this->assertArrayHasKey('tokens', $f[$plan]);
        }
        [$ws] = $this->workspace('free');
        $this->assertFalse(Entitlements::feature((int) $ws['id'], 'api_access')['enabled']);
    }

    public function testDefaultSkillsWithKeywordsAndTokenPacks(): void
    {
        $skills = db_connect()->table('skills')->get()->getResultArray();
        $this->assertCount(count(Skills::DEFAULTS), $skills);
        foreach ($skills as $s) {
            $this->assertNotEmpty($s['keywords'], 'kata kunci skill ' . $s['code']);
        }
        $this->assertSame(3, db_connect()->table('token_packs')->where('active', 1)->countAllResults());
    }
}
