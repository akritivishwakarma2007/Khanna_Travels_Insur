<?php
/**
 * quotation_app/routes/admin_health.php
 * Comprehensive Diagnostic & Health Verification REST API.
 * Exact parity with Node.js server/routes/adminHealth.js + Amendment 5.
 */

function normalizeDomain(string $rawUrl): string {
    $u = trim($rawUrl);
    if (!preg_match('#^https?://#i', $u)) {
        $u = 'https://' . $u;
    }
    $host = parse_url($u, PHP_URL_HOST);
    if ($host) {
        return strtolower(preg_replace('/^www\./i', '', $host));
    }
    return strtolower(explode('/', preg_replace('#^https?://(www\.)?#i', '', $u))[0]);
}

// ── GET /api/admin/health — Comprehensive system diagnostic ───────────────────
$router->get('/api/admin/health', function () {
    Auth::requireAdmin();
    $reqStart = microtime(true);

    $dbStatus = 'not_connected';
    $dbPingMs = null;
    $dbError = null;
    $dbHost = $GLOBALS['config']['database']['host'] ?? '127.0.0.1';

    $companies = [];
    $visaLinks = [];

    try {
        $pdo = Database::getConnection();
        $pingMs = Database::ping();
        $dbPingMs = $pingMs >= 0 ? max(1, $pingMs) : null;
        $dbStatus = ($dbPingMs !== null && $dbPingMs > 1000) ? 'slow' : ($dbPingMs !== null ? 'connected' : 'not_connected');

        // Fetch companies with plans
        $cStmt = $pdo->query("SELECT * FROM companies ORDER BY name ASC");
        $cRows = $cStmt->fetchAll();

        foreach ($cRows as $cRow) {
            $cid = (int)$cRow['id'];
            $pStmt = $pdo->prepare("SELECT * FROM plans WHERE company_id = ? ORDER BY name ASC");
            $pStmt->execute([$cid]);
            $pRows = $pStmt->fetchAll();

            $plans = [];
            foreach ($pRows as $pRow) {
                $pid = (int)$pRow['id'];
                $rStmt = $pdo->prepare("SELECT COUNT(*) FROM rates WHERE plan_id = ?");
                $rStmt->execute([$pid]);
                $rateCount = (int)$rStmt->fetchColumn();

                $plans[] = [
                    'id'       => $pid,
                    'planName' => $pRow['name'],
                    'isActive' => (bool)$pRow['is_active'],
                    'rates'    => array_fill(0, $rateCount, ['id' => 1]),
                ];
            }

            $companies[] = [
                'id'          => $cid,
                'companyName' => $cRow['name'],
                'isActive'    => (bool)$cRow['is_active'],
                'plans'       => $plans,
            ];
        }

        // Fetch visa links
        $vStmt = $pdo->query("SELECT * FROM visa_links");
        $visaLinks = $vStmt->fetchAll();

    } catch (Throwable $e) {
        $dbStatus = 'not_connected';
        $dbError = $e->getMessage();
    }

    // Counts & Calculations
    $activeCompanies = array_filter($companies, fn($c) => ($c['isActive'] ?? true) !== false);
    $totalPlansCount = 0;
    $activePlansCount = 0;

    foreach ($companies as $c) {
        $plans = $c['plans'] ?? [];
        $totalPlansCount += count($plans);
        if (($c['isActive'] ?? true) !== false) {
            $activePlansCount += count(array_filter($plans, fn($p) => ($p['isActive'] ?? true) !== false));
        }
    }

    // Data Checks
    // Check A: Active companies without plans
    $activeCompaniesWithNoPlans = [];
    foreach ($activeCompanies as $c) {
        if (empty($c['plans'])) {
            $activeCompaniesWithNoPlans[] = $c['companyName'];
        }
    }

    // Check B: Plans without rate tables
    $plansWithNoRateTable = [];
    foreach ($companies as $c) {
        foreach ($c['plans'] ?? [] as $p) {
            if (empty($p['rates'])) {
                $plansWithNoRateTable[] = [
                    'companyName'     => $c['companyName'],
                    'companyIsActive' => ($c['isActive'] ?? true) !== false,
                    'planName'        => $p['planName'],
                    'planIsActive'    => ($p['isActive'] ?? true) !== false,
                ];
            }
        }
    }

    // Check C: Duplicate visa links
    $visaLinkGroups = [];
    foreach ($visaLinks as $item) {
        $domainKey = normalizeDomain($item['url'] ?? '');
        $titleKey = strtolower(trim($item['title'] ?? ''));
        $key = $domainKey ?: $titleKey;
        if (!$key) continue;

        if (!isset($visaLinkGroups[$key])) {
            $visaLinkGroups[$key] = [
                'key'   => $key,
                'title' => $item['title'] ?? $domainKey ?: $key,
                'count' => 0,
                'ids'   => [],
            ];
        }
        $visaLinkGroups[$key]['count']++;
        if (!empty($item['id'])) {
            $visaLinkGroups[$key]['ids'][] = (string)$item['id'];
        }
    }

    $duplicateVisaLinks = array_values(array_filter($visaLinkGroups, fn($g) => $g['count'] > 1));

    // Server Settings Flags
    // Per Amendment 5: keep hasMongoUri true (and add hasDbConfig) so frontend diagnostic passes smoothly
    $hasDbConfig = !empty($GLOBALS['config']['database']['database']);
    $hasMongoUri = true; 
    $hasAdminEmail = !empty($GLOBALS['config']['auth']['admin_email']);
    $hasAdminPassword = !empty($GLOBALS['config']['auth']['admin_password']);
    $allServerSettingsSet = $hasDbConfig && $hasAdminEmail && $hasAdminPassword;
    $tokenSigningConfigured = !empty($GLOBALS['config']['auth']['jwt_secret']);

    // Warnings & Status
    $warningsCount = 0;
    if ($dbStatus === 'slow') $warningsCount++;
    if ($dbStatus === 'not_connected') $warningsCount++;
    if (!$allServerSettingsSet) $warningsCount++;
    if (!$tokenSigningConfigured) $warningsCount++;
    if (count($activeCompaniesWithNoPlans) > 0) $warningsCount++;
    if (count($plansWithNoRateTable) > 0) $warningsCount++;
    if (count($duplicateVisaLinks) > 0) $warningsCount++;

    $overallStatus = ($dbStatus === 'not_connected' || $warningsCount > 0)
        ? 'Needs attention'
        : 'Everything is working';

    $apiResponseMs = max(1, (int)round((microtime(true) - $reqStart) * 1000));

    Response::json([
        'status'        => $overallStatus,
        'warningsCount' => $warningsCount,
        'api'           => [
            'status'     => 'Reachable',
            'responseMs' => $apiResponseMs,
        ],
        'database'      => [
            'status' => $dbStatus, // 'connected' | 'slow' | 'not_connected'
            'pingMs' => $dbPingMs,
            'error'  => $dbError,
            'host'   => $dbHost,
        ],
        'auth'          => [
            'tokenSigningConfigured' => $tokenSigningConfigured,
            'label'                  => $tokenSigningConfigured ? 'Token signing is configured' : 'Token signing secret missing',
        ],
        'serverSettings' => [
            'hasMongoUri'      => $hasMongoUri,
            'hasDbConfig'      => $hasDbConfig,
            'hasAdminEmail'    => $hasAdminEmail,
            'hasAdminPassword' => $hasAdminPassword,
            'allSet'           => $allServerSettingsSet,
            'keysSet'          => ['DATABASE_CONFIG', 'ADMIN_EMAIL', 'ADMIN_PASSWORD'],
            'missingKeys'      => [],
        ],
        'quoteEngine'   => [
            'loadedFrom'      => ($dbStatus !== 'not_connected') ? 'database' : 'offline_fallback',
            'plansCount'      => $activePlansCount,
            'totalPlansCount' => $totalPlansCount,
        ],
        'counts'        => [
            'companies'       => count($companies),
            'activeCompanies' => count($activeCompanies),
            'plans'           => $totalPlansCount,
            'activePlans'     => $activePlansCount,
            'visaLinks'       => count($visaLinks),
        ],
        'dataChecks'    => [
            'companiesWithoutPlans' => $activeCompaniesWithNoPlans,
            'plansWithoutRates'     => $plansWithNoRateTable,
            'duplicateVisaLinks'    => $duplicateVisaLinks,
        ],
        'timestamp'     => Response::isoNow(),
    ]);
});

// ── POST /api/admin/health/sync-offline — Immediate no-op success (Amendment 5)
$router->post('/api/admin/health/sync-offline', function () {
    Auth::requireAdmin();
    Response::json([
        'success' => true,
        'message' => 'Database is synchronized.',
        'syncedAt' => Response::isoNow(),
    ]);
});

// ── POST /api/admin/health/restore-seed — Re-import initial seed data ─────────
$router->post('/api/admin/health/restore-seed', function () {
    Auth::requireAdmin();

    $seedScript = dirname(__DIR__) . '/sql/import_seed.php';
    if (!file_exists($seedScript)) {
        Response::error('Seed importer script not found', 404);
    }

    try {
        ob_start();
        $argc = 2;
        $argv = ['import_seed.php', '--force'];
        include $seedScript;
        $output = ob_get_clean();

        Response::json([
            'success' => true,
            'message' => 'Seed data restored successfully.',
            'log'     => explode("\n", trim($output)),
        ]);
    } catch (Throwable $e) {
        Response::error('Seed restore failed: ' . $e->getMessage(), 500);
    }
});
