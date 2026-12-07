<?php
/**
 * quotation_app/routes/rates.php
 * Insurance Rates CRUD, Matrix Grid, Bulk Edit & CSV Import/Export.
 * Exact parity with Node.js server/routes/rates.js.
 */

// Helper to check interval overlap
function isOverlap(int|float $a1, int|float $a2, int|float $b1, int|float $b2): bool {
    return max($a1, $b1) <= min($a2, $b2);
}

// ── GET /api/rates/template — standard CSV template download ──────────────────
$templateDownloadHandler = function () {
    $header = "coverage,region,ageFrom,ageTo,daysFrom,daysTo,premium,currency";
    $sampleRows = [
        "50000,Excluding,0,40,1,4,520,INR",
        "50000,Excluding,41,60,1,4,610,INR",
        "50000,Excluding,61,70,1,4,909,INR",
        "50000,Excluding,71,80,1,4,1609,INR",
        "50000,Excluding,81,85,1,4,1675,INR",
        "50000,Including,0,40,1,4,807,INR",
        "50000,Including,41,60,1,4,946,INR",
        "100000,Excluding,0,40,1,4,650,INR",
        "100000,Including,0,40,1,4,980,INR"
    ];
    $csvContent = $header . "\r\n" . implode("\r\n", $sampleRows) . "\r\n";

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="khanna_travels_rate_template.csv"');
    header('Access-Control-Expose-Headers: Content-Disposition');
    echo $csvContent;
    exit;
};

$router->get('/api/rates/template', $templateDownloadHandler);
$router->get('/api/companies/:id/plans/:pid/rates/template', $templateDownloadHandler);

