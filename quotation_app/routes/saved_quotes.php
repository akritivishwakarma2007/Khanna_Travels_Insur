<?php
/**
 * quotation_app/routes/saved_quotes.php
 * 24-Hour Saved Quote Drafts REST API.
 * Strict AES-256-GCM encryption at rest, 24h expiration, single extension guard.
 * Exact parity with Node.js server/routes/savedQuotes.js.
 */

function formatSavedQuoteListItem(array $row): array {
    $quoteData = json_decode($row['quote_data'] ?? '{}', true) ?: [];
    $customerData = json_decode($row['customer_data'] ?? '{}', true) ?: [];
    $hasPassportData = !empty($row['passport_encrypted']) || !empty($row['group_travellers_encrypted']);

    return [
        'id'              => (string)$row['id'],
        '_id'             => (string)$row['id'],
        'quoteId'         => $row['quote_id'],
        'agentId'         => $row['agent_id'],
        'status'          => $row['status'],
        'flowStep'        => $row['flow_step'],
        'extendedOnce'    => (bool)$row['extended_once'],
        'quote'           => $quoteData,
        'customer'        => $customerData,
        'hasPassportData' => $hasPassportData,
        'createdAt'       => Response::formatIso($row['created_at']),
        'expiresAt'       => Response::formatIso($row['expires_at']),
    ];
}

