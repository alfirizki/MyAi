<?php

use App\Libraries\Qris;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class QrisTest extends CIUnitTestCase
{
    private static function tlv(string $id, string $value): string
    {
        return $id . str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT) . $value;
    }

    /** QRIS statis contoh (struktur EMVCo) dengan CRC yang benar. */
    private static function staticPayload(): string
    {
        $p = self::tlv('00', '01') . self::tlv('01', '11')
            . self::tlv('26', self::tlv('00', 'ID.DANA.WWW') . self::tlv('01', '936009153022591481') . self::tlv('02', '022591481') . self::tlv('03', 'UMI'))
            . self::tlv('51', self::tlv('00', 'ID.CO.QRIS.WWW') . self::tlv('02', 'ID1021104959254') . self::tlv('03', 'UMI'))
            . self::tlv('52', '8999') . self::tlv('53', '360') . self::tlv('58', 'ID') . self::tlv('59', 'Toko Contoh') . self::tlv('60', 'Kota Jakarta') . self::tlv('61', '12540')
            . '6304';

        return $p . Qris::crc16($p);
    }

    public function testDynamicPayloadContainsAmountAndValidCrc(): void
    {
        $static = self::staticPayload();
        $this->assertSame('Toko Contoh', Qris::validate($static)['merchant']);
        $dyn = Qris::withAmount($static, 85123);
        $this->assertStringContainsString('540585123', $dyn);
        $this->assertStringContainsString('010212', $dyn, 'point of initiation dinamis');
        $this->assertSame(Qris::crc16(substr($dyn, 0, -4)), substr($dyn, -4));
        $this->assertSame('Toko Contoh', Qris::validate($dyn)['merchant']);
    }

    public function testBadChecksumRejected(): void
    {
        $static = substr(self::staticPayload(), 0, -4) . 'FFFF';
        $this->expectException(Throwable::class);
        Qris::validate($static);
    }
}
