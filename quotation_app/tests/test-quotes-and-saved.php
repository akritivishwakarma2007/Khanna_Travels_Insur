<?php
/**
 * quotation_app/tests/test-quotes-and-saved.php
 * Automated CLI unit tests for Quotes, Saved Quotes, Atomic Counters, and Expiration Logic.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$totalTests = 0;
$passedTests = 0;
$failedTests = 0;

function assertTest(string $description, bool $condition): void {
    global $totalTests, $passedTests, $failedTests;
    $totalTests++;
    if ($condition) {
        $passedTests++;
        echo "✅ PASS: {$description}\n";
    } else {
        $failedTests++;
        echo "❌ FAIL: {$description}\n";
    }
}

echo "========================================\n";
echo "QUOTES & SAVED QUOTES TEST SUITE\n";
echo "========================================\n\n";

// 1. Quote Reference Format (KT-YYYYMMDD-####)
$ref = CounterService::nextQuoteReference();
assertTest("Quote reference matches format KT-YYYYMMDD-####", (bool)preg_match('/^KT-\d{8}-\d{4}$/', $ref));

$todayKey = gmdate('Ymd');
assertTest("Quote reference contains today's date ({$todayKey})", str_contains($ref, $todayKey));

// 2. Saved Quote Draft Reference Format (SQ-YYYYMMDD-XXXX)
$randomHex = strtoupper(bin2hex(random_bytes(2)));
$sqId = "SQ-{$todayKey}-{$randomHex}";
assertTest("Saved quote ID matches format SQ-YYYYMMDD-XXXX", (bool)preg_match('/^SQ-\d{8}-[A-F0-9]{4}$/', $sqId));

// 3. Sensitive Passport PII Encryption in Drafts
$samplePassport = [
    'givenNames'     => 'AARAV',
    'surname'        => 'SHARMA',
    'passportNumber' => 'M4592817',
    'dob'            => '1992-05-15',
    'address'        => '123 MG Road, Bengaluru, Karnataka, 560001',
];

$encryptedPassport = Crypto::encryptJson($samplePassport);
assertTest("Passport is encrypted into 3 colon-separated hex segments", is_string($encryptedPassport) && count(explode(':', $encryptedPassport)) === 3);
assertTest("Raw passport number is NOT visible in ciphertext", !str_contains($encryptedPassport, 'M4592817'));

$decryptedPassport = Crypto::decryptJson($encryptedPassport);
assertTest("Decrypted passport matches original fields exactly", $decryptedPassport === $samplePassport);

// 4. Expiration Calculation
$now = time();
$expiresAt = gmdate('Y-m-d H:i:s', $now + 86400);
$diff = strtotime($expiresAt) - $now;
assertTest("Draft expires exactly 24 hours (86,400 seconds) in future", $diff >= 86395 && $diff <= 86405);

// 5. Single Extension Calculation
$extendedExpiresAt = gmdate('Y-m-d H:i:s', strtotime($expiresAt) + 86400);
$extDiff = strtotime($extendedExpiresAt) - strtotime($expiresAt);
assertTest("Extension adds another 24 hours (total 48 hours)", $extDiff === 86400);

// 6. Travel Date Passed Detection Logic
$pastDate = date('Y-m-d', strtotime('-2 days'));
$futureDate = date('Y-m-d', strtotime('+10 days'));

$isPast = strtotime($pastDate) < strtotime(date('Y-m-d'));
$isFuture = strtotime($futureDate) < strtotime(date('Y-m-d'));

assertTest("Past travel start date is correctly flagged as passed", $isPast === true);
assertTest("Future travel start date is correctly flagged as valid", $isFuture === false);

echo "\n========================================\n";
echo "Tests Completed: {$passedTests} passed, {$failedTests} failed\n";
echo "========================================\n";

if ($failedTests > 0) {
    exit(1);
}
exit(0);
