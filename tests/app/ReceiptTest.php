<?php

use App\Libraries\ApiException;
use App\Libraries\ManualPayment;
use App\Libraries\Receipts;
use App\Libraries\Settings;
use Tests\Support\DbTestCase;

/**
 * @internal
 */
final class ReceiptTest extends DbTestCase
{
    public function testReceiptLinesAddUpAndPdfIsGenerated(): void
    {
        Settings::set('billing.unique_code', true);
        Settings::set('billing.business_name', 'PT Contoh Uji');
        [$ws, $owner] = $this->workspace();
        $v = $this->voucher(['value' => 10]);
        $inv = ManualPayment::createTokenOrder($ws, $this->pack(), $owner, $v['code']);
        db_connect()->table('invoices')->where('id', $inv['id'])->update(['pay_method' => 'qris']);
        ManualPayment::confirm($this->invoice($inv['invoice_number']), $this->user('admin'), '');
        $paid = $this->invoice($inv['invoice_number']);

        $d = Receipts::data($paid);
        $this->assertSame('PT Contoh Uji', $d['issuer']);
        $this->assertSame('QRIS', $d['method']);
        $this->assertSame($owner['email'], $d['customer']);
        $this->assertSame(85000, $d['lines'][0]['amount']);
        $this->assertSame(-8500, $d['lines'][1]['amount']);
        $this->assertStringContainsString($v['code'], $d['lines'][1]['label']);
        $this->assertSame((int) $paid['amount_minor'], array_sum(array_column($d['lines'], 'amount')), 'baris kwitansi = total dibayar');

        $pdf = Receipts::pdf($paid);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(1500, strlen($pdf));
    }

    public function testUnpaidInvoiceHasNoReceipt(): void
    {
        [$ws, $owner] = $this->workspace();
        $inv = ManualPayment::createTokenOrder($ws, $this->pack(), $owner);
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(409);
        Receipts::data($inv);
    }

    public function testSubscriptionAndTopupLabels(): void
    {
        Settings::set('billing.unique_code', false);
        [$ws, $owner] = $this->workspace();
        $pro = $this->setPlanPrice('pro', 99000);
        $inv = ManualPayment::createInvoice($ws, $pro, 12, 1009800, $owner);
        ManualPayment::confirm($inv, $this->user('admin'), '');
        $d = Receipts::data($this->invoice($inv['invoice_number']));
        $this->assertSame('Paket Pro · 12 bulan', $d['lines'][0]['label']);
        $this->assertSame(1009800, $d['total']);

        $top = ManualPayment::createTopup($ws, 50000, $owner);
        ManualPayment::confirm($top, $this->user('admin'), '');
        $d = Receipts::data($this->invoice($top['invoice_number']));
        $this->assertSame('Top up saldo API', $d['lines'][0]['label']);
        $this->assertSame(50000, $d['total']);
    }
}
