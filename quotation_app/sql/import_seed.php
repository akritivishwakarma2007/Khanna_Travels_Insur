<?php
/**
 * quotation_app/sql/import_seed.php
 * CLI database seeding script for MariaDB.
 * Reads khanna-travels-seed-data.json and populates companies, plans, and rates.
 * 
 * Usage:
 *   php quotation_app/sql/import_seed.php [--force]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$force = in_array('--force', $argv ?? [], true);

echo "========================================\n";
echo "KHANNA TRAVELS SEED DATA IMPORTER\n";
echo "========================================\n";
echo "Mode: " . ($force ? "Force (Refresh existing tables)" : "Standard insert/upsert") . "\n";

// Locate seed JSON file
$candidates = [
    dirname(__DIR__) . '/sql/khanna-travels-seed-data.json',
    dirname(__DIR__, 2) . '/server/khanna-travels-seed-data.json',
    dirname(__DIR__, 2) . '/server/models/khanna-travels-seed-data.json',
];

$seedFile = null;
foreach ($candidates as $candidate) {
    if (file_exists($candidate)) {
        $seedFile = $candidate;
        break;
    }
}

if (!$seedFile) {
    echo "❌ Error: khanna-travels-seed-data.json not found.\n";
    exit(1);
}

echo "Reading seed data from: {$seedFile}\n";
$jsonContent = file_get_contents($seedFile);
$seedData = json_decode($jsonContent, true);

if (!is_array($seedData)) {
    echo "❌ Error: Invalid JSON in seed data file.\n";
    exit(1);
}

try {
    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    if ($force) {
        echo "Clearing existing companies, plans, and rates tables...\n";
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        $pdo->exec("TRUNCATE TABLE rates");
        $pdo->exec("TRUNCATE TABLE plans");
        $pdo->exec("TRUNCATE TABLE companies");
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    }

    $companyStmt = $pdo->prepare("
        INSERT INTO companies (company_name, is_active, created_at, updated_at)
        VALUES (?, ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE is_active = VALUES(is_active), id = LAST_INSERT_ID(id)
    ");

    $planStmt = $pdo->prepare("
        INSERT INTO plans (company_id, plan_name, product_line, medical_cover, policy_type, is_active, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
            product_line = VALUES(product_line),
            medical_cover = VALUES(medical_cover),
            policy_type = VALUES(policy_type),
            is_active = VALUES(is_active),
            id = LAST_INSERT_ID(id)
    ");

    $rateStmt = $pdo->prepare("
        INSERT INTO rates (plan_id, coverage, region, age_from, age_to, days_from, days_to, premium, currency, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE premium = VALUES(premium), currency = VALUES(currency), updated_at = NOW()
    ");

    $companyCount = 0;
    $planCount = 0;
    $rateCount = 0;

    foreach ($seedData as $c) {
        $companyName = trim($c['companyName'] ?? $c['company_name'] ?? '');
        if (!$companyName) continue;
        $companyActive = isset($c['isActive']) ? (int)(bool)$c['isActive'] : 1;

        $companyStmt->execute([$companyName, $companyActive]);
        $companyId = (int)$pdo->lastInsertId();
        if ($companyId === 0) {
            $selectC = $pdo->prepare("SELECT id FROM companies WHERE company_name = ?");
            $selectC->execute([$companyName]);
            $companyId = (int)$selectC->fetchColumn();
        }
        $companyCount++;

        $plans = $c['plans'] ?? [];
        $companyRateCount = 0;

        foreach ($plans as $p) {
            $planName = trim($p['planName'] ?? $p['plan_name'] ?? '');
            if (!$planName) continue;

            $productLine = trim($p['productLine'] ?? $p['product_line'] ?? 'Standard');
            $medicalCover = isset($p['medicalCover']) ? (int)(bool)$p['medicalCover'] : 0;
            $policyType = trim($p['policyType'] ?? $p['policy_type'] ?? 'new');
            $planActive = isset($p['isActive']) ? (int)(bool)$p['isActive'] : 1;

            $planStmt->execute([$companyId, $planName, $productLine, $medicalCover, $policyType, $planActive]);
            $planId = (int)$pdo->lastInsertId();
            if ($planId === 0) {
                $selectP = $pdo->prepare("SELECT id FROM plans WHERE company_id = ? AND plan_name = ?");
                $selectP->execute([$companyId, $planName]);
                $planId = (int)$selectP->fetchColumn();
            }
            $planCount++;

            $rates = $p['rates'] ?? [];
            foreach ($rates as $r) {
                $coverage = (int)($r['coverage'] ?? 0);
                $region = trim($r['region'] ?? 'Excluding');
                $ageFrom = (int)($r['ageFrom'] ?? $r['age_from'] ?? 0);
                $ageTo = (int)($r['ageTo'] ?? $r['age_to'] ?? 0);
                $daysFrom = (int)($r['daysFrom'] ?? $r['days_from'] ?? 0);
                $daysTo = (int)($r['daysTo'] ?? $r['days_to'] ?? 0);
                $premium = (float)($r['premium'] ?? 0);
                $currency = trim($r['currency'] ?? 'INR');

                if ($coverage > 0 && $daysTo >= $daysFrom && $premium > 0) {
                    $rateStmt->execute([$planId, $coverage, $region, $ageFrom, $ageTo, $daysFrom, $daysTo, $premium, $currency]);
                    $rateCount++;
                    $companyRateCount++;
                }
            }
        }

        echo "  -> {$companyName}: " . count($plans) . " plans, " . number_format($companyRateCount) . " rates processed.\n";
    }

    $pdo->commit();

    echo "========================================\n";
    echo "✅ Seed Import Complete!\n";
    echo "Total Companies: " . number_format($companyCount) . "\n";
    echo "Total Plans:     " . number_format($planCount) . "\n";
    echo "Total Rates:     " . number_format($rateCount) . "\n";
    echo "========================================\n";
    exit(0);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "❌ Database Seeding Failed: " . $e->getMessage() . "\n";
    exit(1);
}
