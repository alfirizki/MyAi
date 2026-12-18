<?php

namespace App\Libraries;

/** Audit log admin terstruktur & immutable (trigger DB menolak UPDATE/DELETE). */
final class Audit
{
    public static function log(?int $actorId, string $action, ?string $targetType = null, ?int $targetId = null, array $details = []): void
    {
        unset($details['password'], $details['new_password'], $details['key'], $details['api_key']);
        db_connect()->table('audit_logs')->insert([
            'actor_user_id'  => $actorId,
            'action'         => $action,
            'target_type'    => $targetType,
            'target_id'      => $targetId,
            'details_json'   => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'correlation_id' => Util::correlationId(),
            'ip'             => Util::clientIp(),
            'created_at'     => Util::now(),
        ]);
    }
}
