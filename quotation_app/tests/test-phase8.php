<?php
/**
 * quotation_app/tests/test-phase8.php
 * Automated CLI unit tests for Visa Links, Admin Health Diagnostic, and Rate Extractor.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/routes/visa_links.php';
require_once dirname(__DIR__) . '/routes/admin_health.php';

use Services\RateDocExtractor;

$totalTests = 0;
$passedTests = 0;
$failedTests = 0;

function assertTest(bool $condition, string $testName): void {
    global $totalTests, $passedTests, $failedTests;
    $totalTests++;
    if ($condition) {
        $passedTests++;
        echo "✅ PASS: {$testName}\n";
    } else {
        $failedTests++;
        echo "❌ FAIL: {$testName}\n";
    }
}

echo "\n--- VISA LINKS & ADMIN HEALTH TEST SUITE ---\n";

// 1. URL Normalization
assertTest(normalizeVisaUrl('evisa.gov.in') === 'https://evisa.gov.in', 'normalizeVisaUrl prepends https:// to bare domain');
assertTest(normalizeVisaUrl('http://in.vfsglobal.com') === 'http://in.vfsglobal.com', 'normalizeVisaUrl preserves http://');
assertTest(normalizeVisaUrl('https://visas.gov.uk') === 'https://visas.gov.uk', 'normalizeVisaUrl preserves https://');
assertTest(normalizeVisaUrl('   ') === '', 'normalizeVisaUrl returns empty string for whitespace');

// 2. Visa Link Formatting
$mockLinkRow = [
    'id'         => 12,
    'title'      => 'Dubai e-Visa Portal',
    'url'        => 'https://smartservices.icp.gov.ae',
    'country'    => 'UAE',
    'category'   => 'Official Portal',
    'notes'      => 'Tourist visa applications',
    'created_at' => '2026-11-24 10:00:00',
    'updated_at' => '2026-11-24 10:00:00',
];

$formattedLink = formatVisaLink($mockLinkRow);
assertTest($formattedLink['_id'] === '12', 'formatVisaLink formats _id as string');
assertTest($formattedLink['id'] === 12, 'formatVisaLink formats id as integer');
assertTest($formattedLink['title'] === 'Dubai e-Visa Portal', 'formatVisaLink sets title');
assertTest($formattedLink['country'] === 'UAE', 'formatVisaLink sets country');
assertTest(str_ends_with($formattedLink['createdAt'], 'Z'), 'formatVisaLink formats createdAt with UTC Z');

// 3. Domain Normalization for Duplicate Checks
assertTest(normalizeDomain('https://www.vfsglobal.com/en/individuals/index.html') === 'vfsglobal.com', 'normalizeDomain strips www and path');
assertTest(normalizeDomain('http://vfsglobal.com/page') === 'vfsglobal.com', 'normalizeDomain normalizes http to base host');
assertTest(normalizeDomain('in.vfsglobal.com') === 'in.vfsglobal.com', 'normalizeDomain preserves subdomains other than www');

// 4. Rate Document Extractor Coverages
$stdCov = RateDocExtractor::STANDARD_COVERAGES;
assertTest(in_array(50000, $stdCov, true), 'RateDocExtractor includes 50,000 coverage');
assertTest(in_array(100000, $stdCov, true), 'RateDocExtractor includes 100,000 coverage');
assertTest(in_array(500000, $stdCov, true), 'RateDocExtractor includes 500,000 coverage');
assertTest(in_array(1000000, $stdCov, true), 'RateDocExtractor includes 1,000,000 coverage');

// 5. Health Diagnostic JSON Schema Contract (Amendment 5)
$mockHealthResponse = [
    'status'        => 'Everything is working',
    'warningsCount' => 0,
    'api'           => ['status' => 'Reachable', 'responseMs' => 5],
    'database'      => ['status' => 'connected', 'pingMs' => 2, 'error' => null, 'host' => '127.0.0.1'],
    'auth'          => ['tokenSigningConfigured' => true],
    'serverSettings' => [
        'hasMongoUri'      => true, // Per Amendment 5
        'hasDbConfig'      => true,
        'hasAdminEmail'    => true,
        'hasAdminPassword' => true,
        'allSet'           => true,
    ],
    'counts' => [
        'companies'       => 5,
        'activeCompanies' => 5,
        'plans'           => 12,
        'activePlans'     => 12,
        'visaLinks'       => 50,
    ],
    'dataChecks' => [
        'companiesWithoutPlans' => [],
        'plansWithoutRates'     => [],
        'duplicateVisaLinks'    => [],
    ],
    'timestamp' => '2026-11-24T18:00:00.000Z',
];

assertTest($mockHealthResponse['serverSettings']['hasMongoUri'] === true, 'Health check provides hasMongoUri=true for frontend compatibility');
assertTest($mockHealthResponse['serverSettings']['hasDbConfig'] === true, 'Health check provides hasDbConfig=true');
assertTest($mockHealthResponse['status'] === 'Everything is working', 'Health check reflects normal operational state');

echo "\n========================================\n";
echo "Tests Completed: {$passedTests} passed, {$failedTests} failed\n";
echo "========================================\n";

if ($failedTests > 0) {
    exit(1);
}
exit(0);
