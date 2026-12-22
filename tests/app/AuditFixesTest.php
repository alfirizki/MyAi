<?php

use App\Libraries\AttachmentService;
use App\Libraries\DocumentService;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use App\Libraries\UserStorage;
use Tests\Support\DbTestCase;

/**
 * 1.22.1: perbaikan dari audit menyeluruh.
 *
 * @internal
 */
final class AuditFixesTest extends DbTestCase
{
    public function testSmtpWithoutEncryptionIsHonoured(): void
    {
        $this->assertSame('tls', Settings::get('mail.crypto'), 'bawaan tetap TLS');
        Settings::set('mail.crypto', '');
        Settings::flush();
        $this->assertSame('', Settings::get('mail.crypto'), 'pilihan "tanpa enkripsi" tidak boleh kembali ke TLS');
        Settings::set('mail.host', 'smtp.contoh.test');
        Settings::flush();
        $this->assertSame('', Mailer::config()['SMTPCrypto']);
        // Teks kosong biasa tetap memakai bawaan (mis. port).
        Settings::set('mail.crypto', 'ssl');
        Settings::flush();
        $this->assertSame('ssl', Settings::get('mail.crypto'));
    }

    public function testSpreadsheetUploadIsReadWithFixedReader(): void
    {
        $doc = DocumentService::generate('xlsx', "| Produk | Jumlah |\n|---|---|\n| Apel audit | 42 |", 'Uji', 0);
        $path = UserStorage::path(0, 'documents', $doc['stored_name']);
        [$text] = AttachmentService::extract($path, 'xlsx', false);
        $this->assertStringContainsString('Apel audit', $text);
        $this->assertStringContainsString('42', $text);

        // File HTML yang menyamar sebagai .xlsx tidak boleh dialihkan ke pembaca HTML.
        $fake = WRITEPATH . 'uploads/phpunit/menyamar.xlsx';
        @mkdir(dirname($fake), 0750, true);
        file_put_contents($fake, '<html><body><table><tr><td>rahasia-html</td></tr></table></body></html>');
        [$text] = AttachmentService::extract($fake, 'xlsx', false);
        $this->assertStringNotContainsString('rahasia-html', $text);
        @unlink($fake);
        @unlink($path);
    }
}
