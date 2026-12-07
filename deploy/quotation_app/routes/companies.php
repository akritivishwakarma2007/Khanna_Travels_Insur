<?php
/**
 * quotation_app/routes/companies.php
 * Insurance Companies CRUD API.
 * Exact parity with Node.js server/routes/companies.js.
 */

// GET /api/companies — list all companies (slim: with plans, without individual rate rows)
$router->get('/api/companies', function () {
    try {
        $pdo = Database::getConnection();
        $cStmt = $pdo->query("SELECT * FROM companies ORDER BY company_name ASC");
        $companies = $cStmt->fetchAll();

        $pStmt = $pdo->prepare("SELECT * FROM plans WHERE company_id = ? ORDER BY plan_name ASC");

        $results = [];
        foreach ($companies as $c) {
            $pStmt->execute([$c['id']]);
            $plansRaw = $pStmt->fetchAll();

            $formattedPlans = [];
            foreach ($plansRaw as $p) {
                $formattedPlans[] = CompanyService::formatPlan($p, []);
            }

            $results[] = CompanyService::formatCompany($c, $formattedPlans);
        }

        Response::json($results);
    } catch (Throwable $e) {
        Response::error('Cannot reach the database: ' . $e->getMessage(), 503);
    }
});

// GET /api/companies/:id — full company including plans and all rate slabs
$router->get('/api/companies/:id', function ($params) {
    try {
        $pdo = Database::getConnection();
        $company = CompanyService::findCompany($params['id']);

        if (!$company) {
            Response::error('Company not found', 404);
        }

        $pStmt = $pdo->prepare("SELECT * FROM plans WHERE company_id = ? ORDER BY plan_name ASC");
        $pStmt->execute([$company['id']]);
        $plansRaw = $pStmt->fetchAll();

        $rStmt = $pdo->prepare("SELECT * FROM rates WHERE plan_id = ? ORDER BY coverage ASC, region ASC, days_from ASC, age_from ASC");

        $formattedPlans = [];
        foreach ($plansRaw as $p) {
            $rStmt->execute([$p['id']]);
            $ratesRaw = $rStmt->fetchAll();

            $formattedRates = [];
            foreach ($ratesRaw as $r) {
                $formattedRates[] = CompanyService::formatRate($r);
            }

            $formattedPlans[] = CompanyService::formatPlan($p, $formattedRates, count($formattedRates));
        }

        Response::json(CompanyService::formatCompany($company, $formattedPlans));
    } catch (Throwable $e) {
        Response::error('Cannot reach the database: ' . $e->getMessage(), 503);
    }
});

// POST /api/companies — create new company (Admin protected)
$router->post('/api/companies', function () use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $name = trim($body['companyName'] ?? $body['company_name'] ?? '');
    $isActive = isset($body['isActive']) ? (int)(bool)$body['isActive'] : 1;

    if ($name === '') {
        Response::error('companyName is required', 400);
    }

    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("INSERT INTO companies (company_name, is_active, created_at, updated_at) VALUES (?, ?, NOW(), NOW())");
        $stmt->execute([$name, $isActive]);
        $newId = (int)$pdo->lastInsertId();

        $stmtFetch = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
        $stmtFetch->execute([$newId]);
        $created = $stmtFetch->fetch();

        Response::json(CompanyService::formatCompany($created, []), 201);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' || str_contains($e->getMessage(), 'Duplicate entry')) {
            Response::error('Company name already exists', 409);
        }
        Response::error($e->getMessage(), 500);
    }
});

// PUT /api/companies/:id — update company (Admin protected)
$router->put('/api/companies/:id', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) {
        Response::error('Company not found', 404);
    }

    $name = isset($body['companyName']) ? trim((string)$body['companyName']) : (isset($body['company_name']) ? trim((string)$body['company_name']) : $company['company_name']);
    $isActive = isset($body['isActive']) ? (int)(bool)$body['isActive'] : (isset($body['is_active']) ? (int)(bool)$body['is_active'] : (int)$company['is_active']);

    try {
        $stmt = $pdo->prepare("UPDATE companies SET company_name = ?, is_active = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$name, $isActive, $company['id']]);

        $stmtFetch = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
        $stmtFetch->execute([$company['id']]);
        $updated = $stmtFetch->fetch();

        Response::json(CompanyService::formatCompany($updated, []));
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' || str_contains($e->getMessage(), 'Duplicate entry')) {
            Response::error('Company name already exists', 409);
        }
        Response::error($e->getMessage(), 500);
    }
});

// PATCH /api/companies/:id/status — toggle active/inactive status (Admin protected)
$router->patch('/api/companies/:id/status', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) {
        Response::error('Company not found', 404);
    }

    $newActive = isset($body['isActive']) ? (int)(bool)$body['isActive'] : ($company['is_active'] ? 0 : 1);

    $stmt = $pdo->prepare("UPDATE companies SET is_active = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([$newActive, $company['id']]);

    Response::json([
        '_id'         => (string)$company['id'],
        'id'          => (int)$company['id'],
        'companyName' => $company['company_name'],
        'isActive'    => (bool)$newActive,
    ]);
});

// DELETE /api/companies/:id — soft delete (or hard delete if ?permanent=true) (Admin protected)
$router->delete('/api/companies/:id', function ($params) {
    Auth::requireAdmin();
    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) {
        Response::error('Company not found', 404);
    }

    $permanent = isset($_GET['permanent']) && $_GET['permanent'] === 'true';

    if ($permanent) {
        $stmt = $pdo->prepare("DELETE FROM companies WHERE id = ?");
        $stmt->execute([$company['id']]);
        Response::json([
            'message' => 'Company permanently deleted',
            'id'      => (string)$company['id'],
        ]);
    } else {
        $stmt = $pdo->prepare("UPDATE companies SET is_active = 0, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$company['id']]);
        Response::json([
            'message'  => 'Company deactivated (soft deleted)',
            'id'       => (string)$company['id'],
            'isActive' => false,
        ]);
    }
});
