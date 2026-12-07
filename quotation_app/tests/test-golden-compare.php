<?php
/**
 * quotation_app/tests/test-golden-compare.php
 * Automated Golden File Comparison Suite.
 * Compares PHP RateCalculator responses against Node.js golden baseline files in golden/.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$goldenDir = dirname(__DIR__, 2) . '/golden';

if (!is_dir($goldenDir)) {
    echo "❌ Error: golden/ directory not found at: {$goldenDir}\n";
    exit(1);
}

$files = glob("{$goldenDir}/*.json");
if (empty($files)) {
    echo "❌ Error: No golden .json files found in {$goldenDir}\n";
    exit(1);
}

$totalAssertions = 0;
$passedAssertions = 0;
$failedAssertions = 0;

function assertEqual(string $label, mixed $actual, mixed $expected): void {
    global $totalAssertions, $passedAssertions, $failedAssertions;
    $totalAssertions++;
    if ($actual === $expected) {
        $passedAssertions++;
        echo "  ✅ PASS: {$label}\n";
    } else {
        $failedAssertions++;
        echo "  ❌ FAIL: {$label}\n";
        echo "     Expected: " . json_encode($expected) . "\n";
        echo "     Actual:   " . json_encode($actual) . "\n";
    }
}

echo "========================================\n";
echo "GOLDEN COMPARE TEST SUITE\n";
echo "========================================\n\n";

foreach ($files as $filePath) {
    $filename = basename($filePath);
    echo "Testing Golden Baseline: [{$filename}]...\n";

    $jsonContent = file_get_contents($filePath);
    $data = json_decode($jsonContent, true);

    $input = $data['input'] ?? [];
    $expected = $data['expected'] ?? [];

    $actual = RateCalculator::compare($input);

    assertEqual("Age matches", $actual['age'], $expected['age']);
    assertEqual("Travel days match", $actual['travelDays'], $expected['travelDays']);
    assertEqual("Region matches", $actual['region'], $expected['region']);
    assertEqual("Default active coverage matches", $actual['defaultActiveCoverage'], $expected['defaultActiveCoverage']);
    assertEqual("Requested coverage matches", $actual['coverageRequested'], $expected['coverageRequested']);

    // resultsSummary
    assertEqual("Summary: totalCompaniesMatched", $actual['resultsSummary']['totalCompaniesMatched'] ?? null, $expected['resultsSummary']['totalCompaniesMatched'] ?? null);
    assertEqual("Summary: lowestPremium", $actual['resultsSummary']['lowestPremium'] ?? null, $expected['resultsSummary']['lowestPremium'] ?? null);
    assertEqual("Summary: highestPremium", $actual['resultsSummary']['highestPremium'] ?? null, $expected['resultsSummary']['highestPremium'] ?? null);
    assertEqual("Summary: averagePremium", $actual['resultsSummary']['averagePremium'] ?? null, $expected['resultsSummary']['averagePremium'] ?? null);

    // coverageStats count of tiers
    $expStats = $expected['coverageStats'] ?? [];
    $actStats = $actual['coverageStats'] ?? [];
    assertEqual("Coverage stats tier count", count($actStats), count($expStats));

    foreach ($expStats as $tier => $tierStat) {
        assertEqual("Tier {$tier} matchedPlansCount", $actStats[$tier]['matchedPlansCount'] ?? 0, $tierStat['matchedPlansCount'] ?? 0);
        assertEqual("Tier {$tier} matchedCompaniesCount", $actStats[$tier]['matchedCompaniesCount'] ?? 0, $tierStat['matchedCompaniesCount'] ?? 0);
    }

    // groupedResults plans and best price
    $expGrouped = $expected['groupedResults'] ?? [];
    $actGrouped = $actual['groupedResults'] ?? [];

    foreach ($expGrouped as $tier => $expPlans) {
        $actPlans = $actGrouped[$tier] ?? [];
        assertEqual("Tier {$tier} plans count", count($actPlans), count($expPlans));

        if (!empty($expPlans) && !empty($actPlans)) {
            // First plan isBestPrice
            assertEqual("Tier {$tier} Best Price flag", $actPlans[0]['isBestPrice'] ?? false, $expPlans[0]['isBestPrice'] ?? false);
            assertEqual("Tier {$tier} Best Price lowest premium", $actPlans[0]['premium'] ?? 0, $expPlans[0]['premium'] ?? 0);
            assertEqual("Tier {$tier} Best Price company", $actPlans[0]['companyName'] ?? '', $expPlans[0]['companyName'] ?? '');
        }
    }

    echo "\n";
}

echo "========================================\n";
echo "Golden Tests Summary: {$passedAssertions} passed, {$failedAssertions} failed out of {$totalAssertions} assertions.\n";
echo "========================================\n";

if ($failedAssertions > 0) {
    exit(1);
}
exit(0);
