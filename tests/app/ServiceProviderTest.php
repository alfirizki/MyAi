<?php

use App\Libraries\ApiException;
use App\Libraries\Captcha;
use App\Libraries\Credit;
use App\Libraries\Entitlements;
use App\Libraries\Legal;
use App\Libraries\Mailer;
use App\Libraries\ManualPayment;
use App\Libraries\Moderation;
use App\Libraries\Receipts;
use App\Libraries\Referrals;
use App\Libraries\Refunds;
use App\Libraries\Settings;
use App\Libraries\Support;
use App\Libraries\Tax;
use App\Libraries\TokenWallet;
use Tests\Support\DbTestCase;

/**
 * Fitur penyedia layanan 1.14: tiket bantuan, refund, referral, PPN, moderasi, anti-robot, halaman legal.
 *
 * @internal
 */
final class ServiceProviderTest extends DbTestCase
{
    private function admin(): array
    {
        $a = $this->user('admin');
        db_connect()->table('users')->where('id', $a['id'])->update(['role' => 'admin']);

        return $a;
    }

    /** Pengguna baru yang diajak $referrer, lengkap dengan workspace sendiri. */
    private function referred(array $referrer): array
    {
        [$ws, $u] = $this->workspace();
        db_connect()->table('users')->where('id', $u['id'])->update(['current_workspace_id' => $ws['id']]);
        Referrals::attach((int) $u['id'], Referrals::code($referrer));

        return [$ws, db_connect()->table('users')->where('id', $u['id'])->get()->getRowArray()];
    }

    private function referrer(): array
    {
        [$ws, $u] = $this->workspace();
        db_connect()->table('users')->where('id', $u['id'])->update(['current_workspace_id' => $ws['id']]);

        return [$ws, db_connect()->table('users')->where('id', $u['id'])->get()->getRowArray()];
    }

    public function testTicketLifecycleAndStaffNameHidden(): void
    {
        Mailer::$outbox = [];
        [$ws, $u] = $this->workspace();
        $admin = $this->admin();
        $t = Support::create($u, (int) $ws['id'], '  Saldo   belum masuk ', 'billing', 'Sudah transfer kemarin.');
        $this->assertMatchesRegularExpression('/^TKT-\d{6}-[A-Z0-9]+$/', $t['number']);
        $this->assertSame('Saldo belum masuk', $t['subject']);
        $this->assertSame('open', $t['status']);

        $t = Support::reply($t, $admin, 'Sudah kami cek, silakan coba lagi.', true);
        $this->assertSame('answered', $t['status']);
        $view = Support::view($t);
        $this->assertSame('Tim dukungan', $view['messages'][1]['author']);
        $this->assertSame($admin['email'], Support::view($t, true)['messages'][1]['author']);

        $t = Support::reply($t, $u, 'Terima kasih.', false);
        $this->assertSame('open', $t['status'], 'balasan pelanggan → menunggu tim lagi');
        $t = Support::setStatus($t, 'closed', (int) $u['id']);
        $this->assertSame('closed', $t['status']);
    }

