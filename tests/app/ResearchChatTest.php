<?php

use App\Api\ChatApi;
use App\Libraries\Auth;
use App\Libraries\SafeHttp;
use App\Libraries\Secrets;
use App\Libraries\Settings;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/**
 * Alur lengkap di chat: pesan → skill Riset dipilih otomatis → mesin pencari → hasil pencarian masuk ke prompt AI
 * → jawaban tersimpan beserta sumber. Jaringan (provider AI & mesin pencari) diganti SafeHttp::$fake.
 *
 * @internal
 */
final class ResearchChatTest extends DbTestCase
{
    private array $prompts = [];

    protected function tearDown(): void
    {
        SafeHttp::$fake = null;
        $this->login(null);
        parent::tearDown();
    }

    private function login(?array $user): void
    {
        $r = new ReflectionClass(Auth::class);
        $r->setStaticPropertyValue('user', $user);
        $r->setStaticPropertyValue('resolved', $user !== null);
    }

    private function setUpChat(string $plan = 'pro'): array
    {
        $db = db_connect();
        $db->table('models')->update(['is_default' => 0]);
        $db->table('providers')->insert(['name' => 'AI uji', 'url' => 'https://ai.uji.example/v1', 'api_key_enc' => Secrets::encrypt('kunci-ai'), 'active' => 1, 'created_at' => Util::now()]);
        $pid = (int) $db->insertID();
        $db->table('models')->insert(['provider_id' => $pid, 'upstream' => 'uji-model', 'name' => 'uji-model', 'active' => 1, 'is_default' => 1, 'vision_enabled' => 0]);
        [$ws, $owner] = $this->workspace($plan);
        $db->table('users')->where('id', $owner['id'])->update(['current_workspace_id' => $ws['id']]);
        $this->login($db->table('users')->where('id', $owner['id'])->get()->getRowArray());

        return [$ws, $owner];
    }

    private function fakeNetwork(array $searchRoutes): void
    {
        $this->prompts = [];
        SafeHttp::$fake = function (string $method, string $url, array $headers, ?string $body) use ($searchRoutes): array {
            $host = parse_url($url, PHP_URL_HOST);
            if ($host === 'ai.uji.example') {
                $req = json_decode((string) $body, true);
                $last = end($req['messages']);
                $this->prompts[] = is_string($last['content']) ? $last['content'] : json_encode($last['content']);
                $answer = str_contains($this->prompts[array_key_last($this->prompts)], 'Hasil pencarian web')
                    ? 'Menurut sumber [1], candi ini dibangun abad ke-9.' : 'Tanpa sumber web.';

                return ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => $answer]]],
                    'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10, 'total_tokens' => 60]])];
            }
            [$status, $resp] = $searchRoutes[$host] ?? [404, 'tidak ada'];

            return ['status' => $status, 'body' => is_string($resp) ? $resp : json_encode($resp)];
        };
    }

    private function chat(string $text): array
    {
        return (new ChatApi(service('request'), ['text' => $text, 'attachment_ids' => []]))->chat();
    }

    public function testChatUsesSearchResultsAndReturnsSources(): void
    {
        $this->setUpChat();
        Settings::set('research.provider', 'serper');
        Settings::set('research.key_serper', 'kunci-serper');
        Settings::set('research.fallback', 'none');
        Settings::flush();
        $this->fakeNetwork(['google.serper.dev' => [200, ['organic' => [
            ['title' => 'Sejarah Borobudur', 'link' => 'https://sejarah.example/borobudur', 'snippet' => 'Dibangun pada abad ke-9 oleh wangsa Syailendra.'],
        ]]]]);

        $r = $this->chat('cari di internet berita terbaru tentang candi Borobudur');

        $this->assertSame('research', $r['skill'] ?? null, 'skill Riset dipilih otomatis');
        $this->assertSame('https://sejarah.example/borobudur', $r['sources'][0]['url'] ?? null, 'sumber dikirim ke tampilan chat');
        $this->assertStringContainsString('Hasil pencarian web', end($this->prompts), 'hasil pencarian masuk ke prompt AI');
        $this->assertStringContainsString('wangsa Syailendra', end($this->prompts));
        $this->assertStringContainsString('sumber [1]', $r['answer']);
        $saved = db_connect()->table('messages')->where('role', 'assistant')->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertStringContainsString('sejarah.example', (string) $saved['meta_json'], 'sumber tersimpan di riwayat');
        $this->assertNull($r['research_error']);
    }

    public function testFallbackSearchInChat(): void
    {
        $this->setUpChat();
        Settings::set('research.provider', 'serper');
        Settings::set('research.key_serper', 'kunci-habis');
        Settings::set('research.fallback', 'wikipedia');
        Settings::flush();
        $this->fakeNetwork([
            'google.serper.dev' => [429, ['message' => 'kuota habis']],
            'id.wikipedia.org'  => [200, ['query' => ['search' => [['title' => 'Candi Borobudur', 'snippet' => 'candi Buddha abad ke-9']]]]],
        ]);
        $r = $this->chat('cari di internet tentang candi Borobudur');
        $this->assertSame('https://id.wikipedia.org/wiki/Candi_Borobudur', $r['sources'][0]['url'] ?? null);
    }

    public function testChatStillAnswersWhenSearchFails(): void
    {
        $this->setUpChat();
        Settings::set('research.provider', 'serper');
        Settings::set('research.key_serper', 'kunci-salah');
        Settings::set('research.fallback', 'none');
        Settings::flush();
        $this->fakeNetwork(['google.serper.dev' => [403, ['message' => 'Unauthorized']]]);
        $r = $this->chat('cari di internet berita terbaru tentang candi Borobudur');
        $this->assertSame('Tanpa sumber web.', $r['answer']);
        $this->assertSame('Pencarian web sedang tidak tersedia.', $r['research_error'], 'pengguna biasa melihat pesan umum');
        $saved = db_connect()->table('messages')->where('role', 'assistant')->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertStringContainsString('menolak API key', (string) $saved['meta_json'], 'penyebab teknis tersimpan untuk admin');
        $this->assertStringContainsString('Pencarian web tidak tersedia', end($this->prompts));
    }

    public function testNoticeWhenSearchNotConfigured(): void
    {
        $this->setUpChat();
        Settings::set('research.provider', 'none');
        Settings::set('research.fallback', 'none');
        Settings::flush();
        $this->fakeNetwork([]);
        $r = $this->chat('cari di internet berita terbaru tentang candi Borobudur');
        $this->assertNull($r['skill'], 'tanpa mesin pencari, skill Riset tidak dipakai');
        $this->assertSame('Pencarian web sedang tidak tersedia.', $r['research_error'], 'pengguna diberi tahu jawaban tanpa sumber web');
        $plain = $this->chat('halo apa kabar');
        $this->assertNull($plain['research_error'], 'chat biasa tanpa catatan');
    }
}
