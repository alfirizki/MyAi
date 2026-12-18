<?php

namespace App\Libraries;

/** Workspace multi-tenant: pembuatan, keanggotaan, workspace aktif. */
final class Workspaces
{
    public static function create(int $ownerId, string $name, string $planCode = 'free'): array
    {
        $name = Util::title($name, 120);
        if ($name === '') {
            throw new ApiException('Nama workspace wajib diisi.', 422);
        }
        $db = db_connect();
        $uuid = Util::uuid4();
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) ?? '', '-') ?: 'workspace';
        $db->table('workspaces')->insert(['uuid' => $uuid, 'slug' => mb_substr($slug, 0, 100), 'name' => $name, 'created_by' => $ownerId, 'created_at' => Util::now()]);
        $id = (int) $db->insertID();
        $db->table('workspace_members')->insert(['workspace_id' => $id, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Util::now()]);
        $plan = $db->table('plans')->where('code', $planCode)->get()->getRowArray();
        if ($plan) {
            $db->table('subscriptions')->insert([
                'workspace_id' => $id, 'plan_id' => $plan['id'], 'status' => 'active',
                'starts_at' => Util::now(), 'current_period_start' => Util::now(), 'created_at' => Util::now(), 'updated_at' => Util::now(),
            ]);
        }

        return ['id' => $id, 'uuid' => $uuid, 'name' => $name, 'slug' => $slug];
    }

    public static function listFor(int $userId): array
    {
        return db_connect()->table('workspace_members m')
            ->select('w.id, w.uuid, w.slug, w.name, m.role')
            ->join('workspaces w', 'w.id = m.workspace_id')
            ->where('m.user_id', $userId)->orderBy('w.name')->get()->getResultArray();
    }

    /** Workspace aktif pengguna; membuat workspace pribadi bila belum punya. */
    public static function current(array $user): array
    {
        $list = self::listFor((int) $user['id']);
        foreach ($list as $ws) {
            if ((int) $ws['id'] === (int) $user['current_workspace_id']) {
                return $ws;
            }
        }
        if (! $list) {
            self::create((int) $user['id'], 'Workspace ' . explode('@', $user['email'])[0]);
            $list = self::listFor((int) $user['id']);
        }
        db_connect()->table('users')->where('id', $user['id'])->update(['current_workspace_id' => $list[0]['id']]);

        return $list[0];
    }

    public static function role(int $workspaceId, int $userId): ?string
    {
        $row = db_connect()->table('workspace_members')->select('role')->where(['workspace_id' => $workspaceId, 'user_id' => $userId])->get()->getRow();

        return $row->role ?? null;
    }

    public static function ownerCount(int $workspaceId): int
    {
        return db_connect()->table('workspace_members')->where(['workspace_id' => $workspaceId, 'role' => 'owner'])->countAllResults();
    }
}