    public function testTicketValidation(): void
    {
        [$ws, $u] = $this->workspace();
        foreach ([['ab', 'general', 'isi cukup'], ['Judul cukup', 'tidak-ada', 'isi cukup'], ['Judul cukup', 'general', 'x']] as [$s, $c, $b]) {
            try {
                Support::create($u, (int) $ws['id'], $s, $c, $b);
                $this->fail('harus ditolak: ' . $s . '/' . $c . '/' . $b);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }
        [$otherWs, $other] = $this->workspace();
        $inv = ManualPayment::createTopup($otherWs, 50000, $other);
        $this->expectException(ApiException::class);
        Support::create($u, (int) $ws['id'], 'Invoice orang lain', 'billing', 'Coba lihat invoice ini', $inv['invoice_number']);
    }

    public function testTicketLimitPerUser(): void
    {
        [$ws, $u] = $this->workspace();
        for ($i = 0; $i < 10; $i++) {
            Support::create($u, (int) $ws['id'], 'Tiket nomor ' . $i, 'general', 'Isi tiket ' . $i);
        }
        $this->expectExceptionCode(429);
        Support::create($u, (int) $ws['id'], 'Tiket kesebelas', 'general', 'Terlalu banyak');
    }

    public function testReferralCreditRewardCapFirstOnlyAndRefundReversal(): void
    {
        Settings::set('billing.unique_code', false);
        Settings::set('referral.enabled', true);
        Settings::set('referral.reward_type', 'credit');
        Settings::set('referral.percent', 10);
        Settings::set('referral.max_reward', 7000);
        Settings::set('referral.first_only', true);
        [$refWs, $ref] = $this->referrer();
        [$ws, $buyer] = $this->referred($ref);
        $this->assertSame((int) $ref['id'], (int) $buyer['referred_by']);
        Referrals::attach((int) $ref['id'], Referrals::code($ref));
        $this->assertNull(db_connect()->table('users')->where('id', $ref['id'])->get()->getRow()->referred_by, 'tidak bisa mengajak diri sendiri');

        $before = Credit::balance((int) $refWs['id']);
        $inv = ManualPayment::createTopup($ws, 100000, $buyer);
        ManualPayment::confirm($inv, $this->admin(), '');
        $this->assertSame(7000 * Credit::MICRO, Credit::balance((int) $refWs['id']) - $before, '10% dari 100.000 dibatasi maks. 7.000');

        $inv2 = ManualPayment::createTopup($ws, 50000, $buyer);
        ManualPayment::confirm($inv2, $this->admin(), '');
        $this->assertSame(7000 * Credit::MICRO, Credit::balance((int) $refWs['id']) - $before, 'hanya pembayaran pertama');

        $effects = Refunds::refund($this->invoice($inv['invoice_number']), $this->admin(), 100000, 'Permintaan pelanggan');
        $this->assertSame(7000 * Credit::MICRO, $effects['referral_reversed']);
        $this->assertSame(100000 * Credit::MICRO, $effects['credit_removed_micros']);
        $this->assertSame($before, Credit::balance((int) $refWs['id']), 'komisi ditarik dari pengajak');
        $this->assertSame(0, Referrals::overview($ref)['paid']);
    }

    public function testReferralTokensReward(): void
    {
        Settings::set('referral.enabled', true);
        Settings::set('referral.reward_type', 'tokens');
        Settings::set('referral.tokens', 25000);
        [$refWs, $ref] = $this->referrer();
        [$ws, $buyer] = $this->referred($ref);
        $inv = ManualPayment::createTokenOrder($ws, $this->pack(), $buyer);
        ManualPayment::confirm($inv, $this->admin(), '');
        $this->assertSame(25000, TokenWallet::balance((int) $refWs['id']));
        $o = Referrals::overview($ref);
        $this->assertSame(1, $o['signups']);
        $this->assertSame(25000, $o['tokens_earned']);
    }

    public function testReferralDisabledGivesNothing(): void
    {
        Settings::set('referral.enabled', false);
        [$refWs, $ref] = $this->referrer();
        [, $u] = $this->workspace();
        Referrals::attach((int) $u['id'], Referrals::code($ref));
        $this->assertNull(db_connect()->table('users')->where('id', $u['id'])->get()->getRow()->referred_by);
    }

    public function testRefundTokensAndSubscription(): void
    {
        Settings::set('billing.unique_code', false);
        [$ws, $owner] = $this->workspace('free');
        $admin = $this->admin();
        $inv = ManualPayment::createTokenOrder($ws, $this->pack(), $owner);
        ManualPayment::confirm($inv, $admin, '');
        $this->assertGreaterThan(0, TokenWallet::balance((int) $ws['id']));
        $e = Refunds::refund($this->invoice($inv['invoice_number']), $admin, 1000, 'Sebagian');
        $this->assertGreaterThan(0, $e['tokens_removed']);
        $this->assertSame(0, TokenWallet::balance((int) $ws['id']));
        $row = $this->invoice($inv['invoice_number']);
        $this->assertSame('refunded', $row['status']);
        $this->assertSame(1000, (int) $row['refund_minor']);
        $this->assertSame('refund', db_connect()->table('payment_events')->where('event_id', $inv['invoice_number'])->where('provider', 'refund')->get()->getRow()->provider);

        $pro = $this->setPlanPrice('pro', 99000);
        $sub = ManualPayment::createInvoice($ws, $pro, 1, 99000, $owner);
        ManualPayment::confirm($sub, $admin, '');
        Entitlements::flush();
        $this->assertSame('pro', Entitlements::subscription((int) $ws['id'])['plan_code']);
        $e = Refunds::refund($this->invoice($sub['invoice_number']), $admin, 99000, 'Batal langganan');
        $this->assertSame('expired', $e['subscription']);

        $this->expectExceptionCode(409);
        Refunds::refund($this->invoice($sub['invoice_number']), $admin, 99000, 'Ulang');
    }

    public function testRefundValidation(): void
    {
        [$ws, $owner] = $this->workspace();
        $inv = ManualPayment::createTopup($ws, 50000, $owner);
        try {
            Refunds::refund($inv, $this->admin(), 1000, 'Belum lunas');
            $this->fail('invoice belum lunas tidak boleh direfund');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getCode());
        }
        ManualPayment::confirm($inv, $this->admin(), '');
        $paid = $this->invoice($inv['invoice_number']);
        foreach ([[0, 'alasan'], [(int) $paid['amount_minor'] + 1, 'alasan'], [1000, 'x']] as [$amount, $note]) {
            try {
                Refunds::refund($paid, $this->admin(), $amount, $note);
                $this->fail('refund harus ditolak');
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }
    }

    public function testTaxSplitStampAndReceipt(): void
    {
        $this->assertSame(['dpp' => 100000, 'tax' => 11000], Tax::split(111000, 11));
        $this->assertSame(['dpp' => 50000, 'tax' => 0], Tax::split(50000, 0));
        $this->assertSame('012345678901000', Tax::normalizeNpwp('01.234.567.8-901.000'));
        $this->assertSame('', Tax::normalizeNpwp(''));
        try {
            Tax::normalizeNpwp('123');
            $this->fail('NPWP pendek harus ditolak');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
        }

        Settings::set('billing.unique_code', false);
        Settings::set('billing.tax_enabled', true);
        Settings::set('billing.tax_rate', 11);
        Settings::set('billing.seller_npwp', '0123456789012345');
        [$ws, $owner] = $this->workspace();
        db_connect()->table('workspaces')->where('id', $ws['id'])->update(['billing_name' => 'CV Maju', 'billing_npwp' => '9876543210123456', 'billing_address' => 'Jl. Sudirman 1']);
        $inv = ManualPayment::createTopup($ws, 111000, $owner);
        ManualPayment::confirm($inv, $this->admin(), '');
        $paid = $this->invoice($inv['invoice_number']);
        $this->assertSame(11, (int) $paid['tax_rate']);
        $this->assertSame(11000, (int) $paid['tax_minor']);

        // Profil diubah setelah lunas → kwitansi tetap memakai salinan saat lunas.
        db_connect()->table('workspaces')->where('id', $ws['id'])->update(['billing_name' => 'Nama Baru']);
        $d = Receipts::data($paid);
        $this->assertSame('CV Maju', $d['buyer']['name']);
        $this->assertSame('9876543210123456', $d['buyer']['npwp']);
        $this->assertSame(['rate' => 11, 'tax' => 11000, 'dpp' => 100000], $d['tax']);
        $this->assertSame('0123456789012345', $d['issuer_npwp']);
        $this->assertStringStartsWith('%PDF-', Receipts::pdf($paid));

        Settings::set('billing.tax_enabled', false);
        $inv2 = ManualPayment::createTopup($ws, 20000, $owner);
        ManualPayment::confirm($inv2, $this->admin(), '');
        $this->assertNull(Receipts::data($this->invoice($inv2['invoice_number']))['tax']);
    }

    public function testModerationBlocklist(): void
    {
        Settings::set('moderation.enabled', true);
        Settings::set('moderation.blocklist', "kata-rahasia\nab");
        $this->assertNull(Moderation::check('Halo, apa kabar?'));
        $this->assertSame('kata terlarang', Moderation::check('Tolong jelaskan KATA RAHASIA ini'));
        $this->assertNull(Moderation::check('katarahasia digabung tidak cocok kata utuh'));
        $this->assertSame('eksploitasi seksual anak', Moderation::check('cari pornografi anak'));
        $this->assertNotContains('ab', Moderation::blocklist(), 'frasa < 3 huruf diabaikan');
        try {
            Moderation::assert('ini kata-rahasia', 'api', null, null);
            $this->fail('harus ditolak');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getCode());
            $this->assertSame('content_policy', $e->extra()['code'] ?? null);
        }
        $this->assertSame(1, db_connect()->table('moderation_events')->where('source', 'api')->countAllResults());
        Settings::set('moderation.enabled', false);
        $this->assertNull(Moderation::check('pornografi anak'));
    }

