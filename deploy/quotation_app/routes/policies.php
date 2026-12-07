<?php
/**
 * quotation_app/routes/policies.php
 * Policy Issuance, Long-Term Policy Records & Search REST API.
 * Encrypted PII at rest (AES-256-GCM) with blind indexing for passport searches.
 * Exact parity with Node.js server/routes/policies.js.
 */

function generatePolicyNumber(bool $isGroup = false): string {
    $dateKey = gmdate('Ymd');
    $rand = rand(100000, 999999);
    $prefix = $isGroup ? 'POL-GRP' : 'POL-IND';
    return "{$prefix}-{$dateKey}-{$rand}";
}

function formatPolicyListItem(array $row): array {
    return [
        '_id'              => (string)$row['id'],
        'id'               => (int)$row['id'],
        'policyNumber'     => $row['policy_number'],
        'issuedAt'         => Response::formatIso($row['issued_at']),
        'agentId'          => $row['agent_id'],
        'savedQuoteId'     => $row['saved_quote_id'] ?: null,
        'quoteDetails'     => json_decode($row['quote_details'] ?? '{}', true) ?: [],
        'travellerSummary' => json_decode($row['traveller_summary'] ?? '{}', true) ?: [],
        'contact'          => json_decode($row['contact'] ?? '{}', true) ?: [],
        'address'          => json_decode($row['address'] ?? '{}', true) ?: [],
        'documentUrl'      => $row['document_url'] ?: null,
        'createdAt'        => Response::formatIso($row['created_at']),
        'updatedAt'        => Response::formatIso($row['updated_at']),
    ];
}

function formatPolicyDetail(array $row): array {
    $item = formatPolicyListItem($row);
    $item['proposer'] = !empty($row['proposer']) ? json_decode($row['proposer'], true) : null;
    $item['nominee'] = !empty($row['nominee']) ? json_decode($row['nominee'], true) : null;
    $item['entryMethod'] = $row['entry_method'] ?? 'ocr';
    $item['overrides'] = !empty($row['overrides']) ? json_decode($row['overrides'], true) : [];

    // Decrypt sensitive traveller PII
    $travellers = !empty($row['travellers_encrypted']) ? Crypto::decryptJson($row['travellers_encrypted']) : [];
    $item['travellers'] = is_array($travellers) ? $travellers : [];

    return $item;
}

function maskPassportNumber(?string $passport): string {
    $p = trim($passport ?? '');
    $len = strlen($p);
    if ($len === 0) return '—';
    if ($len <= 4) return str_repeat('*', $len);
    return substr($p, 0, 2) . str_repeat('*', $len - 4) . substr($p, -2);
}

function sanitizeCsvCell(string $val): string {
    $firstChar = $val[0] ?? '';
    if (in_array($firstChar, ['=', '+', '-', '@'], true)) {
        return "'" . $val;
    }
    return $val;
}

