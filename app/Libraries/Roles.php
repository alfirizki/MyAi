<?php

namespace App\Libraries;

/**
 * Peran staf. Admin memegang semua akses; peran lain hanya membuka halaman dashboard dan aksi API bidangnya.
 *   support   → tiket bantuan, daftar pengguna (lihat saja), pengumuman
 *   finance   → pembayaran, billing, toko, laporan token
 *   moderator → audit konten, kejadian moderasi, pengumuman
 */
final class Roles
{
    public const LABELS = ['user' => 'Pengguna', 'admin' => 'Administrator', 'support' => 'Staf dukungan', 'finance' => 'Staf keuangan', 'moderator' => 'Moderator'];

    /** Halaman dashboard per peran (admin: semua). */
    public const PAGES = [
        'support'   => ['tickets', 'users', 'announcements', 'account'],
        'finance'   => ['payments', 'billing', 'store', 'report', 'account'],
        'moderator' => ['content', 'announcements', 'account'],
    ];

    /** Aksi API admin per peran; akhiran * = awalan. */
    private const ACTIONS = [
        'support'   => ['admin_list', 'admin_support_*', 'admin_announcement_*', 'admin_staff_home'],
        'finance'   => ['admin_list', 'admin_payment_*', 'admin_invoice_refund', 'admin_qris_decode', 'admin_plan_save', 'admin_subscription_set', 'billing_status',
            'admin_store', 'admin_token_pack_*', 'admin_token_adjust', 'admin_voucher_*', 'admin_credit_adjust', 'token_report', 'admin_staff_home'],
        'moderator' => ['admin_list', 'admin_caudit_*', 'admin_moderation_events', 'admin_announcement_*', 'admin_staff_home'],
    ];

    public static function isStaff(?array $user): bool
    {
        $role = $user['role'] ?? '';

        return $role === 'admin' || isset(self::PAGES[$role]);
    }

    public static function can(?array $user, string $action): bool
    {
        $role = $user['role'] ?? '';
        if ($role === 'admin') {
            return true;
        }
        foreach (self::ACTIONS[$role] ?? [] as $pattern) {
            if ($pattern === $action || (str_ends_with($pattern, '*') && str_starts_with($action, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string>|null null = semua halaman (admin) */
    public static function pages(?array $user): ?array
    {
        $role = $user['role'] ?? '';

        return $role === 'admin' ? null : (self::PAGES[$role] ?? []);
    }

    /** Pengguna dengan peran yang membuka halaman tertentu (untuk notifikasi staf). @return list<int> */
    public static function usersWithPage(string $page): array
    {
        $roles = ['admin'];
        foreach (self::PAGES as $role => $pages) {
            if (in_array($page, $pages, true)) {
                $roles[] = $role;
            }
        }

        return array_map('intval', array_column(db_connect()->table('users')->select('id')->whereIn('role', $roles)->where('active', 1)->get()->getResultArray(), 'id'));
    }
}
