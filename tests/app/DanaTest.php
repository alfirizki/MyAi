<?php

use App\Libraries\ApiException;
use App\Libraries\Dana;
use App\Libraries\DanaPayment;
use App\Libraries\ManualPayment;
use App\Libraries\SafeHttp;
use App\Libraries\Settings;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\DbTestCase;

/**
 * QRIS otomatis DANA: signature RSA asli (kunci dibuat saat tes), request ke DANA diganti SafeHttp::$fake,
 * notifikasi DANA ditandatangani dengan kunci "DANA" tiruan.
 *
 * @internal
 */
final class DanaTest extends DbTestCase
{
    use FeatureTestTrait;

    private static array $merchantKeys;
    private static array $danaKeys;
    /** @var list<array{url:string, headers:array, body:array}> */
    private array $calls = [];
    private array $replies = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$merchantKeys = Dana::generateKeyPair();
        self::$danaKeys = Dana::generateKeyPair();
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'billing.gateway' => 'manual', 'billing.unique_code' => false, 'billing.dana_enabled' => true, 'billing.dana_env' => 'sandbox',
            'billing.dana_merchant_id' => '216620000000000000001', 'billing.dana_client_id' => '2025000000000000001', 'billing.dana_store_id' => 'TOKO01',
            'billing.dana_private_key' => self::$merchantKeys[0], 'billing.dana_public_key' => self::$danaKeys[1], 'billing.bank_accounts' => 'BCA | 1234567890 | PT Uji',
        ] as $k => $v) {
            Settings::set($k, $v);
        }
        $this->calls = [];
        $this->replies = [];
        SafeHttp::$fake = function (string $method, string $url, array $headers, ?string $body): array {
            $h = [];
            foreach ($headers as $line) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtoupper(trim($k))] = trim($v);
            }
            $this->calls[] = ['url' => $url, 'headers' => $h, 'body' => json_decode((string) $body, true), 'raw' => (string) $body];
            $path = (string) parse_url($url, PHP_URL_PATH);
            $reply = array_shift($this->replies[$path]) ?? ['responseCode' => '5000000', 'responseMessage' => 'tidak diharapkan'];

            return ['status' => 200, 'body' => json_encode($reply)];
        };
    }

    protected function tearDown(): void
    {
        SafeHttp::$fake = null;
        parent::tearDown();
    }

    private function reply(string $path, array $body): void
    {
        $this->replies[$path][] = $body;
    }

    private function danaInvoice(int $amount = 85000): array
    {
        [$ws, $owner] = $this->workspace('free');

        return ManualPayment::createTopup($ws, $amount, $owner) + ['_owner' => $owner];
    }

    private function created(string $qr = '00020101021226UJI'): void
    {
        $this->reply(Dana::PATH_CREATE, ['responseCode' => '2005400', 'responseMessage' => 'Successful', 'referenceNo' => 'DANAREF1', 'partnerReferenceNo' => 'x', 'additionalInfo' => ['paymentCode' => $qr]]);
    }

    private function signedNotify(array $body, ?string $privateKey = null): array
    {
        $raw = json_encode($body, JSON_UNESCAPED_SLASHES);
        $ts = '2026-12-22T10:00:00+07:00';

        return [$raw, $ts, Dana::sign('POST', Dana::PATH_NOTIFY, $raw, $ts, $privateKey ?? self::$danaKeys[0])];
    }

    private function balance(array $inv): int
    {
        return \App\Libraries\Credit::balance((int) $inv['workspace_id']);
    }

    public function testSignatureMatchesDanaFormatAndVerifies(): void
    {
        $body = '{"a": 1, "b": "x/y"}';
        $ts = '2026-12-22T10:00:00+07:00';
        $this->assertSame('POST:/p:' . hash('sha256', '{"a":1,"b":"x/y"}') . ':' . $ts, Dana::stringToSign('POST', '/p', $body, $ts));
        $sig = Dana::sign('POST', '/p', $body, $ts);
        $this->assertTrue(Dana::verify('POST', '/p', $body, $ts, $sig, self::$merchantKeys[1]));
        $this->assertFalse(Dana::verify('POST', '/p', '{"a":2}', $ts, $sig, self::$merchantKeys[1]), 'body diubah');
        $this->assertFalse(Dana::verify('POST', '/p', $body, $ts, $sig, self::$danaKeys[1]), 'kunci lain');
        // Kunci ditempel tanpa baris baru / tanpa header tetap terbaca.
        $bare = preg_replace('/-----[^-]+-----|\s+/', '', self::$merchantKeys[1]);
        $this->assertTrue(Dana::verify('POST', '/p', $body, $ts, $sig, $bare));
    }

    public function testCreatesSignedQrisOrderAndReusesIt(): void
    {
        $inv = $this->danaInvoice();
        $this->assertTrue(DanaPayment::eligible($inv));
        $this->created();
        $qr = DanaPayment::qr($inv);
        $this->assertSame('00020101021226UJI', $qr);
        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame('https://api.sandbox.dana.id' . Dana::PATH_CREATE, $call['url']);
        $this->assertSame($inv['invoice_number'] . '-1', $call['body']['partnerReferenceNo']);
        $this->assertLessThanOrEqual(25, strlen($call['body']['partnerReferenceNo']));
        $this->assertSame(['value' => '85000.00', 'currency' => 'IDR'], $call['body']['amount']);
        $this->assertSame('NETWORK_PAY_PG_QRIS', $call['body']['payOptionDetails'][0]['payOption']);
        $this->assertSame('TOKO01', $call['body']['externalStoreId']);
        $this->assertStringEndsWith(Dana::PATH_NOTIFY, $call['body']['urlParams'][1]['url']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+07:00$/', $call['body']['validUpTo']);
        $this->assertSame('2025000000000000001', $call['headers']['X-PARTNER-ID']);
        $this->assertSame('95221', $call['headers']['CHANNEL-ID']);
        $this->assertTrue(Dana::verify('POST', Dana::PATH_CREATE, $call['raw'], $call['headers']['X-TIMESTAMP'], $call['headers']['X-SIGNATURE'], self::$merchantKeys[1]));

        $fresh = db_connect()->table('invoices')->where('id', $inv['id'])->get()->getRowArray();
        $this->assertSame('DANAREF1', $fresh['dana_reference_no']);
        $this->assertSame($qr, DanaPayment::qr($fresh));
        $this->assertCount(1, $this->calls, 'QR yang masih berlaku dipakai ulang');
        $this->assertTrue(ManualPayment::view($fresh)['qris']['auto']);
    }

    public function testExpiredQrIsQueriedCancelledAndRecreated(): void
    {
        $inv = $this->danaInvoice();
        $this->created();
        DanaPayment::qr($inv);
        db_connect()->table('invoices')->where('id', $inv['id'])->update(['dana_valid_until' => gmdate('Y-m-d H:i:s', time() - 5)]);
        $this->reply(Dana::PATH_QUERY, ['responseCode' => '2005500', 'latestTransactionStatus' => '01']);
        $this->reply(Dana::PATH_CANCEL, ['responseCode' => '2005700']);
        $this->created('QRBARU');
        $qr = DanaPayment::qr(db_connect()->table('invoices')->where('id', $inv['id'])->get()->getRowArray());
        $this->assertSame('QRBARU', $qr);
        $this->assertSame([Dana::PATH_CREATE, Dana::PATH_QUERY, Dana::PATH_CANCEL, Dana::PATH_CREATE], array_map(static fn ($c) => parse_url($c['url'], PHP_URL_PATH), $this->calls));
        $this->assertSame($inv['invoice_number'] . '-2', $this->calls[3]['body']['partnerReferenceNo']);
    }

    public function testPollingMarksInvoicePaidOnce(): void
    {
        $inv = $this->danaInvoice();
        $this->created();
        DanaPayment::qr($inv);
        $row = db_connect()->table('invoices')->where('id', $inv['id'])->get()->getRowArray();
        $this->assertSame('open', DanaPayment::sync($row)['status'], 'dibatasi CHECK_EVERY: belum menghubungi DANA');
        $this->assertCount(1, $this->calls);
        $this->reply(Dana::PATH_QUERY, ['responseCode' => '2005500', 'latestTransactionStatus' => '00', 'amount' => ['value' => '85000.00', 'currency' => 'IDR']]);
        $paid = DanaPayment::sync($row, true);
        $this->assertSame('paid', $paid['status']);
        $this->assertSame('qris_dana', $paid['pay_method']);
        $this->assertNull($paid['reviewed_by']);
        $this->assertSame(85000 * \App\Libraries\Credit::MICRO, $this->balance($inv));
        $this->assertSame(1, db_connect()->table('payment_events')->where(['provider' => 'dana', 'event_id' => $inv['invoice_number'] . '-1'])->countAllResults());
    }

    public function testWebhookVerifiesSignatureAndIsIdempotent(): void
    {
        $inv = $this->danaInvoice(50000);
        $this->created();
        DanaPayment::qr($inv);
        $body = ['originalPartnerReferenceNo' => $inv['invoice_number'] . '-1', 'originalReferenceNo' => 'DANAREF1', 'merchantId' => '216620000000000000001',
            'amount' => ['value' => '50000.00', 'currency' => 'IDR'], 'latestTransactionStatus' => '00', 'transactionStatusDesc' => 'SUCCESS'];

        // Tanda tangan palsu (kunci merchant, bukan kunci DANA) ditolak.
        [$raw, $ts, $sig] = $this->signedNotify($body, self::$merchantKeys[0]);
        $res = $this->withHeaders(['X-TIMESTAMP' => $ts, 'X-SIGNATURE' => $sig, 'Content-Type' => 'application/json'])->withBody($raw)->post('v1.0/debit/notify');
        $res->assertStatus(401);
        $this->assertSame('open', db_connect()->table('invoices')->where('id', $inv['id'])->get()->getRow()->status);

        [$raw, $ts, $sig] = $this->signedNotify($body);
        foreach ([1, 2] as $_) {
            $res = $this->withHeaders(['X-TIMESTAMP' => $ts, 'X-SIGNATURE' => $sig, 'Content-Type' => 'application/json'])->withBody($raw)->post('v1.0/debit/notify');
            $res->assertStatus(200);
            $this->assertSame('2005600', json_decode($res->getJSON(), true)['responseCode']);
        }
        $this->assertSame('paid', db_connect()->table('invoices')->where('id', $inv['id'])->get()->getRow()->status);
        $this->assertSame(50000 * \App\Libraries\Credit::MICRO, $this->balance($inv), 'saldo hanya bertambah sekali');
    }

    public function testNotifyRejectsAmountMismatchAndUnknownInvoice(): void
    {
        $inv = $this->danaInvoice(50000);
        try {
            DanaPayment::notify(['originalPartnerReferenceNo' => $inv['invoice_number'] . '-1', 'merchantId' => '216620000000000000001', 'amount' => ['value' => '1000.00'], 'latestTransactionStatus' => '00']);
            $this->fail('nominal berbeda harus ditolak');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
        }
        $this->assertSame('open', db_connect()->table('invoices')->where('id', $inv['id'])->get()->getRow()->status);
        try {
            DanaPayment::notify(['originalPartnerReferenceNo' => 'INV-000000-ZZZZZZ-1', 'latestTransactionStatus' => '00']);
            $this->fail('invoice tak dikenal harus ditolak');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    public function testNotConfiguredFallsBackToStaticFlow(): void
    {
        Settings::set('billing.dana_enabled', false);
        $inv = $this->danaInvoice();
        $this->assertFalse(DanaPayment::eligible($inv));
        $view = ManualPayment::view($inv);
        $this->assertNull($view['qris']);
        $this->assertSame('BCA', $view['banks'][0]['bank']);
    }
}
