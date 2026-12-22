<?php

use App\Libraries\ApiException;
use App\Libraries\ApiKeys;
use App\Libraries\BackupRemote;
use App\Libraries\Settings;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/**
 * 1.20.0: IP asli di belakang Cloudflare/proxy, kunci lama mai-, pembatasan IP & biaya per kunci,
 * riwayat permintaan API, tanda tangan S3 untuk salinan backup, dan domain tambahan.
 *
 * @internal
 */
final class OperationsFeaturesTest extends DbTestCase
{
    protected function tearDown(): void
    {
        service('request')->setGlobal('server', []);
        parent::tearDown();
    }

    private function server(array $vars): void
    {
        service('request')->setGlobal('server', $vars);
    }

    public function testIpInRange(): void
    {
        $this->assertTrue(Util::ipInRange('203.0.113.9', '203.0.113.0/24'));
        $this->assertFalse(Util::ipInRange('203.0.114.9', '203.0.113.0/24'));
        $this->assertTrue(Util::ipInRange('10.1.2.3', '10.0.0.0/8'));
        $this->assertTrue(Util::ipInRange('203.0.113.9', '203.0.113.9'));
        $this->assertTrue(Util::ipInRange('2606:4700::1', '2606:4700::/32'));
        $this->assertFalse(Util::ipInRange('2606:4701::1', '2606:4700::/32'));
        $this->assertFalse(Util::ipInRange('203.0.113.9', '2606:4700::/32'));
        $this->assertTrue(Util::ipInRange('172.31.0.1', '172.16.0.0/12'));
        $this->assertFalse(Util::ipInRange('172.32.0.1', '172.16.0.0/12'));
    }