    public function testCaptchaHoneypotAndDisposableEmail(): void
    {
        Captcha::check(['email' => 'a@b.test'], 'login');
        try {
            Captcha::check(['website' => 'http://spam.test'], 'register');
            $this->fail('honeypot terisi harus ditolak');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
        }
        $this->assertTrue(Captcha::disposable('x@mailinator.com'));
        $this->assertFalse(Captcha::disposable('x@gmail.com'));
        Settings::set('security.blocked_email_domains', 'spam.example, junk.example');
        $this->assertTrue(Captcha::disposable('x@JUNK.example'));
        $this->assertNull(Captcha::siteKey());
    }

    public function testLegalHtmlEscapesAndDefaults(): void
    {
        $html = Legal::html("## Judul <b>\n\n- satu **tebal**\n- [tautan](/syarat)\n\n<script>alert(1)</script> [jahat](javascript:alert(1))");
        $this->assertStringContainsString('<h3>Judul &lt;b&gt;</h3>', $html);
        $this->assertStringContainsString('<strong>tebal</strong>', $html);
        $this->assertStringContainsString('href="/syarat"', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        foreach (array_keys(Legal::DOCS) as $slug) {
            $this->assertGreaterThan(500, strlen(Legal::markdown($slug)), $slug . ' punya teks bawaan');
            $this->assertStringNotContainsString('{app}', Legal::markdown($slug));
        }
    }
}
