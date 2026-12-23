<?php

use App\Api\ChatApi;
use App\Libraries\Auth;
use App\Libraries\SafeHttp;
use App\Libraries\Secrets;
use App\Libraries\UserStorage;
use App\Libraries\Util;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Support\DbTestCase;

/**
 * Chat + lampiran Excel + "tambahkan sheet resume" → file Excel asli dengan sheet baru sebagai dokumen hasil.
 *
 * @internal
 */
final class SheetChatTest extends DbTestCase
{
    private string $aiReply = '';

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
        SafeHttp::$fake = fn () => ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => $this->aiReply]]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10, 'total_tokens' => 20]])];

        return $user;
    }

    private function attach(array $user): string
    {
        $book = new Spreadsheet();
        $ws = $book->getActiveSheet()->setTitle('Form Outdoor Branding');
        $ws->fromArray([['Distrik', 'Brand', 'Status'], ['Kampar', 'Noodle', 'New'], ['Kampar', 'Nici', 'WO'], ['Dumai', 'Noodle', 'Exist']]);
        $stored = Util::token(12) . '.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save(UserStorage::dir((int) $user['id'], 'attachments') . '/' . $stored);
        $id = Util::token(16);
        db_connect()->table('attachments')->insert(['public_id' => $id, 'user_id' => $user['id'], 'original_name' => 'Outdoor 2026.xlsx', 'stored_name' => $stored,
            'extension' => 'xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'size' => 100, 'kind' => 'document',
            'extracted_text' => "--- Sheet: Form Outdoor Branding ---\nDistrik\tBrand\tStatus", 'created_at' => Util::now(), 'extract_status' => 'done']);

        return $id;
    }

    public function testAddsSheetToAttachedWorkbook(): void
    {
        $user = $this->setUpChat();
        $id = $this->attach($user);
        $this->aiReply = '{"sheet_name":"Resume","tables":[{"title":"Noodle","source_sheet":"Form Outdoor Branding","data_start_row":2,"rows":"A","columns":[{"col":"C","values":["New","Exist","WO"]}],"filters":[{"col":"B","value":"Noodle"}],"measure":{"type":"count"}}]}';

        $r = (new ChatApi(service('request'), ['text' => 'tambahkan sheet resume per distrik by noodle new/exist/wo', 'attachment_ids' => [$id]]))->chat();

        $this->assertNotNull($r['document'], 'file hasil tersedia untuk diunduh');
        $this->assertStringEndsWith('.xlsx', $r['document']['name']);
        $this->assertStringContainsString('Sheet **Resume** sudah ditambahkan', $r['answer']);
        $this->assertStringContainsString('| Kampar | 1 | 0 | 0 | 1 |', $r['answer']);
        $doc = db_connect()->table('generated_documents')->where('message_id', $r['message_id'])->get()->getRowArray();
        $book = IOFactory::load(UserStorage::path((int) $user['id'], 'documents', $doc['stored_name']));
        $this->assertSame(['Form Outdoor Branding', 'Resume'], $book->getSheetNames());
        $this->assertStringStartsWith('=COUNTIFS(', $book->getSheetByName('Resume')->getCell('B4')->getValue());
    }

    public function testFallsBackToNormalAnswerWhenSpecFails(): void
    {
        $user = $this->setUpChat();
        $id = $this->attach($user);
        $this->aiReply = 'maaf saya tidak bisa';
        $r = (new ChatApi(service('request'), ['text' => 'buatkan rekap per distrik', 'attachment_ids' => [$id]]))->chat();
        $this->assertNull($r['document']);
        $this->assertSame('maaf saya tidak bisa', $r['answer'], 'tetap dijawab sebagai chat biasa');
    }
}
