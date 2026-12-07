<?php
/**
 * quotation_app/src/Services/AuditService.php
 * Records administrative and agent operational actions into the audit_logs table.
 * Strictly IDs, actions, and timestamps only (Zero PII).
 */

class AuditService {
    /**
     * Records an audit event.
     */
    public static function log(string $action, string $recordType, string|int $recordId, string $agentId): void {
        try {
            if (Database::isConnected()) {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare("
                    INSERT INTO audit_logs (action, record_type, record_id, agent_id, timestamp)
                    VALUES (?, ?, ?, ?, NOW())
                ");
                $stmt->execute([
                    $action,
                    $recordType,
                    (string)$recordId,
                    (string)$agentId,
                ]);
            }
        } catch (Throwable $e) {
            error_log("[AuditService] Error logging audit event: " . $e->getMessage());
        }
    }
}
