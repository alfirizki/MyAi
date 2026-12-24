<?php

use App\Api\ChatApi;
use App\Libraries\Auth;
use App\Libraries\SafeHttp;
use App\Libraries\Secrets;
use App\Libraries\Settings;
use App\Libraries\UserStorage;
use App\Libraries\Util;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\DbTestCase;

/**
 * Chat → "buatkan Excel …" → AI menyerahkan docspec → dirakit & diperiksa → masalah dikirim balik → AI memperbaiki.
 *
 * @internal
 */
final class DocSpecChatTest extends DbTestCase
{
    private array $replies = [];
    private array $requests = [];

    protected function tearDown(): void
    {
        SafeHttp::$fake = null;
        $r = new ReflectionClass(Auth::class);
        $r->setStaticPropertyValue('user', null);
        $r->setStaticPropertyValue('resolved', false);
        parent::tearDown();
    }

    private function setUpChat(): array
    {
        $db = db_connect();
        $db->table('models')->update(['is_default' => 0]);
        $db->table('providers')->insert(['name' => 'AI uji', 'url' => 'https://ai.uji.example/v1', 'api_key_enc' => Secrets::encrypt('k'), 'active' => 1, 'created_at' => Util::now()]);
        $db->table('models')->insert(['provider_id' => (int) $db->insertID(), 'upstream' => 'uji', 'name' => 'uji', 'active' => 1, 'is_default' => 1, 'vision_enabled' => 0]);
        [$ws, $owner] = $this->workspace('pro');
        $db->table('users')->where('id', $owner['id'])->update(['current_workspace_id' => $ws['id']]);
        $user = $db->table('users')->where('id', $owner['id'])->get()->getRowArray();
        $r = new ReflectionClass(Auth::class);
        $r->setStaticPropertyValue('user', $user);
        $r->setStaticPropertyValue('resolved', true);
        $this->requests = [];
        SafeHttp::$fake = function (string $method, string $url, array $headers, ?string $body) {
            $this->requests[] = json_decode((string) $body, true);

            return ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => array_shift($this->replies) ?? '']]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150]])];
        };

        return $user;
    }

    private static function spec(string $rasio): string
    {
        return "Workbook target penjualan per cabang.\n\n```docspec\n" . json_encode(['format' => 'xlsx', 'title' => 'Target Penjualan', 'sheets' => [
            ['name' => 'Target', 'tables' => [['header' => ['Cabang', 'Target', 'Realisasi', 'Capaian'], 'formats' => ['text', 'idr', 'idr', 'pct1'],
                'rows' => [['Pekanbaru', 100, 90, $rasio], ['Dumai', 0, 10, $rasio]], 'total' => true]]],
        ]]) . "\n```";
    }

    public function testRepairsFormulaErrorsAndDeliversWorkbook(): void
    {
        $user = $this->setUpChat();
        $this->replies = [self::spec('=C{r}/B{r}'), self::spec('=IFERROR(C{r}/B{r},0)')];

        $r = (new ChatApi(service('request'), ['text' => 'buatkan file excel target penjualan per cabang', 'attachment_ids' => []]))->chat();

        $this->assertCount(2, $this->requests, 'satu permintaan perbaikan');
        $system = $this->requests[0]['messages'][0]['content'];
        $this->assertStringContainsString('docspec', $system, 'instruksi docspec dikirim');
        $repair = end($this->requests[1]['messages'])['content'];
        $this->assertStringContainsString('#DIV/0!', $repair, 'error rumus dikirim balik ke AI');
        $this->assertNotNull($r['document']);
        $this->assertStringContainsString('Workbook target penjualan per cabang.', $r['answer']);
        $this->assertStringNotContainsString('```docspec', $r['answer'], 'JSON tidak tampil di chat');
        $this->assertStringContainsString('1 masalah ditemukan dan sudah diperbaiki', $r['answer']);
        $doc = db_connect()->table('generated_documents')->where('message_id', $r['message_id'])->get()->getRowArray();
        $this->assertSame('target-penjualan.xlsx', $doc['name']);
        $book = IOFactory::load(UserStorage::path((int) $user['id'], 'documents', $doc['stored_name']));
        $this->assertSame('=IFERROR(C3/B3,0)', $book->getSheetByName('Target')->getCell('D3')->getValue());
        $saved = db_connect()->table('messages')->where('id', $r['message_id'])->get()->getRowArray();
        $this->assertStringNotContainsString('"sheets"', $saved['content']);
    }

    public function testFallsBackToMarkdownEngineWithoutSpec(): void
    {
        $this->setUpChat();
        $this->replies = ["## Target\n\n| Cabang | Target |\n|---|---|\n| Pekanbaru | 100 |"];
        $r = (new ChatApi(service('request'), ['text' => 'buatkan file excel target penjualan', 'attachment_ids' => []]))->chat();
        $this->assertCount(1, $this->requests);
        $this->assertNotNull($r['document'], 'mesin Markdown lama tetap jalan');
    }

    public function testDisabledEngineUsesOldInstruction(): void
    {
        $this->setUpChat();
        Settings::set('office.spec_engine', '0');
        Settings::flush();
        $this->replies = ["## Target\n\n| Cabang | Target |\n|---|---|\n| Pekanbaru | 100 |"];
        (new ChatApi(service('request'), ['text' => 'buatkan file excel target penjualan', 'attachment_ids' => []]))->chat();
        $this->assertStringNotContainsString('docspec', $this->requests[0]['messages'][0]['content']);
    }
}