// ── GET /api/quotes/saved and /api/saved — list active saved quote drafts ─────
$listHandler = function () {
    $agentInfo = Auth::extractAgent(false);
    $isAdmin = $agentInfo['isAdmin'];
    $agentId = $agentInfo['agentId'];
    $search = trim($_GET['search'] ?? '');

    try {
        $pdo = Database::getConnection();

        $sql = "SELECT * FROM saved_quotes WHERE expires_at > UTC_TIMESTAMP()";
        $params = [];

        if (!$isAdmin) {
            $sql .= " AND agent_id = ?";
            $params[] = $agentId;
        }

        if ($search !== '') {
            $sql .= " AND (
                quote_id LIKE ? OR 
                JSON_UNQUOTE(JSON_EXTRACT(customer_data, '$.name')) LIKE ? OR 
                JSON_UNQUOTE(JSON_EXTRACT(customer_data, '$.mobile')) LIKE ? OR 
                JSON_UNQUOTE(JSON_EXTRACT(customer_data, '$.email')) LIKE ?
            )";
            $wild = "%{$search}%";
            $params[] = $wild;
            $params[] = $wild;
            $params[] = $wild;
            $params[] = $wild;
        }

        $sql .= " ORDER BY created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $items = array_map('formatSavedQuoteListItem', $rows);

        Response::json([
            'success'     => true,
            'count'       => count($items),
            'savedQuotes' => $items,
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->get('/api/quotes/saved', $listHandler);
$router->get('/api/saved', $listHandler);

// ── POST /api/quotes/saved — save a 24-hour quote draft ───────────────────────
$router->post('/api/quotes/saved', function () use ($router) {
    $agentInfo = Auth::extractAgent(false);
    $agentId = $agentInfo['agentId'];
    $body = $router->getJsonBody();

    $quote = is_array($body['quote'] ?? null) ? $body['quote'] : [];
    $customer = is_array($body['customer'] ?? null) ? $body['customer'] : [];
    $passport = $body['passport'] ?? null;
    $groupTravellers = $body['groupTravellers'] ?? null;
    $flowStep = trim($body['flowStep'] ?? 'quotes');

    // Use input quoteId if supplied, or generate a fresh SQ-YYYYMMDD-XXXX
    $inputQuoteId = trim((string)($body['quoteId'] ?? ($quote['quoteId'] ?? '')));
    if ($inputQuoteId !== '') {
        $quoteId = $inputQuoteId;
    } else {
        $dateKey = gmdate('Ymd');
        $randomHex = strtoupper(bin2hex(random_bytes(2)));
        $quoteId = "SQ-{$dateKey}-{$randomHex}";
    }

    try {
        $pdo = Database::getConnection();

        $expiresAt = gmdate('Y-m-d H:i:s', time() + (24 * 3600));

        // Encrypt sensitive PII with AES-256-GCM (Zero disk persistence)
        $passportEncrypted = !empty($passport) ? Crypto::encryptJson($passport) : null;
        $groupTravellersEncrypted = !empty($groupTravellers) ? Crypto::encryptJson($groupTravellers) : null;

        $quoteJson = json_encode($quote, JSON_UNESCAPED_SLASHES);
        $customerJson = json_encode($customer, JSON_UNESCAPED_SLASHES);

        // Atomic Upsert by quote_id: prevents duplicate key errors on auto-saves
        $stmt = $pdo->prepare("
            INSERT INTO saved_quotes (
                quote_id, agent_id, status, flow_step, extended_once,
                quote_data, customer_data, passport_encrypted, group_travellers_encrypted,
                created_at, expires_at
            ) VALUES (?, ?, 'saved', ?, 0, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)
            ON DUPLICATE KEY UPDATE
                flow_step = VALUES(flow_step),
                quote_data = VALUES(quote_data),
                customer_data = VALUES(customer_data),
                passport_encrypted = IF(VALUES(passport_encrypted) IS NOT NULL, VALUES(passport_encrypted), passport_encrypted),
                group_travellers_encrypted = IF(VALUES(group_travellers_encrypted) IS NOT NULL, VALUES(group_travellers_encrypted), group_travellers_encrypted),
                expires_at = VALUES(expires_at)
        ");
        $stmt->execute([
            $quoteId, $agentId, $flowStep,
            $quoteJson, $customerJson, $passportEncrypted, $groupTravellersEncrypted,
            $expiresAt
        ]);

        $newId = (int)$pdo->lastInsertId();
        if ($newId === 0) {
            $fetchId = $pdo->prepare("SELECT id FROM saved_quotes WHERE quote_id = ?");
            $fetchId->execute([$quoteId]);
            $newId = (int)$fetchId->fetchColumn();
        }

        AuditService::log('save', 'saved_quote', $quoteId, $agentId);

        Response::json([
            'success'    => true,
            'message'    => 'Quote saved for 24 hours',
            'quoteId'    => $quoteId,
            'expiresAt'  => Response::formatIso($expiresAt),
            'savedQuote' => [
                'id'        => (string)$newId,
                '_id'       => (string)$newId,
                'quoteId'   => $quoteId,
                'status'    => 'saved',
                'expiresAt' => Response::formatIso($expiresAt),
            ],
        ], 201);
    } catch (Throwable $e) {
        error_log("[saved_quotes] Error saving draft: " . $e->getMessage());
        Response::error($e->getMessage(), 500);
    }
});

// ── GET /api/quotes/saved/:id/resume — resume quote draft with rate re-check ───
$router->get('/api/quotes/saved/:id/resume', function ($params) {
    $agentInfo = Auth::extractAgent(false);
    $isAdmin = $agentInfo['isAdmin'];
    $agentId = $agentInfo['agentId'];
    $idOrQuoteId = trim($params['id']);

    try {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT * FROM saved_quotes 
            WHERE (quote_id = ? OR id = ?) AND expires_at > UTC_TIMESTAMP()
        ");
        $stmt->execute([$idOrQuoteId, is_numeric($idOrQuoteId) ? (int)$idOrQuoteId : 0]);
        $record = $stmt->fetch();

        if (!$record) {
            Response::error('Saved quote not found or has expired. Please create a new quote.', 404);
        }

        if (!$isAdmin && $record['agent_id'] !== $agentId) {
            Response::error('Unauthorized to resume this quote', 403);
        }

        $quote = json_decode($record['quote_data'] ?? '{}', true) ?: [];
        $customer = json_decode($record['customer_data'] ?? '{}', true) ?: [];

        // Decrypt passport data
        $decryptedPassport = !empty($record['passport_encrypted']) ? Crypto::decryptJson($record['passport_encrypted']) : null;
        $decryptedGroupTravellers = !empty($record['group_travellers_encrypted']) ? Crypto::decryptJson($record['group_travellers_encrypted']) : null;

        // 1. Check travel date (skip past-date block for group_review / individual_review passport drafts)
        $flowStepVal = $record['flow_step'] ?: 'quotes';
        $isPassportReviewDraft = in_array($flowStepVal, ['group_review', 'individual_review'], true);
        $travelDatePassed = false;
        $travelStart = $quote['travelStart'] ?? null;
        if ($travelStart && !$isPassportReviewDraft) {
            $startDate = strtotime($travelStart);
            if ($startDate && $startDate < strtotime(date('Y-m-d'))) {
                $travelDatePassed = true;
            }
        }

        if ($travelDatePassed) {
            Response::json([
                'success'    => true,
                'code'       => 'TRAVEL_DATE_PASSED',
                'savedQuote' => [
                    'id'               => (string)$record['id'],
                    '_id'              => (string)$record['id'],
                    'quoteId'          => $record['quote_id'],
                    'travelDatePassed' => true,
                    'message'          => 'Travel start date has already passed.',
                ],
            ]);
            return;
        }

        // 2. Dynamic Rate Verification
        $savedPremium = (float)($quote['premium'] ?? 0);
        $latestPremium = $savedPremium;
        $premiumChanged = false;

        $insurer = $quote['insurer'] ?? '';
        $planName = $quote['plan'] ?? '';
        $coverage = (int)($quote['coverage'] ?? 0);
        $region = $quote['destination'] ?? 'Excluding';
        $dob = $customer['dob'] ?? null;
        $travelEnd = $quote['travelEnd'] ?? null;

        if (!$isPassportReviewDraft && $insurer && $planName && $coverage && $dob && $travelStart && $travelEnd) {
            try {
                $compResult = RateCalculator::compare([
                    'dob'           => $dob,
                    'departureDate' => $travelStart,
                    'returnDate'    => $travelEnd,
                    'region'        => $region,
                    'coverage'      => $coverage,
                ]);

                $tierPlans = $compResult['groupedResults'][$coverage] ?? [];
                foreach ($tierPlans as $tp) {
                    if (strcasecmp($tp['companyName'] ?? '', $insurer) === 0 && strcasecmp($tp['planName'] ?? '', $planName) === 0) {
                        $currentPrem = (float)$tp['premium'];
                        if ($currentPrem > 0 && $currentPrem !== $savedPremium) {
                            $latestPremium = $currentPrem;
                            $premiumChanged = true;
                        }
                        break;
                    }
                }
            } catch (Throwable) {}
        }

        AuditService::log('resume', 'saved_quote', $record['quote_id'], $agentId);

        Response::json([
            'success'    => true,
            'savedQuote' => [
                'id'              => (string)$record['id'],
                '_id'             => (string)$record['id'],
                'quoteId'         => $record['quote_id'],
                'flowStep'        => $record['flow_step'] ?: 'quotes',
                'quote'           => array_merge($quote, ['premium' => $latestPremium]),
                'customer'        => $customer,
                'passport'        => $decryptedPassport,
                'hasPassportData' => !empty($decryptedPassport) || !empty($decryptedGroupTravellers),
                'groupTravellers' => $decryptedGroupTravellers,
                'expiresAt'       => Response::formatIso($record['expires_at']),
                'premiumCheck'    => [
                    'premiumChanged' => $premiumChanged,
                    'savedPremium'   => $savedPremium,
                    'latestPremium'  => $latestPremium,
                    'message'        => $premiumChanged
                        ? "Premium changed from ₹" . number_format($savedPremium) . " to ₹" . number_format($latestPremium)
                        : "Premium unchanged",
                ],
            ],
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── DELETE /api/quotes/saved/:id — permanently delete draft ───────────────────
$router->delete('/api/quotes/saved/:id', function ($params) {
    $agentInfo = Auth::extractAgent(false);
    $isAdmin = $agentInfo['isAdmin'];
    $agentId = $agentInfo['agentId'];
    $idOrQuoteId = trim($params['id']);

    try {
        $pdo = Database::getConnection();

        $sql = "DELETE FROM saved_quotes WHERE (quote_id = ? OR id = ?)";
        $bindings = [$idOrQuoteId, is_numeric($idOrQuoteId) ? (int)$idOrQuoteId : 0];

        if (!$isAdmin) {
            $sql .= " AND agent_id = ?";
            $bindings[] = $agentId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);

        if ($stmt->rowCount() === 0) {
            Response::error('Saved quote not found or already deleted.', 404);
        }

        AuditService::log('delete', 'saved_quote', $idOrQuoteId, $agentId);

        Response::json([
            'success' => true,
            'message' => 'Saved quote permanently deleted.',
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── POST /api/quotes/saved/:id/extend & PATCH — extend validity by 24h ─────────
$extendHandler = function ($params) {
    $allowExtension = ($GLOBALS['config']['security']['allow_saved_quote_extension'] ?? true) === true;
    if (!$allowExtension) {
        Response::error('Extension of saved quotes is disabled.', 403);
    }

    $agentInfo = Auth::extractAgent(false);
    $isAdmin = $agentInfo['isAdmin'];
    $agentId = $agentInfo['agentId'];
    $idOrQuoteId = trim($params['id']);

    try {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT * FROM saved_quotes 
            WHERE (quote_id = ? OR id = ?) AND expires_at > UTC_TIMESTAMP()
        ");
        $stmt->execute([$idOrQuoteId, is_numeric($idOrQuoteId) ? (int)$idOrQuoteId : 0]);
        $record = $stmt->fetch();

        if (!$record) {
            Response::error('Saved quote not found or already expired.', 404);
        }

        if (!$isAdmin && $record['agent_id'] !== $agentId) {
            Response::error('Unauthorized to extend this quote', 403);
        }

        if (!empty($record['extended_once'])) {
            Response::error('This quote has already been extended once.', 400);
        }

        $newExpiresAt = gmdate('Y-m-d H:i:s', strtotime($record['expires_at']) + (24 * 3600));

        $upd = $pdo->prepare("
            UPDATE saved_quotes 
            SET expires_at = ?, extended_once = 1 
            WHERE id = ?
        ");
        $upd->execute([$newExpiresAt, $record['id']]);

        AuditService::log('extend', 'saved_quote', $record['quote_id'], $agentId);

        Response::json([
            'success'   => true,
            'message'   => 'Quote extended by 24 hours.',
            'expiresAt' => Response::formatIso($newExpiresAt),
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->post('/api/quotes/saved/:id/extend', $extendHandler);
$router->patch('/api/quotes/saved/:id/extend', $extendHandler);
