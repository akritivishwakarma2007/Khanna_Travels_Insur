<?php
/**
 * quotation_app/cron/send_reminders.php
 * Daily insurance expiry reminder cron job for cPanel.
 *
 * Recommended cPanel Cron Job (09:00 AM IST = 03:30 UTC daily):
 *   30 3 * * * /usr/local/bin/php /home/USER/quotation_app/cron/send_reminders.php >> /home/USER/quotation_app/cron_reminders.log 2>&1
 *
 * Safe to run repeatedly:
 * - Acquires an exclusive non-blocking file lock (flock) + MariaDB advisory lock.
 * - Marks each due timing in `reminders_sent` immediately after successful send.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Forbidden: CLI execution only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

$lockCandidates = [
    dirname(__DIR__) . '/.send_reminders.lock',
    rtrim(sys_get_temp_dir(), '/\\') . '/khanna_send_reminders.lock',
];

$lockFp = null;
$lockPathUsed = null;
foreach ($lockCandidates as $candidate) {
    $fp = @fopen($candidate, 'c+');
    if ($fp !== false) {
        $lockFp = $fp;
        $lockPathUsed = $candidate;
        break;
    }
}

if ($lockFp === null) {
    fwrite(STDERR, "[cron/send_reminders] Unable to open lock file. Aborting.\n");
    exit(1);
}

if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "[" . Response::isoNow() . "] [cron/send_reminders] Another reminder job is already running. Exiting.\n";
    fclose($lockFp);
    exit(0);
}

$dbLockAcquired = false;
$pdo = null;

try {
    $pdo = Database::getConnection();

    // Secondary DB-level advisory lock to guard multi-worker environments
    $lockStmt = $pdo->query("SELECT GET_LOCK('khanna_send_reminders', 0)");
    $dbLockAcquired = ((int)$lockStmt->fetchColumn()) === 1;
    if (!$dbLockAcquired) {
        echo "[" . Response::isoNow() . "] [cron/send_reminders] Database lock held by another worker. Exiting.\n";
        exit(0);
    }

    $nowIso = Response::isoNow();
    echo "[{$nowIso}] [cron/send_reminders] Starting reminder run...\n";

    $summary = ReminderService::processReminders($pdo);

    echo sprintf(
        "[%s] [cron/send_reminders] Finished IST Date %s | Total: %d | Sent: %d | Expired: %d | Errors: %d\n",
        Response::isoNow(),
        $summary['todayStr'],
        $summary['totalProcessed'],
        $summary['remindersSent'],
        $summary['expiredCount'],
        $summary['errors']
    );

    exit($summary['errors'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "[cron/send_reminders] Fatal error: " . MailService::sanitizeError($e->getMessage()) . "\n");
    exit(1);
} finally {
    if ($dbLockAcquired && $pdo instanceof PDO) {
        try {
            $pdo->query("SELECT RELEASE_LOCK('khanna_send_reminders')");
        } catch (Throwable) {
            // Ignore cleanup error on shutdown
        }
    }
    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}