// ── GET /api/policies and /api/policy — search & list issued policies (D1) ─────────
$listPoliciesHandler = function () {
    $agentInfo = Auth::extractAgent(false);
    $isAdmin = $agentInfo['isAdmin'];
    $agentId = $agentInfo['agentId'];

    $paramsToCheck = ['page', 'limit', 'sort', 'order', 'insurer', 'from', 'to', 'search'];
    $isPaginatedQuery = false;
    foreach ($paramsToCheck as $p) {
        if (isset($_GET[$p]) && trim((string)$_GET[$p]) !== '') {
            $isPaginatedQuery = true;
            break;
        }
    }

    try {
        $pdo = Database::getConnection();

        $where = ["1=1"];
        $params = [];

        if (!$isAdmin) {
            $where[] = "agent_id = ?";
            $params[] = $agentId;
        }

        $query = trim($_GET['search'] ?? '');
        if ($query !== '') {
            $wild = "%{$query}%";
            $blindIndex = Crypto::hmacBlindIndex($query);
            $where[] = "(
                policy_number LIKE ? OR
                primary_name LIKE ? OR
                primary_passport LIKE ? OR
                passport_blind_index = ? OR
                mobile_search LIKE ?
            )";
            $params[] = $wild;
            $params[] = $wild;
            $params[] = $wild;
            $params[] = $blindIndex;
            $params[] = $wild;
        }

        $insurer = trim($_GET['insurer'] ?? '');
        if ($insurer !== '') {
            $where[] = "(JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.insurer')) LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.plan')) LIKE ?)";
            $params[] = "%{$insurer}%";
            $params[] = "%{$insurer}%";
        }

        $from = trim($_GET['from'] ?? '');
        if ($from !== '') {
            $where[] = "issued_at >= ?";
            $params[] = strlen($from) === 10 ? "{$from} 00:00:00" : $from;
        }

        $to = trim($_GET['to'] ?? '');
        if ($to !== '') {
            $where[] = "issued_at <= ?";
            $params[] = strlen($to) === 10 ? "{$to} 23:59:59" : $to;
        }

        $whereClause = implode(" AND ", $where);

        // Sorting whitelist (D1)
        $sortWhitelist = [
            'issued_at'     => 'issued_at',
            'policy_number' => 'policy_number',
            'primary_name'  => 'primary_name',
            'created_at'    => 'created_at',
            'premium'       => 'CAST(JSON_UNQUOTE(JSON_EXTRACT(quote_details, "$.premium")) AS DECIMAL(10,2))'
        ];
        $sortReq = trim($_GET['sort'] ?? 'issued_at');
        $sortCol = $sortWhitelist[$sortReq] ?? 'issued_at';
        $order = strtoupper(trim($_GET['order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

        if (!$isPaginatedQuery) {
            // Unpaginated plain array backward-compatible response
            $sql = "SELECT * FROM policies WHERE {$whereClause} ORDER BY {$sortCol} {$order}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            $results = array_map('formatPolicyListItem', $rows);
            Response::json($results);
            return;
        }

        // Paginated response { items, total, page, limit }
        $countSql = "SELECT COUNT(*) FROM policies WHERE {$whereClause}";
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $sql = "SELECT * FROM policies WHERE {$whereClause} ORDER BY {$sortCol} {$order} LIMIT {$limit} OFFSET {$offset}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $results = array_map('formatPolicyListItem', $rows);
        Response::json([
            'items' => $results,
            'total' => $total,
            'page'  => $page,
            'limit' => $limit,
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->get('/api/policies', $listPoliciesHandler);
$router->get('/api/policy', $listPoliciesHandler);

// ── GET /api/policies/export and /api/policy/export — admin CSV export (D3) ─
$exportPoliciesHandler = function () {
    $agentInfo = Auth::extractAgent(false);
    if (!$agentInfo['isAdmin']) {
        Response::error('Admin privileges required to export policies', 403);
    }

    try {
        $pdo = Database::getConnection();

        $where = ["1=1"];
        $params = [];

        $query = trim($_GET['search'] ?? '');
        if ($query !== '') {
            $wild = "%{$query}%";
            $blindIndex = Crypto::hmacBlindIndex($query);
            $where[] = "(
                policy_number LIKE ? OR
                primary_name LIKE ? OR
                primary_passport LIKE ? OR
                passport_blind_index = ? OR
                mobile_search LIKE ?
            )";
            $params[] = $wild;
            $params[] = $wild;
            $params[] = $wild;
            $params[] = $blindIndex;
            $params[] = $wild;
        }

        $insurer = trim($_GET['insurer'] ?? '');
        if ($insurer !== '') {
            $where[] = "(JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.insurer')) LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.plan')) LIKE ?)";
            $params[] = "%{$insurer}%";
            $params[] = "%{$insurer}%";
        }

        $from = trim($_GET['from'] ?? '');
        if ($from !== '') {
            $where[] = "issued_at >= ?";
            $params[] = strlen($from) === 10 ? "{$from} 00:00:00" : $from;
        }

        $to = trim($_GET['to'] ?? '');
        if ($to !== '') {
            $where[] = "issued_at <= ?";
            $params[] = strlen($to) === 10 ? "{$to} 23:59:59" : $to;
        }

        $whereClause = implode(" AND ", $where);
        $stmt = $pdo->prepare("SELECT * FROM policies WHERE {$whereClause} ORDER BY issued_at DESC");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        // Output CSV with UTF-8 BOM
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="policies_export_' . gmdate('Ymd_His') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        // UTF-8 BOM so Excel opens it with proper encoding
        fwrite($out, "\xEF\xBB\xBF");

        // CSV Header
        fputcsv($out, [
            'Policy Number',
            'Issued At (UTC)',
            'Insurer',
            'Plan',
            'Traveller Name',
            'Passport (Masked)',
            'Destination',
            'Travel Start',
            'Travel End',
            'Premium (INR)',
            'Contact Email',
            'Contact Phone'
        ]);

        foreach ($rows as $row) {
            $qd = json_decode($row['quote_details'] ?? '{}', true) ?: [];
            $ts = json_decode($row['traveller_summary'] ?? '{}', true) ?: [];
            $ct = json_decode($row['contact'] ?? '{}', true) ?: [];

            $rawPassport = $ts['passportNumber'] ?? ($row['primary_passport'] ?? '');
            $maskedPass = maskPassportNumber($rawPassport);

            $line = [
                sanitizeCsvCell($row['policy_number']),
                sanitizeCsvCell($row['issued_at'] ?? ''),
                sanitizeCsvCell($qd['insurer'] ?? ''),
                sanitizeCsvCell($qd['plan'] ?? ''),
                sanitizeCsvCell($ts['primaryName'] ?? ($row['primary_name'] ?? '')),
                sanitizeCsvCell($maskedPass),
                sanitizeCsvCell($qd['destination'] ?? ''),
                sanitizeCsvCell($qd['travelStart'] ?? ''),
                sanitizeCsvCell($qd['travelEnd'] ?? ''),
                sanitizeCsvCell((string)($qd['premium'] ?? 0)),
                sanitizeCsvCell($ct['email'] ?? ''),
                sanitizeCsvCell($ct['mobile'] ?? ($row['mobile_search'] ?? ''))
            ];
            fputcsv($out, $line);
        }

        fclose($out);
        exit;
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->get('/api/policies/export', $exportPoliciesHandler);
$router->get('/api/policy/export', $exportPoliciesHandler);

// ── GET /api/policies/check-duplicate and /api/policy/check-duplicate (E1) ─
$checkDuplicateHandler = function () {
    Auth::extractAgent(false); // login required

    $passport = trim($_GET['passport'] ?? '');
    $start = trim($_GET['start'] ?? ($_GET['travelStart'] ?? ''));
    $end = trim($_GET['end'] ?? ($_GET['travelEnd'] ?? ''));

    if ($passport === '' || $start === '' || $end === '') {
        Response::json(['duplicate' => false, 'matches' => []]);
        return;
    }

    try {
        $pdo = Database::getConnection();
        $blindIndex = Crypto::hmacBlindIndex($passport);

        // Find existing policies with matching blind index or primary_passport
        $stmt = $pdo->prepare("SELECT policy_number, quote_details FROM policies WHERE passport_blind_index = ? OR primary_passport = ?");
        $stmt->execute([$blindIndex, $passport]);
        $rows = $stmt->fetchAll();

        $matches = [];
        foreach ($rows as $row) {
            $qd = json_decode($row['quote_details'] ?? '{}', true) ?: [];
            $pStart = trim($qd['travelStart'] ?? '');
            $pEnd = trim($qd['travelEnd'] ?? '');

            if ($pStart !== '' && $pEnd !== '') {
                // Check overlapping dates: policyStart <= reqEnd AND policyEnd >= reqStart
                if ($pStart <= $end && $pEnd >= $start) {
                    $matches[] = [
                        'policyNumber' => $row['policy_number'],
                        'travelStart'  => $pStart,
                        'travelEnd'    => $pEnd
                    ];
                }
            }
        }

        Response::json([
            'duplicate' => !empty($matches),
            'matches'   => $matches
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->get('/api/policies/check-duplicate', $checkDuplicateHandler);
$router->get('/api/policy/check-duplicate', $checkDuplicateHandler);

// ── GET /api/policies/:id and /api/policy/:id — full policy details with decrypted PII ─
$detailPolicyHandler = function ($params) {
    $agentInfo = Auth::extractAgent(false);
    $isAdmin = $agentInfo['isAdmin'];
    $agentId = $agentInfo['agentId'];
    $idOrNum = trim($params['id']);

    try {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("SELECT * FROM policies WHERE policy_number = ? OR id = ?");
        $stmt->execute([$idOrNum, is_numeric($idOrNum) ? (int)$idOrNum : 0]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Policy not found', 404);
        }

        if (!$isAdmin && $row['agent_id'] !== $agentId) {
            Response::error('Unauthorized to access this policy', 403);
        }

        AuditService::log('view', 'policy', $row['policy_number'], $agentId);

        Response::json(formatPolicyDetail($row));
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->get('/api/policies/:id', $detailPolicyHandler);
$router->get('/api/policy/:id', $detailPolicyHandler);

// ── POST /api/policies and /api/policy/issue — issue a permanent policy ───────
$issueHandler = function () use ($router) {
    $agentInfo = Auth::extractAgent(false);
    $agentId = $agentInfo['agentId'];
    $payload = $router->getJsonBody();

    $isGroup = !empty($payload['isGroup']) || str_contains($_SERVER['REQUEST_URI'] ?? '', 'group');
    $policyNumber = !empty($payload['policyNumber']) ? trim($payload['policyNumber']) : generatePolicyNumber($isGroup);

    // Build traveller list
    $travellers = [];
    if (!empty($payload['travellers']) && is_array($payload['travellers'])) {
        $travellers = $payload['travellers'];
    } elseif (!empty($payload['travellerName']) || !empty($payload['passportNumber'])) {
        $travellers[] = [
            'givenNames'     => $payload['givenNames'] ?? null,
            'surname'        => $payload['surname'] ?? null,
            'fullName'       => $payload['travellerName'] ?? null,
            'passportNumber' => $payload['passportNumber'] ?? null,
            'dob'            => $payload['dob'] ?? null,
            'sex'            => $payload['sex'] ?? null,
            'nationality'    => $payload['nationality'] ?? 'IND',
            'expiryDate'     => $payload['expiryDate'] ?? null,
            'dateOfIssue'    => $payload['dateOfIssue'] ?? null,
            'placeOfBirth'   => $payload['placeOfBirth'] ?? null,
            'placeOfIssue'   => $payload['placeOfIssue'] ?? null,
        ];
    }

    $firstTraveller = $travellers[0] ?? [];
    $primaryName = $firstTraveller['fullName']
        ?? trim(($firstTraveller['givenNames'] ?? '') . ' ' . ($firstTraveller['surname'] ?? ''))
        ?: ($payload['customerName'] ?? 'Traveller');

    $primaryPassport = $firstTraveller['passportNumber'] ?? ($payload['passportNumber'] ?? '');
    $passportBlindIndex = $primaryPassport ? Crypto::hmacBlindIndex($primaryPassport) : null;

    // Encrypt sensitive traveller details at rest (AES-256-GCM)
    $travellersEncrypted = Crypto::encryptJson($travellers);

    $documentUrl = $payload['documentUrl'] ?? "https://policies.khannatravels.com/docs/{$policyNumber}.pdf";

    $quoteDetails = [
        'quoteId'     => $payload['quoteId'] ?? ($payload['quoteReference'] ?? ''),
        'plan'        => $payload['planName'] ?? ($payload['plan'] ?? 'Travel Prime'),
        'insurer'     => $payload['companyName'] ?? ($payload['insurer'] ?? 'Insurer'),
        'premium'     => (float)($payload['premium'] ?? ($payload['totalPremium'] ?? 0)),
        'currency'    => $payload['currency'] ?? 'INR',
        'destination' => $payload['destination'] ?? 'Worldwide',
        'travelStart' => $payload['tripStart'] ?? ($payload['travelStart'] ?? ''),
        'travelEnd'   => $payload['tripEnd'] ?? ($payload['travelEnd'] ?? ''),
        'coverage'    => (int)($payload['coverage'] ?? 50000),
        'isGroup'     => $isGroup,
    ];

    $travellerSummary = [
        'primaryName'    => $primaryName,
        'passportNumber' => $primaryPassport,
        'count'          => count($travellers),
    ];

    $contact = $payload['contact'] ?? [
        'email'  => $payload['email'] ?? '',
        'mobile' => $payload['phone'] ?? ($payload['mobile'] ?? ''),
    ];

    $mobileSearch = trim($contact['mobile'] ?? '');

    $address = [
        'addressLine' => $payload['addressLine'] ?? '',
        'city'        => $payload['city'] ?? '',
        'state'       => $payload['state'] ?? '',
        'pinCode'     => $payload['pinCode'] ?? ($payload['pin'] ?? ''),
        'country'     => $payload['country'] ?? 'India',
    ];

    $proposer = $payload['proposer'] ?? null;
    $nominee = $payload['nominee'] ?? ['name' => '', 'relationship' => ''];
    $entryMethod = $payload['entryMethod'] ?? 'ocr';
    $overrides = $payload['overrides'] ?? [];
    $savedQuoteId = $payload['savedQuoteId'] ?? null;

    try {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            INSERT INTO policies (
                policy_number, agent_id, saved_quote_id, quote_details, traveller_summary,
                proposer, nominee, contact, address, document_url,
                entry_method, overrides, travellers_encrypted,
                primary_passport, passport_blind_index, primary_name, mobile_search,
                issued_at, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())
        ");
        $stmt->execute([
            $policyNumber,
            $agentId,
            $savedQuoteId,
            json_encode($quoteDetails, JSON_UNESCAPED_SLASHES),
            json_encode($travellerSummary, JSON_UNESCAPED_SLASHES),
            $proposer ? json_encode($proposer, JSON_UNESCAPED_SLASHES) : null,
            $nominee ? json_encode($nominee, JSON_UNESCAPED_SLASHES) : null,
            json_encode($contact, JSON_UNESCAPED_SLASHES),
            json_encode($address, JSON_UNESCAPED_SLASHES),
            $documentUrl,
            $entryMethod,
            !empty($overrides) ? json_encode($overrides, JSON_UNESCAPED_SLASHES) : null,
            $travellersEncrypted,
            $primaryPassport,
            $passportBlindIndex,
            $primaryName,
            $mobileSearch,
        ]);

        $newId = (int)$pdo->lastInsertId();

        // If originating from a saved quote draft, delete the draft
        if ($savedQuoteId) {
            $delQuote = $pdo->prepare("DELETE FROM saved_quotes WHERE quote_id = ?");
            $delQuote->execute([$savedQuoteId]);
        }

        AuditService::log('issue', 'policy', $policyNumber, $agentId);

        $fetchStmt = $pdo->prepare("SELECT * FROM policies WHERE id = ?");
        $fetchStmt->execute([$newId]);
        $row = $fetchStmt->fetch();

        Response::json([
            'success'      => true,
            'policyNumber' => $policyNumber,
            'policy'       => formatPolicyDetail($row),
            'message'      => 'Policy issued successfully',
        ], 201);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->post('/api/policies', $issueHandler);
$router->post('/api/policy', $issueHandler);
$router->post('/api/policy/issue', $issueHandler);
$router->post('/api/policy/issue/individual', $issueHandler);
$router->post('/api/policy/issue/group', $issueHandler);

// ── DELETE /api/policies/:id — delete a policy record ─────────────────────────
$deletePolicyHandler = function ($params) {
    $agentInfo = Auth::extractAgent(false);
    $isAdmin = $agentInfo['isAdmin'];
    $agentId = $agentInfo['agentId'];
    $idOrNum = trim($params['id']);

    try {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("SELECT id, policy_number, agent_id FROM policies WHERE policy_number = ? OR id = ?");
        $stmt->execute([$idOrNum, is_numeric($idOrNum) ? (int)$idOrNum : 0]);
        $policy = $stmt->fetch();

        if (!$policy) {
            Response::error('Policy not found', 404);
        }

        if (!$isAdmin && $policy['agent_id'] !== $agentId) {
            Response::error('Unauthorized to delete this policy', 403);
        }

        $delStmt = $pdo->prepare("DELETE FROM policies WHERE id = ?");
        $delStmt->execute([$policy['id']]);

        AuditService::log('delete', 'policy', $policy['policy_number'], $agentId);

        Response::json([
            'success' => true,
            'message' => 'Policy record removed.',
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->delete('/api/policies/:id', $deletePolicyHandler);
$router->delete('/api/policy/:id', $deletePolicyHandler);

// ── POST /api/policies/retention/purge — admin retention purge ─────────────────
$retentionPurgeHandler = function () {
    Auth::requireAdmin();

    $retentionYears = $GLOBALS['config']['security']['policy_retention_years'] ?? null;
    if ($retentionYears === null || (int)$retentionYears <= 0) {
        Response::json([
            'success'  => false,
            'disabled' => true,
            'purged'   => 0,
            'message'  => 'Policy purge is disabled: POLICY_RETENTION_YEARS is not configured.',
        ], 400);
        return;
    }

    try {
        $pdo = Database::getConnection();
        $years = (int)$retentionYears;

        $stmt = $pdo->prepare("
            DELETE FROM policies 
            WHERE issued_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? YEAR)
        ");
        $stmt->execute([$years]);
        $deletedCount = $stmt->rowCount();

        Response::json([
            'success'        => true,
            'disabled'       => false,
            'retentionYears' => $years,
            'purged'         => $deletedCount,
            'cutoffDate'     => gmdate('Y-m-d\TH:i:s.000\Z', strtotime("-{$years} years")),
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
};

$router->post('/api/policies/retention/purge', $retentionPurgeHandler);
$router->post('/api/policy/retention/purge', $retentionPurgeHandler);