    public function testRealIpBehindCloudflareTunnelAndSpoofing(): void
    {
        Settings::set('security.proxy_mode', 'auto');
        Settings::set('security.trusted_proxies', '');
        // cloudflared di mesin yang sama: header dipercaya.
        $this->server(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']);
        $this->assertSame('198.51.100.7', Util::clientIp());
        // Koneksi langsung dari internet: header palsu diabaikan.
        $this->server(['REMOTE_ADDR' => '198.51.100.20', 'HTTP_CF_CONNECTING_IP' => '1.1.1.1', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1']);
        $this->assertSame('198.51.100.20', Util::clientIp());
        // Edge Cloudflare langsung ke server.
        $this->server(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => '198.51.100.8']);
        $this->assertSame('198.51.100.8', Util::clientIp());
        // Nginx lokal: X-Forwarded-For dibaca dari kanan, entri paling kiri (dapat dipalsukan) tidak dipakai.
        $this->server(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.9']);
        $this->assertSame('198.51.100.9', Util::clientIp());
        // Mode tanpa proxy: header tidak pernah dibaca.
        Settings::set('security.proxy_mode', 'none');
        $this->server(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']);
        $this->assertSame('127.0.0.1', Util::clientIp());
        // Proxy tepercaya tambahan dari admin.
        Settings::set('security.proxy_mode', 'forwarded');
        Settings::set('security.trusted_proxies', '203.0.113.0/24');
        $this->server(['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.10']);
        $this->assertSame('198.51.100.10', Util::clientIp());
        Settings::set('security.proxy_mode', 'auto');
        Settings::set('security.trusted_proxies', '');
    }

    public function testLegacyKeysCanBeTurnedOff(): void
    {
        Settings::set('api.enabled', true);
        [$pro, $owner] = $this->workspace('pro');
        $made = ApiKeys::create($owner, (int) $pro['id'], 'Kunci lama');
        $legacy = 'mai-' . bin2hex(random_bytes(24));
        db_connect()->table('api_keys')->where('id', $made['row']['id'])->update(['key_hash' => ApiKeys::hash($legacy), 'key_prefix' => substr($legacy, 0, 14)]);
        $this->assertGreaterThanOrEqual(1, ApiKeys::legacyActiveCount());
        ApiKeys::authenticate('Bearer ' . $legacy);

        Settings::set('api.accept_legacy_keys', false);

        try {
            ApiKeys::authenticate('Bearer ' . $legacy);
            $this->fail('Kunci mai- harus ditolak setelah dimatikan');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertSame('legacy_api_key', $e->extra()['code']);
        } finally {
            Settings::set('api.accept_legacy_keys', true);
        }
    }

    public function testKeyIpAllowlist(): void
    {
        Settings::set('api.enabled', true);
        Settings::set('security.proxy_mode', 'auto');
        [$pro, $owner] = $this->workspace('pro');
        $made = ApiKeys::create($owner, (int) $pro['id'], 'Server', ['allowed_ips' => ApiKeys::parseIpList("203.0.113.0/24\n2001:db8::1")]);
        $this->server(['REMOTE_ADDR' => '203.0.113.44']);
        ApiKeys::authenticate('Bearer ' . $made['key']);
        $this->server(['REMOTE_ADDR' => '198.51.100.1']);

        try {
            ApiKeys::authenticate('Bearer ' . $made['key']);
            $this->fail('IP di luar daftar harus ditolak');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame('ip_not_allowed', $e->extra()['code']);
        }
        $this->expectException(ApiException::class);
        ApiKeys::parseIpList('bukan-ip');
    }

    public function testLogRequestAndPrune(): void
    {
        [$pro, $owner] = $this->workspace('pro');
        $made = ApiKeys::create($owner, (int) $pro['id'], 'Log');
        $ctx = ['key' => ['id' => $made['row']['id']], 'user' => $owner, 'workspace_id' => (int) $pro['id']];
        ApiKeys::logRequest($ctx, ['endpoint' => 'chat', 'model' => 'm', 'status' => 429, 'error_code' => 'rate_limit_exceeded', 'error_message' => 'Terlalu cepat', 'duration_ms' => 12]);
        $row = db_connect()->table('api_request_logs')->where('api_key_id', $made['row']['id'])->get()->getRowArray();
        $this->assertSame('rate_limit_exceeded', $row['error_code']);
        $this->assertSame(429, (int) $row['status']);

        db_connect()->table('api_request_logs')->where('id', $row['id'])->update(['created_at' => Util::now(-40 * 86400)]);
        Settings::set('api.log_days', 30);
        $this->assertGreaterThanOrEqual(1, ApiKeys::pruneLogs());
        $this->assertSame(0, db_connect()->table('api_request_logs')->where('id', $row['id'])->countAllResults());
    }

    public function testS3SignatureMatchesAwsExample(): void
    {
        // Contoh resmi "GET Object" dari dokumentasi AWS Signature Version 4 (S3).
        $empty = hash('sha256', '');
        $auth = BackupRemote::sigV4('GET', '/test.txt', '', ['host' => 'examplebucket.s3.amazonaws.com', 'range' => 'bytes=0-9', 'x-amz-content-sha256' => $empty, 'x-amz-date' => '20130524T000000Z'],
            $empty, 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', 's3', '20130524T000000Z');
        $this->assertStringEndsWith('Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $auth);
        $this->assertStringContainsString('SignedHeaders=host;range;x-amz-content-sha256;x-amz-date', $auth);
    }

    public function testExtraHostnamesFromEnv(): void
    {
        putenv('app.extraHostnames=ai.contoh.id, Chat.Contoh.ID ,bukan_host!');
        try {
            $cfg = new \Config\App();
            $this->assertContains('ai.contoh.id', $cfg->allowedHostnames);
            $this->assertContains('chat.contoh.id', $cfg->allowedHostnames);
            $this->assertCount(2, array_intersect($cfg->allowedHostnames, ['ai.contoh.id', 'chat.contoh.id', 'bukan_host!']));
        } finally {
            putenv('app.extraHostnames');
        }
    }
}
