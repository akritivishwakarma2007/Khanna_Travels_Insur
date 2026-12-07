<?php
/**
 * quotation_app/routes/profile.php
 * Agency Profile REST API (Default Contact Number, Email, Address).
 */

function ensureAgencyProfileTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `agency_profile` (
          `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
          `contact_number` VARCHAR(60) NOT NULL DEFAULT '',
          `email` VARCHAR(191) NOT NULL DEFAULT '',
          `address` TEXT NULL,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function formatAgencyProfile(?array $row): array {
    return [
        'contactNumber' => trim((string)($row['contact_number'] ?? '')),
        'email'         => trim((string)($row['email'] ?? '')),
        'address'       => trim((string)($row['address'] ?? '')),
        'updatedAt'     => !empty($row['updated_at']) ? Response::formatIso($row['updated_at']) : null,
    ];
}

// ── GET /api/profile — Retrieve saved agency profile ──────────────────────────
$router->get('/api/profile', function () {
    try {
        $pdo = Database::getConnection();
        ensureAgencyProfileTable($pdo);

        $stmt = $pdo->query("SELECT contact_number, email, address, updated_at FROM agency_profile WHERE id = 1 LIMIT 1");
        $row = $stmt ? $stmt->fetch() : null;

        Response::json([
            'success' => true,
            'profile' => formatAgencyProfile($row ?: null),
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to load profile', 500);
    }
});

// ── PUT/POST /api/profile — Save agency profile ───────────────────────────────
$saveProfileHandler = function () use ($router) {
    $auth = Auth::requireAdmin();
    $body = $router->getJsonBody();

    $contactNumber = trim((string)($body['contactNumber'] ?? ''));
    $email = trim((string)($body['email'] ?? ''));
    $address = trim((string)($body['address'] ?? ''));

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        Response::error('Please enter a valid email address.', 400);
    }

    try {
        $pdo = Database::getConnection();
        ensureAgencyProfileTable($pdo);

        $stmt = $pdo->prepare("
            INSERT INTO agency_profile (id, contact_number, email, address, updated_at)
            VALUES (1, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                contact_number = VALUES(contact_number),
                email = VALUES(email),
                address = VALUES(address),
                updated_at = NOW()
        ");
        $stmt->execute([$contactNumber, $email, $address]);

        $fetch = $pdo->query("SELECT contact_number, email, address, updated_at FROM agency_profile WHERE id = 1 LIMIT 1");
        $row = $fetch ? $fetch->fetch() : null;

        AuditService::log('update', 'agency_profile', 1, $auth['agentId'] ?? 'admin');

        Response::json([
            'success' => true,
            'message' => 'Profile saved successfully.',
            'profile' => formatAgencyProfile($row ?: null),
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to save profile', 500);
    }
};

$router->put('/api/profile', $saveProfileHandler);
$router->post('/api/profile', $saveProfileHandler);
