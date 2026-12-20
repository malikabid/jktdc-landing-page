<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;

/**
 * Database-backed fixed-window rate limiter for public write endpoints.
 */
class RateLimiter
{
    public const OTP_EMAIL_MAX = 5;
    public const OTP_EMAIL_WINDOW = 3600;

    public const OTP_IP_MAX = 20;
    public const OTP_IP_WINDOW = 3600;

    // Checks of a code (verify endpoint), counted separately from code requests.
    public const OTP_VERIFY_IP_MAX = 60;
    public const OTP_VERIFY_EMAIL_MAX = 30;
    public const OTP_VERIFY_WINDOW = 3600;

    public const BOOKING_CREATE_IP_MAX = 10;
    public const BOOKING_CREATE_IP_WINDOW = 3600;

    public const LOOKUP_IP_MAX = 20;
    public const LOOKUP_IP_WINDOW = 3600;

    public const PROOF_UPLOAD_IP_MAX = 10;
    public const PROOF_UPLOAD_IP_WINDOW = 3600;

    public const TEST_EMAIL_USER_MAX = 10;
    public const TEST_EMAIL_USER_WINDOW = 3600;

    private ConnectionInterface $db;

    public function __construct(?ConnectionInterface $db = null)
    {
        $this->db = $db ?? Capsule::connection();
    }

    /**
     * Build a fixed-length, PII-safe rate limit key.
     */
    public static function key(string $bucket, string $identifier): string
    {
        $normalized = strtolower(trim($identifier));

        return substr($bucket . ':' . hash('sha256', $normalized), 0, 191);
    }

    /**
     * Record one hit in the current window and report whether the request is allowed.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int, hits: int}
     */
    public function attempt(string $key, int $maxHits, int $windowSeconds = 3600, ?int $now = null): array
    {
        if ($maxHits < 1 || $windowSeconds < 1) {
            throw new \InvalidArgumentException('maxHits and windowSeconds must be positive integers.');
        }

        $now = $now ?? time();
        $windowStart = $this->windowStart($now, $windowSeconds);
        $driver = $this->db->getDriverName();

        if ($driver === 'sqlite') {
            $this->db->statement(
                'INSERT INTO rate_limits ("key", window_start, hits) VALUES (?, ?, 1) '
                . 'ON CONFLICT("key", window_start) DO UPDATE SET hits = hits + 1',
                [$key, $windowStart]
            );
        } else {
            $this->db->statement(
                'INSERT INTO rate_limits (`key`, window_start, hits) VALUES (?, ?, 1) '
                . 'ON DUPLICATE KEY UPDATE hits = hits + 1',
                [$key, $windowStart]
            );
        }

        $row = $this->db->table('rate_limits')
            ->where('key', $key)
            ->where('window_start', $windowStart)
            ->first();

        $hits = $row !== null ? (int) $row->hits : 1;
        $allowed = $hits <= $maxHits;
        $remaining = $allowed ? ($maxHits - $hits) : 0;
        $retryAfter = $allowed ? 0 : max(1, ($windowStart + $windowSeconds) - $now);

        return [
            'allowed' => $allowed,
            'remaining' => $remaining,
            'retry_after' => $retryAfter,
            'hits' => $hits,
        ];
    }

    /**
     * Read current window hit count without incrementing.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int, hits: int}
     */
    public function check(string $key, int $maxHits, int $windowSeconds = 3600, ?int $now = null): array
    {
        if ($maxHits < 1 || $windowSeconds < 1) {
            throw new \InvalidArgumentException('maxHits and windowSeconds must be positive integers.');
        }

        $now = $now ?? time();
        $windowStart = $this->windowStart($now, $windowSeconds);

        $row = $this->db->table('rate_limits')
            ->where('key', $key)
            ->where('window_start', $windowStart)
            ->first();

        $hits = $row !== null ? (int) $row->hits : 0;
        $allowed = $hits < $maxHits;
        $remaining = max(0, $maxHits - $hits);
        $retryAfter = $allowed ? 0 : max(1, ($windowStart + $windowSeconds) - $now);

        return [
            'allowed' => $allowed,
            'remaining' => $remaining,
            'retry_after' => $retryAfter,
            'hits' => $hits,
        ];
    }

    /**
     * Delete expired rate limit buckets older than the specified age in seconds.
     */
    public function prune(int $olderThanSeconds = 86400, ?int $now = null): int
    {
        $cutoff = ($now ?? time()) - $olderThanSeconds;

        return $this->db->table('rate_limits')
            ->where('window_start', '<', $cutoff)
            ->delete();
    }

    private function windowStart(int $now, int $windowSeconds): int
    {
        return (int) (floor($now / $windowSeconds) * $windowSeconds);
    }
}
