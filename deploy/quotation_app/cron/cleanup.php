<?php
/**
 * quotation_app/cron/cleanup.php
 * Background scheduled cleanup job for cPanel.
 * 
 * Scheduled in cPanel Cron Jobs (Every 15 minutes):
 *   * /15 * * * * /usr/local/bin/php /home/USER/quotation_app/cron/cleanup.php >/dev/null 2>&1
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$nowIso = Response::isoNow();
echo "[{$nowIso}] [cron/cleanup] Starting scheduled cleanup job...\n";

try {
    $pdo = Database::getConnection();

    // 1. Purge expired saved quote drafts (expires_at < NOW)
    $purgeStmt = $pdo->prepare("DELETE FROM saved_quotes WHERE expires_at < UTC_TIMESTAMP()");
    $purgeStmt->execute();
    $purgedQuotes = $purgeStmt->rowCount();
    if ($purgedQuotes > 0) {
        echo "  -> Purged {$purgedQuotes} expired saved quote(s).\n";
    }

    // 2. Clean expired rate limits
    $cleanLimits = $pdo->prepare("DELETE FROM rate_limits WHERE reset_time < UNIX_TIMESTAMP()");
    $cleanLimits->execute();
    $purgedLimits = $cleanLimits->rowCount();
    if ($purgedLimits > 0) {
        echo "  -> Cleaned {$purgedLimits} expired rate limit entries.\n";
    }

    // 3. Policy Retention Purge (if policy_retention_years is configured)
    $retentionYears = $GLOBALS['config']['security']['policy_retention_years'] ?? null;
    if ($retentionYears !== null && (int)$retentionYears > 0) {
        $years = (int)$retentionYears;
        $policyStmt = $pdo->prepare("
            DELETE FROM policies 
            WHERE issued_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? YEAR)
        ");
        $policyStmt->execute([$years]);
        $purgedPolicies = $policyStmt->rowCount();
        if ($purgedPolicies > 0) {
            echo "  -> Purged {$purgedPolicies} policies older than {$years} years.\n";
        }
    }

    echo "[{$nowIso}] [cron/cleanup] Cleanup completed successfully.\n";
    exit(0);
} catch (Throwable $e) {
    echo "❌ [cron/cleanup] Cleanup error: " . $e->getMessage() . "\n";
    exit(1);
}
