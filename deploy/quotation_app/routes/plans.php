<?php
/**
 * quotation_app/routes/plans.php
 * Insurance Plans CRUD API under a company.
 * Exact parity with Node.js server/routes/plans.js.
 */

// GET /api/companies/:id/plans — list all plans for a company
$router->get('/api/companies/:id/plans', function ($params) {
    try {
        $pdo = Database::getConnection();
        $company = CompanyService::findCompany($params['id']);
        if (!$company) {
            Response::error('Company not found', 404);
        }

        $stmt = $pdo->prepare("
            SELECT p.*, COUNT(r.id) as rate_count
            FROM plans p
            LEFT JOIN rates r ON r.plan_id = p.id
            WHERE p.company_id = ?
            GROUP BY p.id
            ORDER BY p.plan_name ASC
        ");
        $stmt->execute([$company['id']]);
        $rows = $stmt->fetchAll();

        $plansSummary = [];
        foreach ($rows as $r) {
            $plansSummary[] = [
                '_id'          => (string)$r['id'],
                'id'           => (int)$r['id'],
                'planName'     => $r['plan_name'],
                'productLine'  => $r['product_line'] ?? '',
                'medicalCover' => (bool)$r['medical_cover'],
                'isActive'     => (bool)$r['is_active'],
                'rateCount'    => (int)$r['rate_count'],
                'createdAt'    => Response::formatIso($r['created_at']),
                'updatedAt'    => Response::formatIso($r['updated_at']),
            ];
        }

        Response::json([
            'companyId'   => (string)$company['id'],
            'companyName' => $company['company_name'],
            'plans'       => $plansSummary,
        ]);
    } catch (Throwable $e) {
        Response::error('Cannot reach the database: ' . $e->getMessage(), 503);
    }
});

// POST /api/companies/:id/plans — add a plan to a company (Admin protected)
$router->post('/api/companies/:id/plans', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $planName = trim($body['planName'] ?? $body['plan_name'] ?? '');
    if ($planName === '') {
        Response::error('planName is required', 400);
    }

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) {
        Response::error('Company not found', 404);
    }

    // Check duplicate
    $chk = $pdo->prepare("SELECT id FROM plans WHERE company_id = ? AND LOWER(plan_name) = LOWER(?)");
    $chk->execute([$company['id'], $planName]);
    if ($chk->fetch()) {
        Response::error('Plan name already exists in this company', 409);
    }

    $productLine = trim($body['productLine'] ?? $body['region'] ?? '');
    $medCoverRaw = $body['medicalCover'] ?? false;
    $medVal = 0;
    if (is_bool($medCoverRaw)) {
        $medVal = $medCoverRaw ? 1 : 0;
    } elseif (is_string($medCoverRaw)) {
        $medVal = strtolower($medCoverRaw) === 'with' ? 1 : 0;
    }

    $isActive = isset($body['isActive']) ? (int)(bool)$body['isActive'] : 1;

    try {
        $stmt = $pdo->prepare("
            INSERT INTO plans (company_id, plan_name, product_line, medical_cover, policy_type, is_active, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'new', ?, NOW(), NOW())
        ");
        $stmt->execute([$company['id'], $planName, $productLine, $medVal, $isActive]);
        $newId = (int)$pdo->lastInsertId();

        $fetchStmt = $pdo->prepare("SELECT * FROM plans WHERE id = ?");
        $fetchStmt->execute([$newId]);
        $created = $fetchStmt->fetch();

        Response::json(CompanyService::formatPlan($created, []), 201);
    } catch (PDOException $e) {
        Response::error($e->getMessage(), 500);
    }
});

// PUT /api/companies/:id/plans/:pid — update plan settings (Admin protected)
$router->put('/api/companies/:id/plans/:pid', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) {
        Response::error('Company not found', 404);
    }

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) {
        Response::error('Plan not found', 404);
    }

    $planName = isset($body['planName']) ? trim((string)$body['planName']) : $plan['plan_name'];
    if ($planName !== $plan['plan_name']) {
        $chk = $pdo->prepare("SELECT id FROM plans WHERE company_id = ? AND id != ? AND LOWER(plan_name) = LOWER(?)");
        $chk->execute([$company['id'], $plan['id'], $planName]);
        if ($chk->fetch()) {
            Response::error('Plan name already exists in this company', 409);
        }
    }

    $productLine = isset($body['productLine']) || isset($body['region'])
        ? trim($body['productLine'] ?? $body['region'])
        : $plan['product_line'];

    $medVal = $plan['medical_cover'];
    if (isset($body['medicalCover'])) {
        $rawMed = $body['medicalCover'];
        if (is_bool($rawMed)) {
            $medVal = $rawMed ? 1 : 0;
        } elseif (is_string($rawMed)) {
            $medVal = strtolower($rawMed) === 'with' ? 1 : 0;
        }
    }

    $isActive = isset($body['isActive']) ? (int)(bool)$body['isActive'] : (int)$plan['is_active'];

    try {
        $stmt = $pdo->prepare("
            UPDATE plans
            SET plan_name = ?, product_line = ?, medical_cover = ?, is_active = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$planName, $productLine, $medVal, $isActive, $plan['id']]);

        $fetchStmt = $pdo->prepare("SELECT * FROM plans WHERE id = ?");
        $fetchStmt->execute([$plan['id']]);
        $updated = $fetchStmt->fetch();

        Response::json(CompanyService::formatPlan($updated));
    } catch (PDOException $e) {
        Response::error($e->getMessage(), 500);
    }
});

// PATCH /api/companies/:id/plans/:pid/status — toggle plan status (Admin protected)
$router->patch('/api/companies/:id/plans/:pid/status', function ($params) use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) {
        Response::error('Company not found', 404);
    }

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) {
        Response::error('Plan not found', 404);
    }

    $newActive = isset($body['isActive']) ? (int)(bool)$body['isActive'] : ($plan['is_active'] ? 0 : 1);

    $stmt = $pdo->prepare("UPDATE plans SET is_active = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([$newActive, $plan['id']]);

    $fetchStmt = $pdo->prepare("SELECT * FROM plans WHERE id = ?");
    $fetchStmt->execute([$plan['id']]);
    $updated = $fetchStmt->fetch();

    Response::json(CompanyService::formatPlan($updated));
});

// DELETE /api/companies/:id/plans/:pid — delete or deactivate plan (Admin protected)
$router->delete('/api/companies/:id/plans/:pid', function ($params) {
    Auth::requireAdmin();
    $pdo = Database::getConnection();
    $company = CompanyService::findCompany($params['id']);
    if (!$company) {
        Response::error('Company not found', 404);
    }

    $plan = CompanyService::findPlan($company['id'], $params['pid']);
    if (!$plan) {
        Response::error('Plan not found', 404);
    }

    $permanent = isset($_GET['permanent']) && $_GET['permanent'] === 'true';

    if ($permanent) {
        $stmt = $pdo->prepare("DELETE FROM plans WHERE id = ?");
        $stmt->execute([$plan['id']]);
        Response::json([
            'message' => 'Plan permanently deleted',
            'id'      => (string)$plan['id'],
        ]);
    } else {
        $stmt = $pdo->prepare("UPDATE plans SET is_active = 0, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$plan['id']]);
        Response::json([
            'message'  => 'Plan deactivated (soft deleted)',
            'id'       => (string)$plan['id'],
            'isActive' => false,
        ]);
    }
});
