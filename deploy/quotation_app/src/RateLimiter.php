<?php
/**
 * quotation_app/src/RateLimiter.php
 * Database-backed rate limiting using the `rate_limits` table (Amendment 6).
 * No Redis or background daemons required.
 */

class RateLimiter {
    /**
     * Checks rate limit and records a hit if within limit.
     *
     * @param string $identifier
     * @param int $maxHits
     * @param int $decaySeconds
     * @return bool True if allowed, false if limited
     */
    public static function check(string $identifier, int $maxHits, int $decaySeconds): bool {
        if (self::isLimited($identifier, 'general', $maxHits, $decaySeconds)) {
            return false;
        }
        self::hit($identifier, 'general', $decaySeconds);
        return true;
    }

    /**
     * Checks if a key has exceeded its limit.
     *
     * @param string $identifier IP address, token, or agent ID
     * @param string $action e.g. 'login', 'passport_extract'
     * @param int $maxHits Maximum allowed hits
     * @param int $decaySeconds Window in seconds
     * @return bool True if rate limited (exceeded), false otherwise
     */
    public static function isLimited(string $identifier, string $action, int $maxHits, int $decaySeconds): bool {
        try {
            $pdo = Database::getConnection();
            $now = time();

            // Clean expired records for this identifier & action
            $cleanStmt = $pdo->prepare("DELETE FROM rate_limits WHERE identifier = ? AND action = ? AND reset_time < ?");
            $cleanStmt->execute([$identifier, $action, $now]);

            $stmt = $pdo->prepare("SELECT hits FROM rate_limits WHERE identifier = ? AND action = ? AND reset_time >= ?");
            $stmt->execute([$identifier, $action, $now]);
            $row = $stmt->fetch();

            if ($row && (int)$row['hits'] >= $maxHits) {
                return true;
            }

            return false;
        } catch (Throwable $e) {
            // Fail open if database is temporarily unavailable
            error_log("[RateLimiter] Check error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Records a hit against the rate limiter.
     *
     * @return int Current hits count
     */
    public static function hit(string $identifier, string $action, int $decaySeconds): int {
        try {
            $pdo = Database::getConnection();
            $now = time();
            $resetTime = $now + $decaySeconds;

            $stmt = $pdo->prepare("
                INSERT INTO rate_limits (identifier, action, hits, reset_time)
                VALUES (?, ?, 1, ?)
                ON DUPLICATE KEY UPDATE
                    hits = IF(reset_time < VALUES(reset_time), 1, hits + 1),
                    reset_time = IF(reset_time < VALUES(reset_time), VALUES(reset_time), reset_time)
            ");
            // Since identifier+action doesn't have a unique key, we check/upsert manually:
            $selectStmt = $pdo->prepare("SELECT id, hits, reset_time FROM rate_limits WHERE identifier = ? AND action = ? AND reset_time >= ?");
            $selectStmt->execute([$identifier, $action, $now]);
            $existing = $selectStmt->fetch();

            if ($existing) {
                $updateStmt = $pdo->prepare("UPDATE rate_limits SET hits = hits + 1 WHERE id = ?");
                $updateStmt->execute([$existing['id']]);
                return (int)$existing['hits'] + 1;
            } else {
                $insertStmt = $pdo->prepare("INSERT INTO rate_limits (identifier, action, hits, reset_time) VALUES (?, ?, 1, ?)");
                $insertStmt->execute([$identifier, $action, $resetTime]);
                return 1;
            }
        } catch (Throwable $e) {
            error_log("[RateLimiter] Hit error: " . $e->getMessage());
            return 1;
        }
    }

    /**
     * Clears rate limit counter (e.g. after successful login).
     */
    public static function clear(string $identifier, string $action): void {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("DELETE FROM rate_limits WHERE identifier = ? AND action = ?");
            $stmt->execute([$identifier, $action]);
        } catch (Throwable $e) {
            error_log("[RateLimiter] Clear error: " . $e->getMessage());
        }
    }
}
