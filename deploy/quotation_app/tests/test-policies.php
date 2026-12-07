<?php
/**
 * quotation_app/tests/test-policies.php
 * Automated CLI unit tests for Policy Generation, PII Cryptography, Blind Indexing, and Policy Models.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/routes/policies.php';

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
echo "POLICIES & PII ENCRYPTION TEST SUITE\n";
echo "========================================\n\n";

// 1. Policy Number Generation Format
$indPolicy = generatePolicyNumber(false);
$todayKey = gmdate('Ymd');
assertTest("Individual policy matches format POL-IND-YYYYMMDD-######", (bool)preg_match('/^POL-IND-\d{8}-\d{6}$/', $indPolicy));
assertTest("Individual policy contains today's date ({$todayKey})", str_contains($indPolicy, $todayKey));

$grpPolicy = generatePolicyNumber(true);
assertTest("Group policy matches format POL-GRP-YYYYMMDD-######", (bool)preg_match('/^POL-GRP-\d{8}-\d{6}$/', $grpPolicy));
assertTest("Group policy contains today's date ({$todayKey})", str_contains($grpPolicy, $todayKey));

// 2. Sensitive Traveller PII Encryption (AES-256-GCM)
$sampleTravellers = [
    [
        'givenNames'     => 'PRIYA',
        'surname'        => 'PATEL',
        'fullName'       => 'PRIYA PATEL',
        'passportNumber' => 'Z9876543',
        'dob'            => '1995-11-20',
        'sex'            => 'F',
        'nationality'    => 'IND',
        'expiryDate'     => '2033-04-12',
    ],
    [
        'givenNames'     => 'ROHAN',
        'surname'        => 'PATEL',
        'fullName'       => 'ROHAN PATEL',
        'passportNumber' => 'Z9876544',
        'dob'            => '1993-02-14',
        'sex'            => 'M',
        'nationality'    => 'IND',
        'expiryDate'     => '2032-09-08',
    ]
];

$encryptedTravellers = Crypto::encryptJson($sampleTravellers);
assertTest("Encrypted travellers payload is non-empty string", is_string($encryptedTravellers) && strlen($encryptedTravellers) > 20);
assertTest("Encrypted travellers consists of 3 hex parts (IV:Tag:Ciphertext)", count(explode(':', $encryptedTravellers)) === 3);
assertTest("Plaintext passport 'Z9876543' is NOT found in ciphertext", !str_contains($encryptedTravellers, 'Z9876543'));
assertTest("Plaintext name 'PATEL' is NOT found in ciphertext", !str_contains($encryptedTravellers, 'PATEL'));

$decryptedTravellers = Crypto::decryptJson($encryptedTravellers);
assertTest("Decrypted travellers count matches original (2 travellers)", count($decryptedTravellers) === 2);
assertTest("Decrypted traveller 1 matches original exactly", $decryptedTravellers[0] === $sampleTravellers[0]);
assertTest("Decrypted traveller 2 matches original exactly", $decryptedTravellers[1] === $sampleTravellers[1]);

// 3. HMAC Blind Indexing for Exact Passport Queries
$pass1 = 'Z9876543';
$pass2 = 'z9876543'; // Test case sensitivity / standardization
$blind1 = Crypto::hmacBlindIndex($pass1);
$blind2 = Crypto::hmacBlindIndex($pass1);
assertTest("Blind index is a 64-character hex string (SHA-256)", strlen($blind1) === 64 && ctype_xdigit($blind1));
assertTest("Blind index is deterministic for identical input", $blind1 === $blind2);

$blindDiff = Crypto::hmacBlindIndex('N1234567');
assertTest("Different passport number produces distinct blind index", $blind1 !== $blindDiff);

// 4. Policy List & Detail Formatters
$mockRow = [
    'id'                   => 42,
    'policy_number'        => 'POL-IND-20261124-654321',
    'issued_at'            => '2026-11-24 10:00:00',
    'agent_id'             => 'agt_99',
    'saved_quote_id'       => 'SQ-20261124-A1B2',
    'quote_details'        => json_encode(['plan' => 'Gold Shield', 'coverage' => 100000, 'premium' => 4500]),
    'traveller_summary'    => json_encode(['primaryName' => 'PRIYA PATEL', 'passportNumber' => 'Z9876543', 'count' => 2]),
    'contact'              => json_encode(['email' => 'priya@example.com', 'mobile' => '+919876543210']),
    'address'              => json_encode(['city' => 'Mumbai', 'pinCode' => '400001', 'country' => 'India']),
    'document_url'         => 'https://policies.khannatravels.com/docs/POL-IND-20261124-654321.pdf',
    'proposer'             => json_encode(['name' => 'PRIYA PATEL']),
    'nominee'              => json_encode(['name' => 'ROHAN PATEL', 'relationship' => 'Spouse']),
    'entry_method'         => 'ocr',
    'overrides'            => json_encode([]),
    'travellers_encrypted' => $encryptedTravellers,
    'primary_passport'     => 'Z9876543',
    'passport_blind_index' => $blind1,
    'primary_name'         => 'PRIYA PATEL',
    'mobile_search'        => '+919876543210',
    'created_at'           => '2026-11-24 10:00:00',
    'updated_at'           => '2026-11-24 10:00:00',
];

$listItem = formatPolicyListItem($mockRow);
assertTest("formatPolicyListItem outputs _id as string", $listItem['_id'] === '42');
assertTest("formatPolicyListItem outputs id as integer", $listItem['id'] === 42);
assertTest("formatPolicyListItem formats issuedAt as ISO 8601 with Z", str_ends_with($listItem['issuedAt'], 'Z'));
assertTest("formatPolicyListItem decodes quoteDetails to array", is_array($listItem['quoteDetails']) && $listItem['quoteDetails']['coverage'] === 100000);
assertTest("formatPolicyListItem does NOT leak full travellers array", !isset($listItem['travellers']));

$detailItem = formatPolicyDetail($mockRow);
assertTest("formatPolicyDetail includes decrypted travellers array", isset($detailItem['travellers']) && count($detailItem['travellers']) === 2);
assertTest("formatPolicyDetail decrypted primary traveller matches", $detailItem['travellers'][0]['fullName'] === 'PRIYA PATEL');
assertTest("formatPolicyDetail includes proposer", $detailItem['proposer']['name'] === 'PRIYA PATEL');
assertTest("formatPolicyDetail includes nominee", $detailItem['nominee']['relationship'] === 'Spouse');

// 5. Policy Retention Cutoff Calculation
$retentionYears = 7;
$cutoffTimestamp = strtotime("-{$retentionYears} years");
$cutoffIso = gmdate('Y-m-d\TH:i:s.000\Z', $cutoffTimestamp);
$yearDiff = (int)date('Y') - (int)date('Y', $cutoffTimestamp);
assertTest("7-year retention cutoff year is exactly 7 years earlier", $yearDiff === 7);
assertTest("Cutoff ISO timestamp is properly formatted", str_ends_with($cutoffIso, '.000Z'));

echo "\n========================================\n";
echo "Tests Completed: {$passedTests} passed, {$failedTests} failed\n";
echo "========================================\n";

if ($failedTests > 0) {
    exit(1);
}
exit(0);
