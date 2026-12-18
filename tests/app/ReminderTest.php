<?php

use App\Libraries\Mailer;
use App\Libraries\Reminders;
use App\Libraries\Settings;
use App\Libraries\TokenWallet;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/**
 * @internal
 */
final class ReminderTest extends DbTestCase
{
    private function subscription(int $wsId): \CodeIgniter\Database\BaseBuilder
    {
        return db_connect()->table('subscriptions')->where('workspace_id', $wsId);
    }

    public function testSkipsWithoutSmtpOrWhenDisabled(): void
    {
        $this->assertSame(['skipped' => 'SMTP belum diatur'], Reminders::run());
        Settings::set('billing.reminders', false);
        Mailer::$outbox = [];
        $this->assertArrayHasKey('skipped', Reminders::run());
        Settings::set('billing.reminders', true);
    }

    public function testSendsEachReminderOnceToOwnersAndAdmins(): void
    {
        Mailer::$outbox = [];
        Settings::set('billing.reminder_days', 3);
        $this->setPlanPrice('pro', 99000);
        $this->setTokenLimit('pro', 10000);

        // 1. paket berakhir dalam 2 hari
        [$a, $ua] = $this->workspace();
        $this->subscription($a['id'])->update(['current_period_end' => Util::now(2 * 86400)]);
        $admin = $this->user('wsadmin');
        $member = $this->user('member');
        db_connect()->table('workspace_members')->insertBatch([
            ['workspace_id' => $a['id'], 'user_id' => $admin['id'], 'role' => 'admin', 'created_at' => Util::now()],
            ['workspace_id' => $a['id'], 'user_id' => $member['id'], 'role' => 'member', 'created_at' => Util::now()],
        ]);
        // paket berakhir 10 hari lagi → belum diingatkan
        [$far] = $this->workspace();
        $this->subscription($far['id'])->update(['current_period_end' => Util::now(10 * 86400)]);
        // 2. masa tenggang
        [$g] = $this->workspace();
        $this->subscription($g['id'])->update(['status' => 'grace', 'current_period_end' => Util::now(-86400), 'grace_ends_at' => Util::now(6 * 86400)]);
        // 3. token Toko kedaluwarsa dalam 1 hari, dan yang sudah habis tidak diingatkan
        [$t, $ut] = $this->workspace();
        TokenWallet::adjust((int) $t['id'], 50000, 'bonus', null, 1);
        TokenWallet::adjust((int) $t['id'], 0 + 30000, 'bonus 2', null, 30);
        // 4. kuota 90%
        [$q, $uq] = $this->workspace();
        $this->usage((int) $q['id'], (int) $uq['id'], 9500);
        // paket free (harga 0) tidak diingatkan soal perpanjangan
        [$free] = $this->workspace('free');
        $this->subscription($free['id'])->update(['current_period_end' => Util::now(86400)]);

        $r = Reminders::run();
        $this->assertSame(1, $r['sub_expiring']);
        $this->assertSame(1, $r['sub_grace']);
        $this->assertSame(1, $r['tokens_expiring']);
        $this->assertSame(1, $r['quota_90']);

        $to = array_column(Mailer::$outbox, 'to');
        $this->assertContains($ua['email'], $to);
        $this->assertContains($admin['email'], $to, 'admin workspace ikut menerima');
        $this->assertNotContains($member['email'], $to, 'member biasa tidak menerima');
        $this->assertContains($ut['email'], $to);
        $this->assertContains($uq['email'], $to);
        $this->assertSame(count(Mailer::$outbox), $r['emails']);
        $subjects = implode("\n", array_column(Mailer::$outbox, 'subject'));
        $this->assertStringContainsString('Paket Pro berakhir', $subjects);
        $this->assertStringContainsString('50.000 token akan kedaluwarsa', $subjects);
        $this->assertStringContainsString('hampir habis', $subjects);
        $body = Mailer::$outbox[0]['text'];
        $this->assertStringContainsString('/?view=toko', $body);

        // dijalankan lagi → tidak ada email ganda
        Mailer::$outbox = [];
        $again = Reminders::run();
        $this->assertSame(0, $again['emails']);
        $this->assertSame([], Mailer::$outbox);

        // perpanjangan → periode baru → pengingat baru untuk periode itu nanti
        $this->subscription($a['id'])->update(['current_period_end' => Util::now(86400 + 3600)]);
        $this->assertSame(1, Reminders::run()['sub_expiring']);
    }

    public function testDryRunDoesNotRecord(): void
    {
        [$a] = $this->workspace();
        $this->setPlanPrice('pro', 99000);
        $this->subscription($a['id'])->update(['current_period_end' => Util::now(86400)]);
        $dry = Reminders::run(true);
        $this->assertGreaterThanOrEqual(1, $dry['sub_expiring']);
        $this->assertFalse(Reminders::sent((int) $a['id'], 'sub_expiring', substr(Util::now(86400), 0, 10)));
    }
}
