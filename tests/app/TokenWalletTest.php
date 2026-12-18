<?php

use App\Libraries\ApiException;
use App\Libraries\ManualPayment;
use App\Libraries\TokenWallet;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/**
 * @internal
 */
final class TokenWalletTest extends DbTestCase
{
    public function testOnlyUsageAboveMonthlyQuotaIsChargedToPacks(): void
    {
        $this->setTokenLimit('pro', 10000);
        [$ws, $u] = $this->workspace();
        $id = (int) $ws['id'];
        TokenWallet::adjust($id, 20000, 'bonus', null);

        $this->assertSame(0, TokenWallet::consume($this->usage($id, (int) $u['id'], 8000)));
        $this->assertSame(3000, TokenWallet::consume($this->usage($id, (int) $u['id'], 5000)), 'hanya kelebihan 3.000');
        $this->assertSame(4000, TokenWallet::consume($this->usage($id, (int) $u['id'], 4000)));
        $this->assertSame(13000, TokenWallet::balance($id));

        $usage = $this->usage($id, (int) $u['id'], 1000);
        TokenWallet::consume($usage);
        $this->assertSame(0, TokenWallet::consume($usage), 'idempoten');
        $this->assertSame(12000, TokenWallet::balance($id));
    }

    public function testFifoByExpiryAndExpiredGrantsIgnored(): void
    {
        $this->setTokenLimit('pro', 1000);
        [$ws, $u] = $this->workspace();
        $id = (int) $ws['id'];
        TokenWallet::adjust($id, 5000, 'lama', null, 60);
        TokenWallet::adjust($id, 5000, 'segera habis', null, 2);
        TokenWallet::adjust($id, 9000, 'kedaluwarsa', null, 1);
        db_connect()->table('token_grants')->where(['workspace_id' => $id, 'note' => 'kedaluwarsa'])->update(['expires_at' => Util::now(-60)]);
        $this->assertSame(10000, TokenWallet::balance($id));

        $this->usage($id, (int) $u['id'], 1000);
        TokenWallet::consume($this->usage($id, (int) $u['id'], 6000));
        $left = array_column(db_connect()->table('token_grants')->select('note, tokens_left')->where('workspace_id', $id)->get()->getResultArray(), 'tokens_left', 'note');
        $this->assertSame(0, (int) $left['segera habis']);
        $this->assertSame(4000, (int) $left['lama']);
    }

    public function testExhaustedWorkspaceCannotUseUntilTopUp(): void
    {
        $this->setTokenLimit('pro', 1000);
        [$ws, $u] = $this->workspace();
        $id = (int) $ws['id'];
        $this->usage($id, (int) $u['id'], 1000);
        $this->assertFalse(TokenWallet::canUse($id));
        TokenWallet::adjust($id, 2000, 'bonus', null);
        $this->assertTrue(TokenWallet::canUse($id));
    }

    public function testDeductBeyondBalanceRejected(): void
    {
        [$ws] = $this->workspace();
        TokenWallet::adjust((int) $ws['id'], 1000, 'bonus', null);
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        TokenWallet::adjust((int) $ws['id'], -5000, 'koreksi', null);
    }

    public function testPurchaseAppliedOnceWithPackValidity(): void
    {
        [$ws, $owner] = $this->workspace();
        $inv = ManualPayment::createTokenOrder($ws, $this->pack(), $owner);
        ManualPayment::confirm($inv, $this->user('admin'), '');
        $this->assertSame(1000000, TokenWallet::balance((int) $ws['id']));
        $this->assertSame(1000000, TokenWallet::applyPurchase($this->invoice($inv['invoice_number']), null), 'konfirmasi ulang tidak menambah token');
        $g = db_connect()->table('token_grants')->where('invoice_id', $inv['id'])->get()->getRowArray();
        $this->assertEqualsWithDelta(time() + 60 * 86400, strtotime($g['expires_at'] . ' UTC'), 120);
    }
}
