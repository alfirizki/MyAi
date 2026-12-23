<?php

use App\Libraries\ApiException;
use App\Libraries\Auth;
use App\Libraries\Mailer;
use App\Libraries\Period;
use App\Libraries\Profile;
use App\Libraries\Quota;
use App\Libraries\Settings;
use App\Libraries\Util;
use Tests\Support\DbTestCase;

/**
 * 1.25.0: profil wajib, verifikasi email pendaftaran manual, zona waktu WIB, siklus kuota Free.
 *
 * @internal
 */
final class ProfilePeriodTest extends DbTestCase
{
    public function testMonthRangeUsesWibBoundaries(): void
    {
        $this->assertSame(['2027-01', '2026-12-31 17:00:00', '2027-01-31 17:00:00'], Util::monthRange('2027-01'));
        // 31 Des 2026 18.00 UTC = 1 Jan 2027 01.00 WIB → sudah bulan Januari.
        $this->assertSame('2027-01', Util::localMonth(strtotime('2026-12-31 18:00:00 UTC')));
        $this->assertSame('2026-12', Util::localMonth(strtotime('2026-12-31 16:59:00 UTC')));
    }

    public function testFreeCycleClampsToMonthEnd(): void
    {
        // Jangkar 31 Jan 2026 01.00 WIB (30 Jan 18.00 UTC).
        $anchor = '2026-01-30 18:00:00';
        $this->assertSame(['2026-01-30 18:00:00', '2026-02-27 18:00:00'], Period::cycle($anchor, strtotime('2026-02-10 00:00:00 UTC')));
        $this->assertSame(['2026-02-27 18:00:00', '2026-03-30 18:00:00'], Period::cycle($anchor, strtotime('2026-03-01 00:00:00 UTC')));
        $this->assertSame(['2026-03-30 18:00:00', '2026-04-29 18:00:00'], Period::cycle($anchor, strtotime('2026-04-01 00:00:00 UTC')));
        $this->assertSame('5 Jan 2027 21.30 WIB', Period::wib('2027-01-05 14:30:00'));
    }

    public function testFreeQuotaStartsCountingAtFirstUse(): void
    {
        $u = $this->user('free');
        $ws = \App\Libraries\Workspaces::create((int) $u['id'], 'WS Free ' . Util::token(3));
        $id = (int) $ws['id'];
        db_connect()->table('subscriptions')->where('workspace_id', $id)->delete();
        \App\Libraries\Entitlements::flush();
        Period::flush();
        $this->assertTrue(Period::isFree($id));

        $p = Period::workspace($id);
        $this->assertFalse($p['started'], 'belum ada pemakaian → siklus belum berjalan');
        $this->assertSame(0, Quota::workspaceUsedThisMonth($id));

        Period::touch($id);
        $p = Period::workspace($id);
        $this->assertTrue($p['started']);
        $anchor = db_connect()->table('workspaces')->select('free_cycle_start')->where('id', $id)->get()->getRow()->free_cycle_start;
        $this->assertSame($anchor, $p['start']);
        $this->assertSame(Period::utc(Period::addMonths(new DateTimeImmutable($anchor . ' UTC'), 1)), $p['end']);

        Period::touch($id); // idempoten
        $this->assertSame($anchor, db_connect()->table('workspaces')->select('free_cycle_start')->where('id', $id)->get()->getRow()->free_cycle_start);
    }

    public function testPaidWorkspaceUsesWibCalendarMonth(): void
    {
        [$ws] = $this->workspace('pro');
        Period::flush();
        $p = Period::workspace((int) $ws['id']);
        $this->assertSame('month', $p['kind']);
        [, $start, $end] = Util::monthRange();
        $this->assertSame([$start, $end], [$p['start'], $p['end']]);
    }

    public function testProfileValidationAndCompleteness(): void
    {
        $u = $this->user('prof');
        $this->assertTrue(Profile::required($u));
        try {
            Profile::validate(['gender' => 'male', 'country' => 'ID', 'province_code' => '12', 'city_code' => '3171']);
            $this->fail('kota bukan bagian provinsi harus ditolak');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status ?? $e->getCode());
        }
        Profile::save((int) $u['id'], ['gender' => 'female', 'country' => 'ID', 'province_code' => '12', 'city_code' => '1275']);
        $u = db_connect()->table('users')->where('id', $u['id'])->get()->getRowArray();
        $this->assertSame('Kota Binjai', $u['city']);
        $this->assertSame('Sumatera Utara', $u['province']);
        $this->assertFalse(Profile::required($u));
        $this->assertNotNull($u['profile_completed_at']);

        $v = Profile::validate(['gender' => 'male', 'country' => 'MY', 'province' => 'Selangor', 'city' => 'Shah Alam']);
        $this->assertSame(['MY', 'Selangor', 'Shah Alam', null], [$v['country'], $v['province'], $v['city'], $v['city_code']]);
    }

    public function testManualSignupMustVerifyEmailWhenMailerConfigured(): void
    {
        $u = $this->user('verif');
        db_connect()->table('users')->where('id', $u['id'])->update(['verify_required' => 1]);
        $u = db_connect()->table('users')->where('id', $u['id'])->get()->getRowArray();

        $this->assertFalse(Auth::verificationEnforced(), 'tanpa layanan email, verifikasi tidak diwajibkan');
        Mailer::$outbox = [];
        $this->assertTrue(Auth::verificationEnforced());
        Settings::set('auth.require_email_verification', false);
        Settings::flush();
        $this->assertFalse(Auth::verificationEnforced(), 'admin bisa mematikan');
        Settings::set('auth.require_email_verification', true);
        Settings::flush();

        $this->assertTrue(Auth::awaitingVerification($u));
        $u['email_verified_at'] = Util::now();
        $this->assertFalse(Auth::awaitingVerification($u));
        $old = $this->user('lama'); // akun lama (verify_required = 0) tidak terkunci
        $this->assertFalse(Auth::awaitingVerification($old));
    }
}
