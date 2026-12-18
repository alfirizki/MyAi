<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Rate limit fixed-window yang DIBAGI antar server lewat MariaDB (tabel rate_limits).
 * Satu query atomik INSERT ... ON DUPLICATE KEY UPDATE per hit, sehingga aman untuk
 * beberapa web server di belakang load balancer tanpa Redis.
 * Set chatai.rateLimitBackend = cache untuk memakai CI4 Throttler (mis. cache redis).
 */
final class RateLimiter
{
    public static function backend(): string
    {
        return config(ChatAI::class)->rateLimitBackend;
    }

    public static function hit(string $bucket, string $key): void
    {
        $limits = config(ChatAI::class)->rateLimits;
        if (! isset($limits[$bucket])) {
            return;
        }
        [$capacity, $seconds] = $limits[$bucket];
        self::limit($bucket, $key, $capacity, $seconds);
    }

    /**
     * Rate limit dengan kapasitas eksplisit (mis. RPM per API key).
     * @return array{limit:int, remaining:int, reset:int} info untuk header X-RateLimit-*
     */
    public static function limit(string $bucket, string $key, int $capacity, int $seconds): array
    {
        $capacity = max(1, $capacity);
        if (self::backend() === 'cache') {
            $throttler = service('throttler');
            if ($throttler->check('rl_' . $bucket . '_' . hash('sha256', $key), $capacity, $seconds, 1) === false) {
                self::deny(max(1, (int) $throttler->getTokenTime()));
            }

            return ['limit' => $capacity, 'remaining' => 0, 'reset' => $seconds];
        }
        $now = time();
        $window = intdiv($now, $seconds) * $seconds;
        $id = hash('sha256', $bucket . "\0" . $key);
        $db = db_connect();
        $db->query(
            'INSERT INTO rate_limits (bucket_key, hits, window_start, expires_at) VALUES (?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE hits = IF(window_start = VALUES(window_start), hits + 1, 1),
                                     window_start = VALUES(window_start), expires_at = VALUES(expires_at)',
            [$id, $window, $window + $seconds]
        );
        $row = $db->query('SELECT hits, window_start FROM rate_limits WHERE bucket_key = ?', [$id])->getRowArray();
        if ($row && (int) $row['window_start'] === $window && (int) $row['hits'] > $capacity) {
            self::deny(max(1, $window + $seconds - $now));
        }
        if (random_int(1, 200) === 1) {
            $db->table('rate_limits')->where('expires_at <', $now - 3600)->delete();
        }

        return ['limit' => $capacity, 'remaining' => max(0, $capacity - (int) ($row['hits'] ?? 0)), 'reset' => max(1, $window + $seconds - $now)];
    }

    private static function deny(int $wait): never
    {
        throw new ApiException('Terlalu banyak permintaan. Coba lagi dalam ' . $wait . ' detik.', 429, ['retry_after' => $wait]);
    }
}
