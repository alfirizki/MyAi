<?php

use App\Libraries\UserStorage;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/**
 * 1.22.0: folder pribadi per akun.
 *
 * @internal
 */
final class UserStorageTest extends DbTestCase
{
    public function testEachUserHasOwnFolder(): void
    {
        $a = UserStorage::dir(9001, 'attachments');
        $b = UserStorage::dir(9002, 'attachments');
        $this->assertNotSame($a, $b);
        $this->assertStringEndsWith('u9001' . DIRECTORY_SEPARATOR . 'attachments', $a);
        $this->assertDirectoryExists($b);
        // Nama file dengan path traversal tetap dikunci ke folder pemiliknya.
        $this->assertStringStartsWith($a, UserStorage::path(9001, 'attachments', '../../u9002/attachments/x.png'));
        UserStorage::deleteUser(9001);
        UserStorage::deleteUser(9002);
        $this->assertDirectoryDoesNotExist(dirname($a));
        $this->expectException(InvalidArgumentException::class);
        UserStorage::dir(1, '../etc');
    }

    public function testFileNameFromTitle(): void
    {
        $this->assertSame('laporan-penjualan-q3-2026', UserStorage::fileName('Laporan Penjualan Q3/2026', 'dokumen'));
        $this->assertSame('dokumen', UserStorage::fileName('!!!', 'dokumen'));
        $this->assertSame('dokumen', UserStorage::fileName(null, 'dokumen'));
    }

    public function testLegacyFilesAreMovedToOwnerFolder(): void
    {
        [, $u] = $this->workspace('pro');
        $legacy = UserStorage::legacyPath('attachments', 'legacy' . Util::token(6) . '.png');
        @mkdir(dirname($legacy), 0750, true);
        file_put_contents($legacy, 'lama');
        db_connect()->table('attachments')->insert(['public_id' => Util::token(16), 'user_id' => $u['id'], 'original_name' => 'lama.png', 'stored_name' => basename($legacy),
            'extension' => 'png', 'mime' => 'image/png', 'size' => 4, 'kind' => 'image', 'created_at' => Util::now()]);
        $this->assertSame($legacy, UserStorage::path((int) $u['id'], 'attachments', basename($legacy)), 'sebelum dipindah, lokasi lama tetap terbaca');

        $r = UserStorage::migrateLegacy();
        $this->assertGreaterThanOrEqual(1, $r['moved']);
        $this->assertFileDoesNotExist($legacy);
        $new = UserStorage::path((int) $u['id'], 'attachments', basename($legacy));
        $this->assertStringContainsString('u' . $u['id'], $new);
        $this->assertSame('lama', file_get_contents($new));
        $this->assertSame(4, UserStorage::usage((int) $u['id'])['attachments']);
        UserStorage::deleteUser((int) $u['id']);
    }
}
