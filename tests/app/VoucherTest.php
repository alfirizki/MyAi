<?php

use App\Libraries\ApiException;
use App\Libraries\ManualPayment;
use App\Libraries\Settings;
use App\Libraries\Util;
use App\Libraries\Vouchers;
use Tests\Support\DbTestCase;

/**
 * @internal
 */
final class VoucherTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Settings::set('billing.unique_code', false);
    }

    private function expect422(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail('Seharusnya ditolak: ' . $needle);
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testDiscountPercentFixedCapAndMinimumTotal(): void
    {
        $this->assertSame(20000, Vouchers::discountFor(['type' => 'percent', 'value' => 20, 'max_discount' => null], 100000));
        $this->assertSame(15000, Vouchers::discountFor(['type' => 'percent', 'value' => 20, 'max_discount' => 15000], 100000));
        $this->assertSame(10000, Vouchers::discountFor(['type' => 'fixed', 'value' => 10000, 'max_discount' => null], 85000));
        // total setelah diskon tidak boleh di bawah Rp 1.000
        $this->assertSame(4000, Vouchers::discountFor(['type' => 'fixed', 'value' => 50000, 'max_discount' => null], 5000));
        $this->assertSame(19000, Vouchers::discountFor(['type' => 'percent', 'value' => 100, 'max_discount' => null], 20000));
    }

    public function testRejectsInvalidInactiveScheduledEndedWrongKindAndMinimum(): void
    {
        [$ws] = $this->workspace();
        $this->expect422(static fn () => Vouchers::quote(Vouchers::find('TIDAKADA'), $ws, 'tokens', 85000), 'tidak ditemukan');
        $this->expect422(fn () => Vouchers::quote($this->voucher(['active' => 0]), $ws, 'tokens', 85000), 'tidak ditemukan');
        $this->expect422(fn () => Vouchers::quote($this->voucher(['starts_at' => Util::now(86400)]), $ws, 'tokens', 85000), 'baru berlaku');
        $this->expect422(fn () => Vouchers::quote($this->voucher(['ends_at' => Util::now(-60)]), $ws, 'tokens', 85000), 'sudah berakhir');
        $this->expect422(fn () => Vouchers::quote($this->voucher(['applies_to' => 'subscription']), $ws, 'tokens', 85000), 'hanya berlaku untuk paket langganan');
        $this->expect422(fn () => Vouchers::quote($this->voucher(), $ws, 'topup', 85000), 'top up');
        $this->expect422(fn () => Vouchers::quote($this->voucher(['min_amount' => 100000]), $ws, 'tokens', 85000), 'minimal');

        $ok = Vouchers::quote($this->voucher(['ends_at' => Util::now(3600)]), $ws, 'tokens', 85000);
        $this->assertSame(17000, $ok['discount']);
        $this->assertSame(68000, $ok['total']);
        $this->assertNotNull(Vouchers::find(strtolower($ok['voucher']['code'])), 'kode tidak peka huruf besar/kecil');
    }

    public function testInvoiceStoresDiscountAndReusesOpenInvoice(): void
    {
        [$ws, $owner] = $this->workspace();
        $v = $this->voucher(['value' => 10]);
        $inv = ManualPayment::createTokenOrder($ws, $this->pack(), $owner, $v['code']);
        $this->assertSame(76500, (int) $inv['amount_minor']);
        $this->assertSame(8500, (int) $inv['discount_minor']);
        $this->assertSame((int) $v['id'], (int) $inv['voucher_id']);
        $this->assertSame(85000, ManualPayment::subtotal($inv));

        // beli lagi barang yang sama dengan voucher yang sama → invoice terbuka dipakai ulang, tidak dihitung dua kali
        $again = ManualPayment::createTokenOrder($ws, $this->pack(), $owner, strtolower($v['code']));
        $this->assertSame($inv['invoice_number'], $again['invoice_number']);
        $this->assertSame(1, Vouchers::usage((int) $v['id']));

        // tanpa voucher → invoice baru dengan harga penuh
        $plain = ManualPayment::createTokenOrder($ws, $this->pack(), $owner);
        $this->assertNotSame($inv['invoice_number'], $plain['invoice_number']);
        $this->assertSame(85000, (int) $plain['amount_minor']);
        $this->assertNull($plain['voucher_id']);
    }

    public function testPerWorkspaceAndTotalUsageLimits(): void
    {
        $v = $this->voucher(['max_uses' => 2, 'max_per_workspace' => 1]);
        $pro = $this->setPlanPrice('pro', 99000);

        [$a, $ua] = $this->workspace();
        ManualPayment::createTokenOrder($a, $this->pack(), $ua, $v['code']);
        // workspace yang sama, barang lain → batas per workspace
        $this->expect422(fn () => ManualPayment::createInvoice($a, $pro, 1, 99000, $ua, 'subscription', null, $v['code']), 'sudah dipakai workspace ini');

        [$b, $ub] = $this->workspace();
        $invB = ManualPayment::createInvoice($b, $pro, 1, 99000, $ub, 'subscription', null, $v['code']);
        $this->assertSame(79200, (int) $invB['amount_minor']);

        [$c, $uc] = $this->workspace();
        $this->expect422(fn () => ManualPayment::createTokenOrder($c, $this->pack(), $uc, $v['code']), 'Kuota voucher');

        // invoice B dibatalkan / kedaluwarsa → kuota kembali
        db_connect()->table('invoices')->where('id', $invB['id'])->update(['status' => 'void']);
        $invC = ManualPayment::createTokenOrder($c, $this->pack(), $uc, $v['code']);
        $this->assertSame(68000, (int) $invC['amount_minor']);

        // invoice terbuka yang lewat batas waktu tidak dihitung
        db_connect()->table('invoices')->where('id', $invC['id'])->update(['due_at' => Util::now(-60)]);
        $this->assertSame(1, Vouchers::usage((int) $v['id']));
    }

    public function testConfirmedVoucherInvoiceCountsAsPaidUse(): void
    {
        [$ws, $owner] = $this->workspace();
        $admin = $this->user('admin');
        $v = $this->voucher(['type' => 'fixed', 'value' => 5000, 'max_per_workspace' => null]);
        $inv = ManualPayment::createTokenOrder($ws, $this->pack(), $owner, $v['code']);
        ManualPayment::confirm($inv, $admin, '');
        $row = collect_voucher($v['code']);
        $this->assertSame(1, $row['paid']);
        $this->assertSame(5000, $row['discount_total']);
        $this->assertSame('active', $row['state']);
    }
}

function collect_voucher(string $code): array
{
    foreach (Vouchers::all() as $v) {
        if ($v['code'] === $code) {
            return $v;
        }
    }

    throw new RuntimeException('voucher tidak ada');
}
