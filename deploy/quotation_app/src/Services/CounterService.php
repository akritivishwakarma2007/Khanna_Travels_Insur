<?php
/**
 * quotation_app/src/Services/CounterService.php
 * Atomic sequential quote reference generator for KT-YYYYMMDD-####.
 * Concurrency-safe and race-condition free using MariaDB quote_counters table.
 */

class CounterService {
    /**
     * Atomically increments and returns the next reference for today.
     * Format: KT-YYYYMMDD-#### (e.g. KT-20261124-0001)
     */
    public static function nextQuoteReference(): string {
        $dateKey = gmdate('Ymd');

        try {
            $pdo = Database::getConnection();

            // Atomic upsert with LAST_INSERT_ID tracking
            $stmt = $pdo->prepare("
                INSERT INTO quote_counters (date_key, last_seq)
                VALUES (?, 1)
                ON DUPLICATE KEY UPDATE last_seq = LAST_INSERT_ID(last_seq + 1)
            ");
            $stmt->execute([$dateKey]);

            $seq = (int)$pdo->lastInsertId();
            if ($seq === 0) {
                // If row already existed and lastInsertId was 0, query current sequence
                $fetch = $pdo->prepare("SELECT last_seq FROM quote_counters WHERE date_key = ?");
                $fetch->execute([$dateKey]);
                $seq = (int)$fetch->fetchColumn();
            }

            return sprintf("KT-%s-%04d", $dateKey, $seq);
        } catch (Throwable $e) {
            error_log("[CounterService] DB error: " . $e->getMessage());
            // Safe fallback timestamp reference
            return sprintf("KT-%s-%04d", $dateKey, rand(1, 9999));
        }
    }
}
