<?php

use App\Libraries\ApiException;
use App\Libraries\ApiKeys;
use App\Libraries\Entitlements;
use App\Libraries\Settings;
use App\Libraries\Util;
use App\Libraries\Version;
use Tests\Support\DbTestCase;

/**
 * Versi aplikasi, nama aplikasi dari pengaturan, dan batasan paket Free (pilih model & API key).
 *
 * @internal
 */
final class ReleaseFeaturesTest extends DbTestCase
{
    private const LOG = "# Catatan\n\n## [1.2.0] - 2026-03-01\n- Fitur C\n- Fitur D\n\n## [1.1.0] - 2026-02-01\n- Fitur B\n\n## [1.0.0] - 2026-01-01\n- Awal\n";

    public function testParseChangelogAndNotesBetween(): void
    {
        $all = Version::parseChangelog(self::LOG);
        $this->assertSame(['1.2.0', '1.1.0', '1.0.0'], array_column($all, 'version'));
        $this->assertSame(['Fitur C', 'Fitur D'], $all[0]['items']);
        $this->assertSame('2026-03-01', $all[0]['date']);

        $notes = Version::notesBetween(self::LOG, '1.0.0', '1.2.0');
        $this->assertSame(['1.2.0', '1.1.0'], array_column($notes, 'version'));
        $this->assertSame([], Version::notesBetween(self::LOG, '1.2.0', '1.2.0'));
    }

    public function testVersionFileMatchesChangelog(): void
    {
        $current = Version::current();
        $this->assertTrue(Version::valid($current));
        $this->assertFalse(Version::valid('v1'));
        $top = Version::parseChangelog((string) file_get_contents(ROOTPATH . 'CHANGELOG.md'))[0] ?? null;
        $this->assertNotNull($top);
        $this->assertSame($current, $top['version'], 'VERSION harus sama dengan entri teratas CHANGELOG.md');
    }

    public function testAppNameFromSettings(): void
    {
        Settings::set('app.name', 'Asisten Kantor');
        Settings::flush();
        $this->assertSame('Asisten Kantor', Util::appName());

        foreach ([str_repeat('a', 41), 'Nama <b>', "Baris\nbaru"] as $bad) {
            try {
                Settings::set('app.name', $bad);
                $this->fail('Nama tidak valid diterima: ' . $bad);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }

        Settings::set('app.name', '');
        Settings::flush();
        $this->assertSame(config(\Config\ChatAI::class)->appName, Util::appName(), 'kosong = kembali ke nama bawaan');
    }

    public function testFreePlanCannotChooseModel(): void
    {
        [$free] = $this->workspace('free');
        [$pro] = $this->workspace('pro');
        $this->assertFalse(Entitlements::feature((int) $free['id'], 'model_choice')['enabled']);
        $this->assertTrue(Entitlements::feature((int) $pro['id'], 'model_choice')['enabled']);
    }

    public function testFreePlanCannotCreateApiKeyEvenInCreditMode(): void
    {
        Settings::set('api.enabled', true);
        Settings::set('api.billing_mode', 'credit');
        Settings::flush();
        [$free, $owner] = $this->workspace('free');
        try {
            ApiKeys::create($owner, (int) $free['id'], 'Kunci uji');
            $this->fail('Paket Free tidak boleh membuat API key');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getCode());
        }

        [$pro, $proOwner] = $this->workspace('pro');
        $made = ApiKeys::create($proOwner, (int) $pro['id'], 'Kunci uji');
        $this->assertNotEmpty($made);
    }
}
