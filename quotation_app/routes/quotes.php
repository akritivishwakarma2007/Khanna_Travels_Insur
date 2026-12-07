<?php
/**
 * quotation_app/routes/quotes.php
 * Historical Quotes REST API.
 * Exact parity with Node.js server/routes/quotes.js.
 */

// Format quote row helper
function formatQuoteRow(array $row): array {
    $resultsSummary = !empty($row['results_summary']) ? json_decode($row['results_summary'], true) : [];
    $selectedPlan = !empty($row['selected_plan']) ? json_decode($row['selected_plan'], true) : null;
    $selectedPlans = !empty($row['selected_plans']) ? json_decode($row['selected_plans'], true) : [];

    return [
        '_id'               => (string)$row['id'],
        'id'                => (int)$row['id'],
        'quoteReference'    => $row['quote_reference'],
        'customerName'      => $row['customer_name'],
        'dob'               => $row['dob'],
        'age'               => (int)$row['age'],
        'departureCountry'  => $row['departure_country'],
        'arrivalCountry'    => $row['arrival_country'],
        'travellingCountry' => $row['travelling_country'],
        'departureDate'     => $row['departure_date'],
        'returnDate'        => $row['return_date'],
        'travelDays'        => (int)$row['travel_days'],
        'coverageRequested' => (int)$row['coverage_requested'],
        'region'            => $row['region'],
        'medicalOption'     => $row['medical_option'],
        'durationOption'    => $row['duration_option'],
        'status'            => $row['status'],
        'resultsSummary'    => $resultsSummary,
        'selectedPlan'      => $selectedPlan,
        'selectedPlans'     => $selectedPlans,
        'createdAt'         => Response::formatIso($row['created_at']),
        'updatedAt'         => Response::formatIso($row['updated_at']),
    ];
}

// GET /api/quotes — list recent quotes
$router->get('/api/quotes', function () {
    try {
        $limit = isset($_GET['limit']) ? max(1, min(200, (int)$_GET['limit'])) : 50;
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("SELECT * FROM quotes ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $results = array_map('formatQuoteRow', $rows);
        Response::json($results);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// GET /api/quotes/:ref — lookup by quoteReference or ID
$router->get('/api/quotes/:ref', function ($params) {
    try {
        $ref = trim($params['ref']);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("SELECT * FROM quotes WHERE quote_reference = ? OR id = ?");
        $stmt->execute([$ref, is_numeric($ref) ? (int)$ref : 0]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Quote not found', 404);
        }

        Response::json(formatQuoteRow($row));
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// POST /api/quotes — save quote request with auto-generated reference
$router->post('/api/quotes', function () use ($router) {
    $body = $router->getJsonBody();

    $dob = $body['dob'] ?? null;
    $departureDate = $body['departureDate'] ?? null;
    $returnDate = $body['returnDate'] ?? null;
    $region = $body['region'] ?? null;

    if (!$dob || !$departureDate || !$returnDate || !$region) {
        Response::error('Missing mandatory quote fields (dob, departureDate, returnDate, region)', 400);
    }

    try {
        $quoteReference = CounterService::nextQuoteReference();
        $pdo = Database::getConnection();

        $customerName = trim($body['customerName'] ?? 'Customer');
        $age = (int)($body['age'] ?? 0);
        $travelDays = (int)($body['travelDays'] ?? 0);
        $coverageRequested = (int)($body['coverageRequested'] ?? 50000);
        $departureCountry = trim($body['departureCountry'] ?? 'India');
        $arrivalCountry = trim($body['arrivalCountry'] ?? '');
        $travellingCountry = trim($body['travellingCountry'] ?? $arrivalCountry ?: 'Worldwide');
        $medicalOption = trim($body['medicalOption'] ?? 'all');
        $durationOption = trim($body['durationOption'] ?? 'all');
        $resultsSummary = !empty($body['resultsSummary']) ? json_encode($body['resultsSummary'], JSON_UNESCAPED_SLASHES) : null;
        $selectedPlan = !empty($body['selectedPlan']) ? json_encode($body['selectedPlan'], JSON_UNESCAPED_SLASHES) : null;
        $selectedPlans = !empty($body['selectedPlans']) ? json_encode($body['selectedPlans'], JSON_UNESCAPED_SLASHES) : null;

        $initialPlan = $body['selectedPlan'] ?? (is_array($body['selectedPlans'] ?? null) && !empty($body['selectedPlans']) ? $body['selectedPlans'][0] : null);
        $status = $initialPlan ? 'Selected' : 'Compared';

        $stmt = $pdo->prepare("
            INSERT INTO quotes (
                quote_reference, customer_name, dob, age,
                departure_country, arrival_country, travelling_country,
                departure_date, return_date, travel_days,
                coverage_requested, region, medical_option, duration_option,
                status, results_summary, selected_plan, selected_plans,
                created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        $stmt->execute([
            $quoteReference, $customerName, $dob, $age,
            $departureCountry, $arrivalCountry, $travellingCountry,
            $departureDate, $returnDate, $travelDays,
            $coverageRequested, $region, $medicalOption, $durationOption,
            $status, $resultsSummary, $selectedPlan, $selectedPlans,
        ]);

        $newId = (int)$pdo->lastInsertId();
        $fetchStmt = $pdo->prepare("SELECT * FROM quotes WHERE id = ?");
        $fetchStmt->execute([$newId]);
        $row = $fetchStmt->fetch();

        Response::json(formatQuoteRow($row), 201);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// PATCH /api/quotes/:ref/select — select plan for an existing quote
$router->patch('/api/quotes/:ref/select', function ($params) use ($router) {
    $ref = trim($params['ref']);
    $body = $router->getJsonBody();

    $selectedPlan = $body['selectedPlan'] ?? null;
    $selectedPlans = $body['selectedPlans'] ?? null;

    if (!$selectedPlan && (!is_array($selectedPlans) || empty($selectedPlans))) {
        if (is_array($selectedPlans) && empty($selectedPlans)) {
            // Deselection
            $selectedPlan = null;
        } else {
            Response::error('selectedPlan or selectedPlans array is required', 400);
        }
    }

    if (is_array($selectedPlans)) {
        $selectedPlan = !empty($selectedPlans) ? $selectedPlans[0] : null;
    } elseif ($selectedPlan) {
        $selectedPlans = [$selectedPlan];
    } else {
        $selectedPlans = [];
    }

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM quotes WHERE quote_reference = ? OR id = ?");
        $stmt->execute([$ref, is_numeric($ref) ? (int)$ref : 0]);
        $quote = $stmt->fetch();

        if (!$quote) {
            Response::error('Quote not found', 404);
        }

        $encodedPlan = $selectedPlan ? json_encode($selectedPlan, JSON_UNESCAPED_SLASHES) : null;
        $encodedPlans = !empty($selectedPlans) ? json_encode($selectedPlans, JSON_UNESCAPED_SLASHES) : null;
        $status = !empty($selectedPlans) ? 'Selected' : 'Compared';

        $upd = $pdo->prepare("UPDATE quotes SET selected_plan = ?, selected_plans = ?, status = ?, updated_at = NOW() WHERE id = ?");
        $upd->execute([$encodedPlan, $encodedPlans, $status, $quote['id']]);

        $stmt->execute([$ref, $quote['id']]);
        $updated = $stmt->fetch();

        Response::json(formatQuoteRow($updated));
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});