// ── GET /api/companies/:id/plans/:pid/rates — query rates for a plan ──────────
$router->get('/api/companies/:id/plans/:pid/rates', function ($params) {
    try {
        $pdo = Database::getConnection();
        $company = CompanyService::findCompany($params['id']);
        if (!$company) Response::error('Company not found', 404);

        $plan = CompanyService::findPlan($company['id'], $params['pid']);
        if (!$plan) Response::error('Plan not found', 404);

        $sql = "SELECT * FROM rates WHERE plan_id = ?";
        $bindings = [$plan['id']];

        if (!empty($_GET['coverage'])) {
            $sql .= " AND coverage = ?";
            $bindings[] = (int)$_GET['coverage'];
        }

        if (!empty($_GET['region'])) {
            $sql .= " AND LOWER(region) = LOWER(?)";
            $bindings[] = trim($_GET['region']);
        }

        $sql .= " ORDER BY coverage ASC, region ASC, days_from ASC, age_from ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        $ratesRaw = $stmt->fetchAll();

        $results = [];
        foreach ($ratesRaw as $r) {
            $results[] = CompanyService::formatRate($r);
        }

        Response::json($results);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── GET /api/rates — global rate lookup ───────────────────────────────────────
$router->get('/api/rates', function () {
    try {
        $pdo = Database::getConnection();
        $planId = $_GET['planId'] ?? null;

        if (!$planId) {
            Response::json([]);
            return;
        }

        $stmt = $pdo->prepare("SELECT * FROM rates WHERE plan_id = ? ORDER BY coverage ASC, region ASC, days_from ASC, age_from ASC");
        $stmt->execute([(int)$planId]);
        $rows = $stmt->fetchAll();

        $results = [];
        foreach ($rows as $r) {
            $results[] = CompanyService::formatRate($r);
        }

        Response::json($results);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── POST /api/companies/:id/plans/:pid/rates/grid — save 2D matrix grid ──────
$router->post('/api/companies/:id/plans/:pid/rates/grid', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $coverage = (int)($body['coverage'] ?? 0);
    $region = trim($body['region'] ?? '');
    $ageBands = $body['ageBands'] ?? [];
    $daysSlabs = $body['daysSlabs'] ?? [];
    $matrix = $body['matrix'] ?? [];
    $currency = trim($body['currency'] ?? 'INR');

    if ($coverage <= 0) {
        Response::error("Invalid coverage amount. Must be a positive number.", 400);
    }
    if ($region === '') {
        Response::error('Region is required (e.g. "Excluding" or "Including")', 400);
    }
    if (!is_array($ageBands) || empty($ageBands)) {
        Response::error('At least one age band is required', 400);
    }
    if (!is_array($daysSlabs) || empty($daysSlabs)) {
        Response::error('At least one days slab is required', 400);
    }

    // 1. Check for overlapping Age Bands
    $ageWarnings = [];
    for ($i = 0; $i < count($ageBands); $i++) {
        $a = $ageBands[$i];
        if (!isset($a['from']) || !isset($a['to']) || (int)$a['from'] > (int)$a['to']) {
            Response::error("Invalid age band range at column " . ($i + 1) . ": {$a['from']}-{$a['to']}", 400);
        }
        for ($j = $i + 1; $j < count($ageBands); $j++) {
            $b = $ageBands[$j];
            if (isOverlap((int)$a['from'], (int)$a['to'], (int)$b['from'], (int)$b['to'])) {
                $ageWarnings[] = "Age band {$a['from']}-{$a['to']} overlaps with {$b['from']}-{$b['to']}";
            }
        }
    }

    // 2. Check for overlapping Days Slabs
    $dayWarnings = [];
    for ($i = 0; $i < count($daysSlabs); $i++) {
        $d = $daysSlabs[$i];
        if (!isset($d['from']) || !isset($d['to']) || (int)$d['from'] > (int)$d['to']) {
            Response::error("Invalid days slab range at row " . ($i + 1) . ": {$d['from']}-{$d['to']}", 400);
        }
        for ($j = $i + 1; $j < count($daysSlabs); $j++) {
            $e = $daysSlabs[$j];
            if (isOverlap((int)$d['from'], (int)$d['to'], (int)$e['from'], (int)$e['to'])) {
                $dayWarnings[] = "Days slab {$d['from']}-{$d['to']} overlaps with {$e['from']}-{$e['to']}";
            }
        }
    }

    if (!empty($ageWarnings) || !empty($dayWarnings)) {
        Response::json([
            'error'   => 'Overlap validation failed',
            'details' => array_merge($ageWarnings, $dayWarnings),
        ], 400);
        exit;
    }

    // 3. Gap warnings
    $gapWarnings = [];
    $sortedAges = $ageBands;
    usort($sortedAges, fn($a, $b) => (int)$a['from'] <=> (int)$b['from']);
    for ($i = 0; $i < count($sortedAges) - 1; $i++) {
        $curTo = (int)$sortedAges[$i]['to'];
        $nextFrom = (int)$sortedAges[$i + 1]['from'];
        if ($curTo + 1 < $nextFrom) {
            $gapWarnings[] = "Age gap detected between {$curTo} and {$nextFrom} (ages " . ($curTo + 1) . " to " . ($nextFrom - 1) . " unpriced)";
        }
    }

    $sortedDays = $daysSlabs;
    usort($sortedDays, fn($a, $b) => (int)$a['from'] <=> (int)$b['from']);
    for ($i = 0; $i < count($sortedDays) - 1; $i++) {
        $curTo = (int)$sortedDays[$i]['to'];
        $nextFrom = (int)$sortedDays[$i + 1]['from'];
        if ($curTo + 1 < $nextFrom) {
            $gapWarnings[] = "Days gap detected between {$curTo} and {$nextFrom} (days " . ($curTo + 1) . " to " . ($nextFrom - 1) . " unpriced)";
        }
    }

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) Response::error('Company not found', 404);

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) Response::error('Plan not found', 404);

    try {
        $pdo->beginTransaction();

        // 4. Delete existing rates for this specific coverage + region
        $del = $pdo->prepare("DELETE FROM rates WHERE plan_id = ? AND coverage = ? AND LOWER(region) = LOWER(?)");
        $del->execute([$plan['id'], $coverage, $region]);

        // 5. Insert filled cells
        $ins = $pdo->prepare("
            INSERT INTO rates (plan_id, coverage, region, age_from, age_to, days_from, days_to, premium, currency, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");

        $addedCount = 0;
        for ($r = 0; $r < count($daysSlabs); $r++) {
            $slab = $daysSlabs[$r];
            $rowData = $matrix[$r] ?? [];

            for ($c = 0; $c < count($ageBands); $c++) {
                $band = $ageBands[$c];
                $val = $rowData[$c] ?? null;

                if ($val !== null && $val !== '' && is_numeric($val)) {
                    $prem = (float)$val;
                    if ($prem > 0) {
                        $ins->execute([
                            $plan['id'],
                            $coverage,
                            $region,
                            (int)$band['from'],
                            (int)$band['to'],
                            (int)$slab['from'],
                            (int)$slab['to'],
                            $prem,
                            $currency,
                        ]);
                        $addedCount++;
                    }
                }
            }
        }

        $pdo->commit();

        Response::json([
            'message'         => "Successfully saved {$addedCount} rate records for " . number_format($coverage) . " ({$region})",
            'coverage'        => $coverage,
            'region'          => $region,
            'savedRatesCount' => $addedCount,
            'warnings'        => $gapWarnings,
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        Response::error($e->getMessage(), 500);
    }
});

// ── POST /api/companies/:id/plans/:pid/rates/bulk-edit — percentage/fixed price adjustment ─
$router->post('/api/companies/:id/plans/:pid/rates/bulk-edit', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $coverage = !empty($body['coverage']) ? (int)$body['coverage'] : null;
    $region = !empty($body['region']) ? trim($body['region']) : null;
    $type = $body['type'] ?? '';
    $value = isset($body['value']) ? (float)$body['value'] : null;
    $round = $body['round'] ?? true;

    if ($value === null || !is_numeric($value)) {
        Response::error('Value must be a valid number', 400);
    }
    if (!in_array($type, ['percent', 'fixed'], true)) {
        Response::error('Type must be "percent" or "fixed"', 400);
    }

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) Response::error('Company not found', 404);

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) Response::error('Plan not found', 404);

    $sql = "SELECT id, premium FROM rates WHERE plan_id = ?";
    $bindings = [$plan['id']];

    if ($coverage !== null) {
        $sql .= " AND coverage = ?";
        $bindings[] = $coverage;
    }
    if ($region !== null) {
        $sql .= " AND LOWER(region) = LOWER(?)";
        $bindings[] = $region;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($bindings);
    $rates = $stmt->fetchAll();

    $updateStmt = $pdo->prepare("UPDATE rates SET premium = ?, updated_at = NOW() WHERE id = ?");
    $updatedCount = 0;

    foreach ($rates as $r) {
        $curPremium = (float)$r['premium'];
        if ($type === 'percent') {
            $newPremium = $curPremium * (1 + $value / 100);
        } else {
            $newPremium = $curPremium + $value;
        }

        if ($round) {
            $newPremium = round($newPremium);
        }
        if ($newPremium < 0) $newPremium = 0;

        $updateStmt->execute([$newPremium, $r['id']]);
        $updatedCount++;
    }

    Response::json([
        'message'      => "Bulk edit applied to {$updatedCount} rate rows",
        'updatedCount' => $updatedCount,
    ]);
});

// ── POST /api/companies/:id/plans/:pid/rates — add or upsert single rate row ──
$router->post('/api/companies/:id/plans/:pid/rates', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $coverage = (int)($body['coverage'] ?? 0);
    $region = trim($body['region'] ?? '');
    $ageFrom = (int)($body['ageFrom'] ?? $body['age_from'] ?? 0);
    $ageTo = (int)($body['ageTo'] ?? $body['age_to'] ?? 0);
    $daysFrom = (int)($body['daysFrom'] ?? $body['days_from'] ?? 0);
    $daysTo = (int)($body['daysTo'] ?? $body['days_to'] ?? 0);
    $premium = (float)($body['premium'] ?? 0);
    $currency = trim($body['currency'] ?? 'INR');

    if ($coverage <= 0) Response::error('Invalid coverage. Must be a positive number.', 400);
    if ($region === '') Response::error('Region is required', 400);

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) Response::error('Company not found', 404);

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) Response::error('Plan not found', 404);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO rates (plan_id, coverage, region, age_from, age_to, days_from, days_to, premium, currency, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE premium = VALUES(premium), currency = VALUES(currency), updated_at = NOW()
        ");
        $stmt->execute([$plan['id'], $coverage, $region, $ageFrom, $ageTo, $daysFrom, $daysTo, $premium, $currency]);

        $fetchStmt = $pdo->prepare("
            SELECT * FROM rates
            WHERE plan_id = ? AND coverage = ? AND region = ? AND age_from = ? AND age_to = ? AND days_from = ? AND days_to = ?
        ");
        $fetchStmt->execute([$plan['id'], $coverage, $region, $ageFrom, $ageTo, $daysFrom, $daysTo]);
        $row = $fetchStmt->fetch();

        Response::json(CompanyService::formatRate($row), 201);
    } catch (PDOException $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── PUT /api/companies/:id/plans/:pid/rates/:rid — update a single rate ───────
$router->put('/api/companies/:id/plans/:pid/rates/:rid', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $pdo = Database::getConnection();
    $rateId = (int)$params['rid'];

    $stmt = $pdo->prepare("SELECT * FROM rates WHERE id = ?");
    $stmt->execute([$rateId]);
    $rate = $stmt->fetch();
    if (!$rate) Response::error('Rate not found', 404);

    $coverage = isset($body['coverage']) ? (int)$body['coverage'] : (int)$rate['coverage'];
    $region = isset($body['region']) ? trim($body['region']) : $rate['region'];
    $ageFrom = isset($body['ageFrom']) ? (int)$body['ageFrom'] : (int)$rate['age_from'];
    $ageTo = isset($body['ageTo']) ? (int)$body['ageTo'] : (int)$rate['age_to'];
    $daysFrom = isset($body['daysFrom']) ? (int)$body['daysFrom'] : (int)$rate['days_from'];
    $daysTo = isset($body['daysTo']) ? (int)$body['daysTo'] : (int)$rate['days_to'];
    $premium = isset($body['premium']) ? (float)$body['premium'] : (float)$rate['premium'];
    $currency = isset($body['currency']) ? trim($body['currency']) : $rate['currency'];

    $upd = $pdo->prepare("
        UPDATE rates
        SET coverage = ?, region = ?, age_from = ?, age_to = ?, days_from = ?, days_to = ?, premium = ?, currency = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $upd->execute([$coverage, $region, $ageFrom, $ageTo, $daysFrom, $daysTo, $premium, $currency, $rateId]);

    $stmt->execute([$rateId]);
    $updated = $stmt->fetch();

    Response::json(CompanyService::formatRate($updated));
});

// ── DELETE /api/companies/:id/plans/:pid/rates/:rid — delete a rate row ───────
$router->delete('/api/companies/:id/plans/:pid/rates/:rid', function ($params) {
    Auth::requireAdmin();
    $pdo = Database::getConnection();
    $rateId = (int)$params['rid'];

    $stmt = $pdo->prepare("DELETE FROM rates WHERE id = ?");
    $stmt->execute([$rateId]);

    if ($stmt->rowCount() === 0) {
        Response::error('Rate not found', 404);
    }

    Response::json([
        'message' => 'Rate deleted',
        'id'      => (string)$rateId,
    ]);
});

// ── GET /api/companies/:id/plans/:pid/rates/export — PDF, XLSX, or legacy CSV ─
$router->get('/api/companies/:id/plans/:pid/rates/export', function ($params) {
    $format = strtolower(trim((string)($_GET['format'] ?? '')));

    // Preserve legacy unparameterized or explicit ?format=csv route
    if ($format === '' || $format === 'csv') {
        $pdo = Database::getConnection();
        $company = CompanyService::findCompany($params['id']);
        if (!$company) Response::error('Company not found', 404);

        $plan = CompanyService::findPlan($company['id'], $params['pid']);
        if (!$plan) Response::error('Plan not found', 404);

        $stmt = $pdo->prepare("SELECT * FROM rates WHERE plan_id = ? ORDER BY coverage ASC, region ASC, days_from ASC, age_from ASC");
        $stmt->execute([$plan['id']]);
        $rates = $stmt->fetchAll();

        $header = "coverage,region,ageFrom,ageTo,daysFrom,daysTo,premium,currency";
        $lines = [$header];

        foreach ($rates as $r) {
            $lines[] = "{$r['coverage']},{$r['region']},{$r['age_from']},{$r['age_to']},{$r['days_from']},{$r['days_to']},{$r['premium']},{$r['currency']}";
        }

        $csv = implode("\r\n", $lines) . "\r\n";
        $cleanComp = preg_replace('/\s+/', '_', $company['company_name']);
        $cleanPlan = preg_replace('/\s+/', '_', $plan['plan_name']);
        $filename = "{$cleanComp}_{$cleanPlan}_rates.csv";

        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Access-Control-Expose-Headers: Content-Disposition');
        echo $csv;
        exit;
    }

    if ($format !== 'pdf' && $format !== 'xlsx') {
        Response::error('Invalid export format. Supported formats: pdf, xlsx.', 400);
    }

    // Protected PDF & XLSX export: login required + per-user rate limit (10/min)
    $auth = Auth::requireAdmin();
    $userKey = strtolower(trim((string)($auth['agentId'] ?? ($_SERVER['REMOTE_ADDR'] ?? 'unknown'))));
    $rateIdentifier = 'rate_export:' . $userKey;

    if (RateLimiter::isLimited($rateIdentifier, 'rate_export', 10, 60)) {
        Response::error('Rate limit exceeded for rate exports (max 10 per minute). Please wait and try again.', 429);
    }
    RateLimiter::hit($rateIdentifier, 'rate_export', 60);

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) Response::error('Company not found', 404);

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) Response::error('Plan not found', 404);

    $coverageParam = trim((string)($_GET['coverage'] ?? ''));
    $regionParam = trim((string)($_GET['region'] ?? ''));

    if ($coverageParam !== '' && !ctype_digit($coverageParam)) {
        Response::error('Invalid coverage filter.', 400);
    }

    $sql = "SELECT coverage, region, age_from, age_to, days_from, days_to, premium, currency FROM rates WHERE plan_id = ?";
    $bindings = [$plan['id']];

    if ($coverageParam !== '') {
        $sql .= " AND coverage = ?";
        $bindings[] = (int)$coverageParam;
    }
    if ($regionParam !== '') {
        $sql .= " AND LOWER(region) = LOWER(?)";
        $bindings[] = $regionParam;
    }

    $sql .= " ORDER BY coverage ASC, region ASC, age_from ASC, age_to ASC, days_from ASC, days_to ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($bindings);
    $rates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rates)) {
        Response::error('No rates to export', 404);
    }

    try {
        if ($format === 'xlsx') {
            $binary = RateExportService::generateXlsx($company, $plan, $rates);
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            $filename = RateExportService::buildFilename(
                (string)$company['company_name'],
                (string)$plan['plan_name'],
                'xlsx'
            );
        } else {
            $profile = RateExportService::fetchAgencyProfile($pdo);
            $pdfResult = RateExportService::generatePdf($company, $plan, $rates, $profile, [
                'coverage' => $coverageParam,
                'region'   => $regionParam,
            ]);
            $binary = $pdfResult['binary'];
            $mime = 'application/pdf';
            $filename = RateExportService::buildFilename(
                (string)$company['company_name'],
                (string)$plan['plan_name'],
                'pdf'
            );
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Expose-Headers: Content-Disposition');
        header('Content-Length: ' . strlen($binary));
        echo $binary;
        exit;
    } catch (Throwable $e) {
        error_log('[RateExport] Failed (' . $format . '): ' . $e->getMessage());
        Response::error($e->getMessage() ?: 'Failed to generate export', 500);
    }
});

// ── POST /api/companies/:id/plans/:pid/rates/import-csv — import CSV ──────────
$router->post('/api/companies/:id/plans/:pid/rates/import-csv', function ($params) {
    Auth::requireAdmin();

    $csvContent = null;
    if (isset($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
        $csvContent = file_get_contents($_FILES['file']['tmp_name']);
    } else {
        $csvContent = file_get_contents('php://input');
    }

    if (!$csvContent || trim($csvContent) === '') {
        Response::error('No CSV file uploaded', 400);
    }

    $lines = preg_split('/\r?\n/', trim($csvContent));
    if (count($lines) < 2) {
        Response::error('CSV has no data rows', 400);
    }

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) Response::error('Company not found', 404);

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) Response::error('Plan not found', 404);

    $added = 0;
    $updated = 0;
    $skipped = 0;
    $errors = [];

    $rateUpsert = $pdo->prepare("
        INSERT INTO rates (plan_id, coverage, region, age_from, age_to, days_from, days_to, premium, currency, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE premium = VALUES(premium), currency = VALUES(currency), updated_at = NOW()
    ");

    $rateCheck = $pdo->prepare("
        SELECT id FROM rates
        WHERE plan_id = ? AND coverage = ? AND region = ? AND age_from = ? AND age_to = ? AND days_from = ? AND days_to = ?
    ");

    for ($i = 1; $i < count($lines); $i++) {
        $lineText = trim($lines[$i]);
        if ($lineText === '') continue;

        $cols = array_map(fn($c) => trim($c, " \t\n\r\0\x0B\"'"), str_getcsv($lineText));
        $rowNum = $i + 1;

        if (count($cols) < 7) {
            $errors[] = [
                'row'    => $rowNum,
                'reason' => "Found only " . count($cols) . " column(s). Required at least 7 (coverage,region,ageFrom,ageTo,daysFrom,daysTo,premium)",
                'data'   => $lineText,
            ];
            $skipped++;
            continue;
        }

        [$cov, $reg, $aFrom, $aTo, $dFrom, $dTo, $prem] = $cols;
        $curr = $cols[7] ?? 'INR';

        $numCov = (int)$cov;
        $cleanReg = trim($reg);
        $numAFrom = (int)$aFrom;
        $numATo = (int)$aTo;
        $numDFrom = (int)$dFrom;
        $numDTo = (int)$dTo;
        $numPrem = (float)$prem;

        if ($numCov <= 0 || $cleanReg === '' || $numAFrom > $numATo || $numDFrom > $numDTo || $numPrem <= 0) {
            $errors[] = [
                'row'    => $rowNum,
                'reason' => "Validation failed on row data: coverage={$cov}, region={$reg}, age={$aFrom}-{$aTo}, days={$dFrom}-{$dTo}, premium={$prem}",
                'data'   => $lineText,
            ];
            $skipped++;
            continue;
        }

        $rateCheck->execute([$plan['id'], $numCov, $cleanReg, $numAFrom, $numATo, $numDFrom, $numDTo]);
        $exists = $rateCheck->fetch();

        $rateUpsert->execute([$plan['id'], $numCov, $cleanReg, $numAFrom, $numATo, $numDFrom, $numDTo, $numPrem, $curr ?: 'INR']);

        if ($exists) {
            $updated++;
        } else {
            $added++;
        }
    }

    Response::json([
        'message'   => "Import processed: {$added} added, {$updated} updated, {$skipped} skipped",
        'totalRows' => count($lines) - 1,
        'added'     => $added,
        'updated'   => $updated,
        'skipped'   => $skipped,
        'errors'    => $errors,
    ]);
});

// ── POST /api/rates/extract-doc — AI Rate Matrix Extraction from Document (Protected) ─
$extractDocHandler = function () {
    Auth::requireAdmin();

    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    if (!RateLimiter::check('rate-extract:' . $ip, 20, 60)) {
        Response::error('Rate limit exceeded for document extraction. Please wait a minute.', 429);
    }

    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        Response::error('No document file uploaded. Please upload a PDF, Excel, Word document, or image.', 400);
    }

    $existingCoverages = [50000, 100000, 200000, 250000, 500000, 750000, 1000000];
    if (!empty($_POST['existingCoverages'])) {
        $parsed = json_decode($_POST['existingCoverages'], true);
        if (is_array($parsed) && count($parsed) > 0) {
            $existingCoverages = array_map('intval', $parsed);
        }
    }

    $buffer = file_get_contents($_FILES['file']['tmp_name']);
    $mime = $_FILES['file']['type'] ?? 'application/pdf';
    $origName = $_FILES['file']['name'] ?? 'rates_document.pdf';

    try {
        $result = \Services\RateDocExtractor::extract(
            $buffer,
            $mime,
            $origName,
            $existingCoverages
        );
        Response::json($result);
    } catch (Throwable $e) {
        Response::error($e->getMessage() ?: 'Failed to extract rates from document', 500);
    }
};

$router->post('/api/rates/extract-doc', $extractDocHandler);
$router->post('/api/companies/:id/plans/:pid/rates/extract-doc', $extractDocHandler);

