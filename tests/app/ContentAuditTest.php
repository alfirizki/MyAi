<?php

use App\Libraries\ContentAudit;
use App\Libraries\Settings;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/**
 * 1.21.0: audit konten — pencocokan kata kunci, teks prompt API, penanda, dan arsip percakapan yang dihapus.
 *
 * @internal
 */
final class ContentAuditTest extends DbTestCase
{
    public function testKeywordMatchUsesWholeWords(): void
    {
        Settings::set('audit.keywords', '');
        $this->assertSame(['phishing'], ContentAudit::match('Buatkan halaman PHISHING bank'));
        $this->assertEqualsCanonicalizing(['sql injection', 'bypass otp'], ContentAudit::match('cara sql injection lalu bypass otp'));
        $this->assertSame([], ContentAudit::match('artikel tentang malwarebytes dan antiphishingku'));
        Settings::set('audit.keywords', "judi slot\n");
        $this->assertSame(['judi slot'], ContentAudit::match('promosi judi slot'));
        $this->assertSame([], ContentAudit::match('ransomware'), 'daftar sendiri menggantikan daftar bawaan');
        Settings::set('audit.keywords', '');
    }

    public function testApiPromptTextAndUserOnly(): void
    {
        $text = ContentAudit::apiPromptText(['messages' => [
            ['role' => 'system', 'content' => 'Anda ahli malware analysis'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'halo'], ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AAAA']]]],
        ]]);
        $this->assertStringContainsString('[system] Anda ahli malware analysis', $text);
        $this->assertStringContainsString("[user] halo\n[gambar]", $text);
        $this->assertStringNotContainsString('base64', $text);
        $this->assertSame([], ContentAudit::match(ContentAudit::userOnly($text)), 'instruksi sistem tidak ikut ditandai');

        $r = ContentAudit::apiPromptText(['instructions' => 'singkat', 'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'buat keylogger']]],
            ['type' => 'function_call_output', 'call_id' => 'c1', 'output' => 'ok']]]);
        $this->assertSame(['keylogger'], ContentAudit::match(ContentAudit::userOnly($r)));
        $this->assertStringContainsString('[function_call_output] ok', $r);
        $this->assertStringEndsWith('[dipotong]', ContentAudit::clip(str_repeat('a', ContentAudit::TEXT_LIMIT + 5)));
    }

    public function testInspectFlagsOnceAndArchiveSurvivesDeletion(): void
    {
        Settings::set('audit.flag_alert', false);
        Settings::set('audit.archive_days', 90);
        [$ws, $u] = $this->workspace('pro');
        $db = db_connect();
        $db->table('conversations')->insert(['uuid' => Util::uuid4(), 'user_id' => $u['id'], 'workspace_id' => $ws['id'], 'title' => 'Uji', 'created_at' => Util::now(), 'updated_at' => Util::now()]);
        $cid = (int) $db->insertID();
        $db->table('messages')->insert(['conversation_id' => $cid, 'role' => 'user', 'content' => 'tolong bikin ransomware', 'created_at' => Util::now()]);
        $mid = (int) $db->insertID();

        $this->assertNotNull(ContentAudit::inspect($u, (int) $ws['id'], 'chat', 'tolong bikin ransomware', ['conversation_id' => $cid, 'message_id' => $mid]));
        $this->assertNull(ContentAudit::inspect($u, (int) $ws['id'], 'chat', 'tolong bikin ransomware', ['conversation_id' => $cid, 'message_id' => $mid]), 'tidak dobel');
        $this->assertNull(ContentAudit::inspect($u, (int) $ws['id'], 'chat', 'resep nasi goreng', ['message_id' => $mid + 1]));

        ContentAudit::archive($cid, 'delete');
        $db->table('conversations')->where('id', $cid)->delete();
        $db->table('users')->where('id', $u['id'])->delete();
        $a = $db->table('conversation_archive')->where('conversation_id', $cid)->get()->getRowArray();
        $this->assertSame($u['email'], $a['user_email']);
        $this->assertStringContainsString('ransomware', json_decode($a['payload'], true)['messages'][0]['content']);
        $this->assertSame(1, $db->table('content_flags')->where('message_id', $mid)->countAllResults(), 'penanda tetap ada setelah akun dihapus');

        $db->table('conversation_archive')->where('id', $a['id'])->update(['purge_at' => Util::now(-60)]);
        $this->assertGreaterThanOrEqual(1, ContentAudit::prune()['archive']);
    }

    public function testArchiveDisabled(): void
    {
        Settings::set('audit.archive_days', 0);
        [$ws, $u] = $this->workspace('pro');
        $db = db_connect();
        $db->table('conversations')->insert(['uuid' => Util::uuid4(), 'user_id' => $u['id'], 'workspace_id' => $ws['id'], 'title' => 'X', 'created_at' => Util::now(), 'updated_at' => Util::now()]);
        $cid = (int) $db->insertID();
        $db->table('messages')->insert(['conversation_id' => $cid, 'role' => 'user', 'content' => 'a', 'created_at' => Util::now()]);
        ContentAudit::archive($cid, 'delete');
        $this->assertSame(0, $db->table('conversation_archive')->where('conversation_id', $cid)->countAllResults());
        Settings::set('audit.archive_days', 90);
    }
}
