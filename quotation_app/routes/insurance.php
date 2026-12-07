<?php
/**
 * quotation_app/routes/insurance.php
 * Personal Insurance Renewal Records & Document Storage REST API.
 * Exact parity with Node.js server/routes/insurance.js.
 */

function getInsuranceUploadsDir(): string {
    $dir = dirname(__DIR__) . '/uploads_secure';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    return $dir;
}

function normalizeInsuranceReminders(?array $input): array {
    $defaults = [];
    foreach (ReminderService::DEFAULT_TIMINGS as $days) {
        $defaults[] = ['daysBefore' => $days, 'enabled' => true];
    }

    if (!is_array($input) || empty($input)) {
        return $defaults;
    }

    $cleaned = [];
    foreach ($input as $item) {
        if (!is_array($item) || !isset($item['daysBefore'])) {
            continue;
        }
        $days = (int)$item['daysBefore'];
        if ($days > 0) {
            $cleaned[] = [
                'daysBefore' => $days,
                'enabled'    => !empty($item['enabled']),
            ];
        }
    }

    return !empty($cleaned) ? $cleaned : $defaults;
}

function isValidYmdDate(?string $val): bool {
    if (!$val || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
        return false;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $val));
    return checkdate($m, $d, $y);
}

function ensureInsuranceExtendedSchema(PDO $pdo): bool {
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    try {
        $colStmt = $pdo->query("SHOW COLUMNS FROM insurance_records LIKE 'extra_details'");
        $hasCol = (bool)($colStmt ? $colStmt->fetch() : false);
        if (!$hasCol) {
            $pdo->exec("ALTER TABLE insurance_records MODIFY COLUMN type ENUM('vehicle', 'health', 'other') NOT NULL, ADD COLUMN extra_details JSON NULL AFTER notes");
        }
        $checked = true;
    } catch (Throwable $e) {
        $checked = false;
    }
    return $checked;
}

