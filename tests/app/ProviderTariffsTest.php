<?php

declare(strict_types=1);

namespace Tests\App;

use App\Libraries\ProviderTariffs;
use App\Libraries\Settings;
use App\Libraries\Secrets;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/** @internal */
final class ProviderTariffsTest extends DbTestCase
{
    public function testSellPriceRoundsUp(): void
    {
        $this->assertSame(600.0, ProviderTariffs::sellPrice(500.0, 20));
        $this->assertSame(800.0, ProviderTariffs::sellPrice(666.6667, 20));
        $this->assertNull(ProviderTariffs::sellPrice(null, 20));
        $this->assertSame(500.0, ProviderTariffs::sellPrice(500.0, 0));
    }

    public function testParseTokenkuCatalog(): void
    {
        $pricing = ['billing_mode' => 'credits', 'input_per_million' => 1_000_000, 'output_per_million' => 1_000_000, 'per_image' => null, 'multiplier_bps' => 20000];
        $items = [
            ['id' => 'gpt-6-sol', 'effective_multiplier' => 2.0, 'pricing' => $pricing],
            ['id' => 'gpt-6-luna', 'effective_multiplier' => 1.3, 'pricing' => ['multiplier_bps' => 13000] + $pricing],
            ['id' => 'auto', 'multiplier_range' => [1.3, 2.0]],
            ['id' => 'img', 'effective_multiplier' => 1.0, 'pricing' => ['billing_mode' => 'monetary', 'input_per_million' => null, 'output_per_million' => null, 'per_image' => 500_000_000_000]],
        ];
        $c = ProviderTariffs::parseTokenku($items, 3000);
        $this->assertEqualsWithDelta(666.6667, $c['gpt-6-sol'][0], 0.001);
        $this->assertEqualsWithDelta(666.6667, $c['gpt-6-sol'][1], 0.001);
        $this->assertEqualsWithDelta(433.3333, $c['gpt-6-luna'][0], 0.001);
        $this->assertEqualsWithDelta(666.6667, $c['auto'][1], 0.001, 'model Auto memakai pengali tertinggi');
        $this->assertEqualsWithDelta(500.0, $c['img'][2], 0.001);
        $this->assertNull($c['img'][0]);
    }

    public function testRepriceAllUsesMarkupSetting(): void
    {
        $db = db_connect();
        $db->table('providers')->insert(['name' => 'TK test', 'url' => 'https://tokenku.cloud/v1', 'api_key_enc' => Secrets::encrypt('k'), 'active' => 1, 'created_at' => Util::now()]);
        $pid = (int) $db->insertID();
        $this->assertTrue(ProviderTariffs::isTokenku(['url' => 'https://tokenku.cloud/v1']));
        $this->assertFalse(ProviderTariffs::isTokenku(['url' => 'https://evil-tokenku.cloud.example/v1']));
        $db->table('models')->insert(['provider_id' => $pid, 'upstream' => 'tk-a', 'name' => 'tk-a', 'active' => 0, 'is_default' => 0, 'cost_input' => 500, 'cost_output' => 1000, 'price_input' => 1, 'price_output' => 1]);
        $db->table('models')->insert(['provider_id' => $pid, 'upstream' => 'tk-b', 'name' => 'tk-b', 'active' => 0, 'is_default' => 0, 'price_input' => 77]);
        Settings::set('billing.markup_percent', 20);
        ProviderTariffs::repriceAll();
        $a = $db->table('models')->where('upstream', 'tk-a')->get()->getRowArray();
        $b = $db->table('models')->where('upstream', 'tk-b')->get()->getRowArray();
        $this->assertEqualsWithDelta(600, (float) $a['price_input'], 0.001);
        $this->assertEqualsWithDelta(77, (float) $b['price_input'], 0.001, 'model tanpa modal tidak diubah');
        $this->assertEqualsWithDelta(1200, (float) $a['price_output'], 0.001);
    }

    public function testSyncTokenkuProviderFromCatalog(): void
    {
        $db = db_connect();
        $db->table('providers')->insert(['name' => 'Tokenku uji', 'url' => 'https://tokenku.cloud/v1', 'api_key_enc' => Secrets::encrypt('k'), 'active' => 1, 'created_at' => Util::now()]);
        $p = $db->table('providers')->where('id', $db->insertID())->get()->getRowArray();
        $db->table('models')->insert(['provider_id' => $p['id'], 'upstream' => 'gpt-6-sol', 'name' => 'Jhon Sol', 'active' => 1, 'is_default' => 0]);
        $db->table('models')->insert(['provider_id' => $p['id'], 'upstream' => 'tamandata', 'name' => 'Jhon Auto', 'active' => 1, 'is_default' => 0]);
        $db->table('models')->insert(['provider_id' => $p['id'], 'upstream' => 'tidak-ada', 'name' => 'tidak-ada', 'active' => 1, 'is_default' => 0]);
        $pricing = ['billing_mode' => 'credits', 'credits_per_idr' => 100, 'input_per_million' => 1000000, 'output_per_million' => 1000000, 'per_image' => null, 'multiplier_bps' => 20000];
        \App\Libraries\SafeHttp::$fake = static function (string $method, string $url) use ($pricing): array {
            if (str_ends_with($url, '/api/catalog')) {
                return ['status' => 200, 'body' => json_encode(['data' => [
                    ['id' => 'gpt-6-sol', 'effective_multiplier' => 2.0, 'pricing' => $pricing],
                    ['id' => 'tamandata', 'multiplier_range' => [1.3, 2.0]],
                ]])];
            }

            return ['status' => 200, 'body' => json_encode(['credits_per_idr' => 3000])];
        };
        try {
            Settings::set('billing.markup_percent', 20);
            Settings::set('billing.markup_auto', true);
            $r = ProviderTariffs::syncProvider($p);
        } finally {
            \App\Libraries\SafeHttp::$fake = null;
        }
        $this->assertSame(['updated' => 2, 'missing' => 1], $r);
        $sol = $db->table('models')->where(['provider_id' => $p['id'], 'upstream' => 'gpt-6-sol'])->get()->getRowArray();
        $this->assertEqualsWithDelta(666.6667, (float) $sol['cost_input'], 0.001);
        $this->assertEqualsWithDelta(800.0, (float) $sol['price_input'], 0.001);
        $this->assertEqualsWithDelta(800.0, (float) $sol['price_output'], 0.001);
        $auto = $db->table('models')->where(['provider_id' => $p['id'], 'upstream' => 'tamandata'])->get()->getRowArray();
        $this->assertEqualsWithDelta(800.0, (float) $auto['price_output'], 0.001);
        $this->assertNull($db->table('models')->where(['provider_id' => $p['id'], 'upstream' => 'tidak-ada'])->get()->getRowArray()['price_input']);
    }
}