// ── GET /api/insurance/check-duplicate ────────────────────────────────────────
$router->get('/api/insurance/check-duplicate', function () {
    Auth::requireAdmin();

    $fullName = trim((string)($_GET['fullName'] ?? ''));
    $policyNumber = trim((string)($_GET['policyNumber'] ?? ''));
    $excludeId = isset($_GET['excludeId']) && $_GET['excludeId'] !== '' ? (int)$_GET['excludeId'] : null;

    if ($fullName === '' || $policyNumber === '') {
        Response::json(['isDuplicate' => false]);
    }

    try {
        $pdo = Database::getConnection();
        $sql = "SELECT id, full_name, policy_number FROM insurance_records WHERE LOWER(TRIM(full_name)) = LOWER(?) AND LOWER(TRIM(policy_number)) = LOWER(?)";
        $params = [$fullName, $policyNumber];

        if ($excludeId !== null && $excludeId > 0) {
            $sql .= " AND id != ?";
            $params[] = $excludeId;
        }
        $sql .= " LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $match = $stmt->fetch();

        Response::json([
            'isDuplicate'     => (bool)$match,
            'duplicateRecord' => $match ? [
                'id'           => (int)$match['id'],
                'fullName'     => $match['full_name'],
                'policyNumber' => $match['policy_number'],
            ] : null,
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── POST /api/insurance/test-email ────────────────────────────────────────────
$router->post('/api/insurance/test-email', function () {
    Auth::requireAdmin();

    $result = ReminderService::sendTestEmailToCustomerCare();
    if (!$result['success']) {
        Response::error($result['message'] ?? 'Failed to send test email', 500);
    }

    Response::json($result);
});

// ── GET /api/insurance — List & filter records ────────────────────────────────
$router->get('/api/insurance', function () {
    Auth::requireAdmin();

    try {
        $pdo = Database::getConnection();
        $where = ['1=1'];
        $params = [];

        $type = strtolower(trim((string)($_GET['type'] ?? '')));
        if (in_array($type, ['vehicle', 'health', 'other'], true)) {
            $where[] = 'type = ?';
            $params[] = $type;
        }

        $status = strtolower(trim((string)($_GET['status'] ?? '')));
        if (in_array($status, ['active', 'renewed', 'expired'], true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        }

        $search = trim((string)($_GET['search'] ?? ''));
        if ($search !== '') {
            $wild = "%{$search}%";
            if (ensureInsuranceExtendedSchema($pdo)) {
                $where[] = '(full_name LIKE ? OR policy_number LIKE ? OR vehicle_number LIKE ? OR insurer LIKE ? OR phone LIKE ? OR email LIKE ? OR extra_details LIKE ?)';
                array_push($params, $wild, $wild, $wild, $wild, $wild, $wild, $wild);
            } else {
                $where[] = '(full_name LIKE ? OR policy_number LIKE ? OR vehicle_number LIKE ? OR insurer LIKE ? OR phone LIKE ? OR email LIKE ?)';
                array_push($params, $wild, $wild, $wild, $wild, $wild, $wild);
            }
        }

        $sql = 'SELECT * FROM insurance_records WHERE ' . implode(' AND ', $where) . ' ORDER BY expiry_date ASC, created_at DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $formatted = array_map([ReminderService::class, 'formatRecord'], $rows);
        Response::json($formatted);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to fetch insurance records', 500);
    }
});

// ── GET /api/insurance/:id — Single record ────────────────────────────────────
$router->get('/api/insurance/:id', function ($params) {
    Auth::requireAdmin();
    $id = (int)$params['id'];

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Insurance record not found', 404);
        }

        Response::json(ReminderService::formatRecord($row));
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to fetch insurance record', 500);
    }
});

// ── POST /api/insurance — Create record ───────────────────────────────────────
$router->post('/api/insurance', function () use ($router) {
    $auth = Auth::requireAdmin();
    $body = $router->getJsonBody();

    $type = strtolower(trim((string)($body['type'] ?? '')));
    if (!in_array($type, ['vehicle', 'health', 'other'], true)) {
        Response::error('Valid insurance type ("vehicle", "health", or "other") is required.', 400);
    }

    $fullName = trim((string)($body['fullName'] ?? ''));
    if ($fullName === '') {
        Response::error('Full name is required.', 400);
    }

    $issueDate = trim((string)($body['issueDate'] ?? ''));
    if (!isValidYmdDate($issueDate)) {
        Response::error('Valid issue date (YYYY-MM-DD) is required.', 400);
    }

    $expiryDate = trim((string)($body['expiryDate'] ?? ''));
    if (!isValidYmdDate($expiryDate)) {
        Response::error('Valid expiry date (YYYY-MM-DD) is required.', 400);
    }

    if ($expiryDate <= $issueDate) {
        Response::error('Expiry date must be after the issue date.', 400);
    }

    $email = trim((string)($body['email'] ?? ''));
    $phone = trim((string)($body['phone'] ?? ''));
    $policyNumber = trim((string)($body['policyNumber'] ?? ''));
    $insurer = trim((string)($body['insurer'] ?? ''));
    $vehicleNumber = $type === 'vehicle' ? strtoupper(trim((string)($body['vehicleNumber'] ?? ''))) : '';
    $notes = trim((string)($body['notes'] ?? ''));

    $notifyCare = array_key_exists('notifyCustomerCare', $body) ? ($body['notifyCustomerCare'] !== false) : true;
    $notifyCustomer = !empty($body['notifyCustomer']);
    $customerConsent = !empty($body['customerConsent']);

    if ($notifyCustomer) {
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('A valid customer email is required when "Customer email" reminder is enabled.', 400);
        }
        if (!$customerConsent) {
            Response::error('Customer agreement checkbox is required to send reminders to customer email.', 400);
        }
    }

    try {
        $pdo = Database::getConnection();

        $duplicateWarning = null;
        if ($policyNumber !== '') {
            $dupStmt = $pdo->prepare("
                SELECT id FROM insurance_records
                WHERE LOWER(TRIM(full_name)) = LOWER(?)
                  AND LOWER(TRIM(policy_number)) = LOWER(?)
                  AND status != 'expired'
                LIMIT 1
            ");
            $dupStmt->execute([$fullName, $policyNumber]);
            if ($dupStmt->fetch()) {
                $duplicateWarning = "Note: An existing record for \"{$fullName}\" with policy number \"{$policyNumber}\" was found.";
            }
        }

        $reminders = normalizeInsuranceReminders($body['reminders'] ?? null);
        $hasExtraCol = ensureInsuranceExtendedSchema($pdo);
        $details = isset($body['details']) && is_array($body['details']) ? $body['details'] : [];

        if ($hasExtraCol) {
            $insertStmt = $pdo->prepare("
                INSERT INTO insurance_records (
                    type, full_name, email, phone, policy_number, insurer, vehicle_number,
                    issue_date, expiry_date, reminders, notify_customer_care, notify_customer,
                    customer_consent, notes, extra_details, documents, status, reminders_sent, log, created_by,
                    created_at, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, '[]', 'active', '[]', '[]', ?,
                    NOW(), NOW()
                )
            ");

            $insertStmt->execute([
                $type,
                $fullName,
                strtolower($email),
                $phone,
                $policyNumber,
                $insurer,
                $vehicleNumber,
                $issueDate,
                $expiryDate,
                json_encode($reminders, JSON_UNESCAPED_SLASHES),
                $notifyCare ? 1 : 0,
                $notifyCustomer ? 1 : 0,
                $customerConsent ? 1 : 0,
                $notes,
                json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $auth['agentId'] ?? 'admin',
            ]);
        } else {
            $insertStmt = $pdo->prepare("
                INSERT INTO insurance_records (
                    type, full_name, email, phone, policy_number, insurer, vehicle_number,
                    issue_date, expiry_date, reminders, notify_customer_care, notify_customer,
                    customer_consent, notes, documents, status, reminders_sent, log, created_by,
                    created_at, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, '[]', 'active', '[]', '[]', ?,
                    NOW(), NOW()
                )
            ");

            $insertStmt->execute([
                $type,
                $fullName,
                strtolower($email),
                $phone,
                $policyNumber,
                $insurer,
                $vehicleNumber,
                $issueDate,
                $expiryDate,
                json_encode($reminders, JSON_UNESCAPED_SLASHES),
                $notifyCare ? 1 : 0,
                $notifyCustomer ? 1 : 0,
                $customerConsent ? 1 : 0,
                $notes,
                $auth['agentId'] ?? 'admin',
            ]);
        }

        $newId = (int)$pdo->lastInsertId();
        $fetchStmt = $pdo->prepare('SELECT * FROM insurance_records WHERE id = ?');
        $fetchStmt->execute([$newId]);
        $created = ReminderService::formatRecord($fetchStmt->fetch());

        AuditService::log('create', 'insurance_record', $newId, $auth['agentId'] ?? 'admin');

        Response::json([
            'success' => true,
            'record'  => $created,
            'warning' => $duplicateWarning,
        ], 201);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to create insurance record', 500);
    }
});

// ── PUT /api/insurance/:id — Update record ────────────────────────────────────
$router->put('/api/insurance/:id', function ($params) use ($router) {
    $auth = Auth::requireAdmin();
    $id = (int)$params['id'];
    $body = $router->getJsonBody();

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();

        if (!$existing) {
            Response::error('Insurance record not found', 404);
        }

        $type = isset($body['type']) && in_array(strtolower(trim((string)$body['type'])), ['vehicle', 'health', 'other'], true)
            ? strtolower(trim((string)$body['type']))
            : $existing['type'];

        $fullName = isset($body['fullName']) && trim((string)$body['fullName']) !== ''
            ? trim((string)$body['fullName'])
            : $existing['full_name'];

        $email = array_key_exists('email', $body) ? strtolower(trim((string)$body['email'])) : $existing['email'];
        $phone = array_key_exists('phone', $body) ? trim((string)$body['phone']) : $existing['phone'];
        $policyNumber = array_key_exists('policyNumber', $body) ? trim((string)$body['policyNumber']) : $existing['policy_number'];
        $insurer = array_key_exists('insurer', $body) ? trim((string)$body['insurer']) : $existing['insurer'];
        $vehicleNumber = array_key_exists('vehicleNumber', $body)
            ? ($type === 'vehicle' ? strtoupper(trim((string)$body['vehicleNumber'])) : '')
            : ($type === 'vehicle' ? $existing['vehicle_number'] : '');
        $notes = array_key_exists('notes', $body) ? trim((string)$body['notes']) : ($existing['notes'] ?? '');

        $status = isset($body['status']) && in_array($body['status'], ['active', 'renewed', 'expired'], true)
            ? $body['status']
            : $existing['status'];

        $issueDate = isset($body['issueDate']) && isValidYmdDate(trim((string)$body['issueDate']))
            ? trim((string)$body['issueDate'])
            : $existing['issue_date'];

        $expiryDate = isset($body['expiryDate']) && isValidYmdDate(trim((string)$body['expiryDate']))
            ? trim((string)$body['expiryDate'])
            : $existing['expiry_date'];

        if ($expiryDate <= $issueDate) {
            Response::error('Expiry date must be after the issue date.', 400);
        }

        $notifyCare = array_key_exists('notifyCustomerCare', $body)
            ? (bool)$body['notifyCustomerCare']
            : (bool)$existing['notify_customer_care'];
        $notifyCustomer = array_key_exists('notifyCustomer', $body)
            ? (bool)$body['notifyCustomer']
            : (bool)$existing['notify_customer'];
        $customerConsent = array_key_exists('customerConsent', $body)
            ? (bool)$body['customerConsent']
            : (bool)$existing['customer_consent'];

        if ($notifyCustomer) {
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Response::error('A valid customer email is required when customer email notification is on.', 400);
            }
            if (!$customerConsent) {
                Response::error('Customer agreement checkbox is required to send reminders to customer email.', 400);
            }
        }

        $reminders = isset($body['reminders']) && is_array($body['reminders'])
            ? normalizeInsuranceReminders($body['reminders'])
            : (json_decode($existing['reminders'] ?? '[]', true) ?: []);

        $hasExtraCol = ensureInsuranceExtendedSchema($pdo);
        $existingDetails = json_decode($existing['extra_details'] ?? '[]', true);
        if (!is_array($existingDetails)) $existingDetails = [];
        $details = isset($body['details']) && is_array($body['details'])
            ? array_merge($existingDetails, $body['details'])
            : $existingDetails;

        if ($hasExtraCol) {
            $updateStmt = $pdo->prepare("
                UPDATE insurance_records
                SET type = ?, full_name = ?, email = ?, phone = ?, policy_number = ?, insurer = ?,
                    vehicle_number = ?, issue_date = ?, expiry_date = ?, reminders = ?,
                    notify_customer_care = ?, notify_customer = ?, customer_consent = ?,
                    notes = ?, extra_details = ?, status = ?, updated_at = NOW()
                WHERE id = ?
            ");

            $updateStmt->execute([
                $type,
                $fullName,
                $email,
                $phone,
                $policyNumber,
                $insurer,
                $vehicleNumber,
                $issueDate,
                $expiryDate,
                json_encode($reminders, JSON_UNESCAPED_SLASHES),
                $notifyCare ? 1 : 0,
                $notifyCustomer ? 1 : 0,
                $customerConsent ? 1 : 0,
                $notes,
                json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $status,
                $id,
            ]);
        } else {
            $updateStmt = $pdo->prepare("
                UPDATE insurance_records
                SET type = ?, full_name = ?, email = ?, phone = ?, policy_number = ?, insurer = ?,
                    vehicle_number = ?, issue_date = ?, expiry_date = ?, reminders = ?,
                    notify_customer_care = ?, notify_customer = ?, customer_consent = ?,
                    notes = ?, status = ?, updated_at = NOW()
                WHERE id = ?
            ");

            $updateStmt->execute([
                $type,
                $fullName,
                $email,
                $phone,
                $policyNumber,
                $insurer,
                $vehicleNumber,
                $issueDate,
                $expiryDate,
                json_encode($reminders, JSON_UNESCAPED_SLASHES),
                $notifyCare ? 1 : 0,
                $notifyCustomer ? 1 : 0,
                $customerConsent ? 1 : 0,
                $notes,
                $status,
                $id,
            ]);
        }

        $fetchStmt = $pdo->prepare('SELECT * FROM insurance_records WHERE id = ?');
        $fetchStmt->execute([$id]);
        $updated = ReminderService::formatRecord($fetchStmt->fetch());

        AuditService::log('edit', 'insurance_record', $id, $auth['agentId'] ?? 'admin');

        Response::json([
            'success' => true,
            'record'  => $updated,
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to update insurance record', 500);
    }
});

// ── DELETE /api/insurance/:id — Delete record & uploaded documents ────────────
$router->delete('/api/insurance/:id', function ($params) {
    $auth = Auth::requireAdmin();
    $id = (int)$params['id'];

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, documents FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();

        if (!$existing) {
            Response::error('Insurance record not found', 404);
        }

        $docs = json_decode($existing['documents'] ?? '[]', true) ?: [];
        $uploadsDir = getInsuranceUploadsDir();
        foreach ($docs as $doc) {
            if (!empty($doc['storedName'])) {
                $path = $uploadsDir . '/' . basename((string)$doc['storedName']);
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }

        $delStmt = $pdo->prepare('DELETE FROM insurance_records WHERE id = ?');
        $delStmt->execute([$id]);

        AuditService::log('delete', 'insurance_record', $id, $auth['agentId'] ?? 'admin');

        Response::json([
            'success' => true,
            'message' => 'Record deleted successfully',
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to delete insurance record', 500);
    }
});

// ── POST /api/insurance/:id/documents — Upload policy documents ───────────────
$router->post('/api/insurance/:id/documents', function ($params) {
    Auth::requireAdmin();
    $id = (int)$params['id'];

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, documents FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Insurance record not found', 404);
        }

        if (empty($_FILES)) {
            Response::error('No files were uploaded.', 400);
        }

        // Flatten single or array $_FILES entries
        $uploadedFiles = [];
        foreach ($_FILES as $entry) {
            if (is_array($entry['name'])) {
                $count = count($entry['name']);
                for ($i = 0; $i < $count; $i++) {
                    if ($entry['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                    $uploadedFiles[] = [
                        'name'     => $entry['name'][$i],
                        'tmp_name' => $entry['tmp_name'][$i],
                        'error'    => $entry['error'][$i],
                        'size'     => $entry['size'][$i],
                        'type'     => $entry['type'][$i],
                    ];
                }
            } elseif ($entry['error'] !== UPLOAD_ERR_NO_FILE) {
                $uploadedFiles[] = $entry;
            }
        }

        if (empty($uploadedFiles)) {
            Response::error('No files were uploaded.', 400);
        }

        $docs = json_decode($row['documents'] ?? '[]', true) ?: [];
        if (count($docs) + count($uploadedFiles) > 10) {
            Response::error('Cannot upload. A record can have at most 10 documents (currently has ' . count($docs) . ').', 400);
        }

        $allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];
        $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
        $maxBytes = 10 * 1024 * 1024;
        $uploadsDir = getInsuranceUploadsDir();
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;

        $savedPaths = [];
        foreach ($uploadedFiles as $file) {
            if ((int)$file['error'] !== UPLOAD_ERR_OK) {
                foreach ($savedPaths as $p) @unlink($p);
                Response::error('File upload failed with error code ' . $file['error'], 400);
            }

            if ((int)$file['size'] > $maxBytes) {
                foreach ($savedPaths as $p) @unlink($p);
                Response::error('File exceeds 10 MB limit.', 400);
            }

            $origName = basename((string)$file['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            $detectedMime = $finfo ? finfo_file($finfo, $file['tmp_name']) : ($file['type'] ?? '');

            if (!in_array($ext, $allowedExts, true) || !in_array($detectedMime, $allowedMimes, true)) {
                foreach ($savedPaths as $p) @unlink($p);
                Response::error('Invalid file type. Only PDF, JPG, and PNG files are allowed.', 400);
            }

            $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
            $destPath = $uploadsDir . '/' . $storedName;

            if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                foreach ($savedPaths as $p) @unlink($p);
                Response::error('Failed to store uploaded file securely.', 500);
            }

            $savedPaths[] = $destPath;
            $docs[] = [
                '_id'          => bin2hex(random_bytes(12)),
                'originalName' => $origName,
                'storedName'   => $storedName,
                'mime'         => $detectedMime,
                'size'         => (int)$file['size'],
                'uploadedAt'   => Response::isoNow(),
            ];
        }

        if ($finfo) {
            finfo_close($finfo);
        }

        $updStmt = $pdo->prepare('UPDATE insurance_records SET documents = ?, updated_at = NOW() WHERE id = ?');
        $updStmt->execute([json_encode($docs, JSON_UNESCAPED_SLASHES), $id]);

        Response::json([
            'success'   => true,
            'message'   => count($uploadedFiles) . ' document(s) uploaded successfully',
            'documents' => $docs,
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to save documents', 500);
    }
});

// ── GET /api/insurance/:id/documents/:docId — Protected download ──────────────
$router->get('/api/insurance/:id/documents/:docId', function ($params) {
    $token = Auth::getTokenFromRequest() ?? ($_GET['token'] ?? null);
    if (!Auth::verifyAdminToken($token)) {
        Response::json([
            'error'        => 'Unauthorized: Admin authentication required to perform this action',
            'requiresAuth' => true,
        ], 401);
        exit;
    }

    $id = (int)$params['id'];
    $docId = (string)$params['docId'];

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT documents FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Insurance record not found', 404);
        }

        $docs = json_decode($row['documents'] ?? '[]', true) ?: [];
        $targetDoc = null;
        foreach ($docs as $doc) {
            if ((string)($doc['_id'] ?? '') === $docId) {
                $targetDoc = $doc;
                break;
            }
        }

        if (!$targetDoc) {
            Response::error('Document not found', 404);
        }

        $filePath = getInsuranceUploadsDir() . '/' . basename((string)$targetDoc['storedName']);
        if (!is_file($filePath)) {
            Response::error('File not found on storage disk', 404);
        }

        $safeName = str_replace(['"', "\r", "\n"], '', basename((string)($targetDoc['originalName'] ?? 'document')));
        header('Content-Type: ' . ($targetDoc['mime'] ?? 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . (string)filesize($filePath));
        header('X-Content-Type-Options: nosniff');
        readfile($filePath);
        exit;
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to download document', 500);
    }
});

// ── DELETE /api/insurance/:id/documents/:docId — Delete document ──────────────
$router->delete('/api/insurance/:id/documents/:docId', function ($params) {
    Auth::requireAdmin();
    $id = (int)$params['id'];
    $docId = (string)$params['docId'];

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT documents FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Insurance record not found', 404);
        }

        $docs = json_decode($row['documents'] ?? '[]', true) ?: [];
        $foundIndex = null;
        foreach ($docs as $idx => $doc) {
            if ((string)($doc['_id'] ?? '') === $docId) {
                $foundIndex = $idx;
                break;
            }
        }

        if ($foundIndex === null) {
            Response::error('Document not found', 404);
        }

        $removed = $docs[$foundIndex];
        array_splice($docs, $foundIndex, 1);

        if (!empty($removed['storedName'])) {
            $path = getInsuranceUploadsDir() . '/' . basename((string)$removed['storedName']);
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $updStmt = $pdo->prepare('UPDATE insurance_records SET documents = ?, updated_at = NOW() WHERE id = ?');
        $updStmt->execute([json_encode(array_values($docs), JSON_UNESCAPED_SLASHES), $id]);

        Response::json([
            'success'   => true,
            'message'   => 'Document removed successfully',
            'documents' => array_values($docs),
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to delete document', 500);
    }
});

// ── POST /api/insurance/:id/send-reminder-now — Manual immediate dispatch ─────
$router->post('/api/insurance/:id/send-reminder-now', function ($params) {
    $auth = Auth::requireAdmin();
    $id = (int)$params['id'];

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Insurance record not found', 404);
        }

        $record = ReminderService::formatRecord($row);
        $sendResult = ReminderService::sendReminderForRecord($record);
        $daysLeft = ReminderService::calculateDaysLeft($record['expiryDate']);

        $log = is_array($record['log']) ? $record['log'] : [];
        $log[] = [
            'at'       => Response::isoNow(),
            'daysLeft' => $daysLeft,
            'results'  => [
                'action'       => 'manual_send_now',
                'careSent'     => $sendResult['careSent'],
                'customerSent' => $sendResult['customerSent'],
                'details'      => $sendResult['details'],
            ],
        ];

        $updStmt = $pdo->prepare('UPDATE insurance_records SET log = ?, updated_at = NOW() WHERE id = ?');
        $updStmt->execute([json_encode($log, JSON_UNESCAPED_SLASHES), $id]);

        AuditService::log('send-now', 'insurance_record', $id, $auth['agentId'] ?? 'admin');

        Response::json([
            'success'      => $sendResult['success'],
            'careSent'     => $sendResult['careSent'],
            'customerSent' => $sendResult['customerSent'],
            'details'      => $sendResult['details'],
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to send reminder', 500);
    }
});

// ── POST /api/insurance/:id/renew — Renew policy & reset remindersSent ────────
$router->post('/api/insurance/:id/renew', function ($params) use ($router) {
    $auth = Auth::requireAdmin();
    $id = (int)$params['id'];
    $body = $router->getJsonBody();

    $newExpiryDate = trim((string)($body['newExpiryDate'] ?? ''));
    $newIssueDate = trim((string)($body['newIssueDate'] ?? ''));

    if (!isValidYmdDate($newExpiryDate)) {
        Response::error('Valid new expiry date (YYYY-MM-DD) is required.', 400);
    }

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM insurance_records WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Insurance record not found', 404);
        }

        $issueDate = isValidYmdDate($newIssueDate) ? $newIssueDate : $row['issue_date'];
        if ($newExpiryDate <= $issueDate) {
            Response::error('New expiry date must be after the issue date.', 400);
        }

        $log = json_decode($row['log'] ?? '[]', true) ?: [];
        $log[] = [
            'at'       => Response::isoNow(),
            'daysLeft' => ReminderService::calculateDaysLeft($newExpiryDate),
            'results'  => [
                'action'        => 'renewed',
                'newExpiryDate' => $newExpiryDate,
                'newIssueDate'  => $issueDate,
            ],
        ];

        $updStmt = $pdo->prepare("
            UPDATE insurance_records
            SET issue_date = ?, expiry_date = ?, status = 'active', reminders_sent = '[]', log = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $updStmt->execute([
            $issueDate,
            $newExpiryDate,
            json_encode($log, JSON_UNESCAPED_SLASHES),
            $id,
        ]);

        $fetchStmt = $pdo->prepare('SELECT * FROM insurance_records WHERE id = ?');
        $fetchStmt->execute([$id]);
        $updated = ReminderService::formatRecord($fetchStmt->fetch());

        AuditService::log('renew', 'insurance_record', $id, $auth['agentId'] ?? 'admin');

        Response::json([
            'success' => true,
            'message' => 'Policy renewed successfully',
            'record'  => $updated,
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to renew insurance record', 500);
    }
});
