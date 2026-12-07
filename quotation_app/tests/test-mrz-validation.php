<?php
/**
 * quotation_app/tests/test-mrz-validation.php
 * Automated CLI unit tests for ICAO 9303 TD3 MRZ Checksums, Group Grid Validation & Expiry Rules.
 * Exact parity with server/test-mrz-validation.js.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Services\OCR\MrzReader;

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

echo "\n--- ICAO 9303 TD3 MRZ CHECK DIGIT & VALIDATION SUITE ---\n";

// Test 1: ICAO 9303 7-3-1 weight check digit math
// Sample: Passport number "M4592817<"
// 'M' (22)*7=154 + '4'*3=12 + '5'*1=5 + '9'*7=63 + '2'*3=6 + '8'*1=8 + '1'*7=7 + '7'*3=21 + '<'*1=0
// Sum = 154 + 12 + 5 + 63 + 6 + 8 + 7 + 21 + 0 = 276
// 276 % 10 = 6
$cd1 = MrzReader::calculateCheckDigit('M4592817<');
assertTest($cd1 === 6, "Check digit for M4592817< is 6 (got {$cd1})");

// Test 2: DOB "920515" (15 May 1992)
// '9'*7=63 + '2'*3=6 + '0'*1=0 + '5'*7=35 + '1'*3=3 + '5'*1=5
// Sum = 63 + 6 + 0 + 35 + 3 + 5 = 112
// 112 % 10 = 2
$cdDob = MrzReader::calculateCheckDigit('920515');
assertTest($cdDob === 2, "Check digit for DOB 920515 is 2 (got {$cdDob})");

// Test 3: Expiry "320514" (14 May 2032)
// '3'*7=21 + '2'*3=6 + '0'*1=0 + '5'*7=35 + '1'*3=3 + '4'*1=4
// Sum = 21 + 6 + 0 + 35 + 3 + 4 = 69
// 69 % 10 = 9
$cdExp = MrzReader::calculateCheckDigit('320514');
assertTest($cdExp === 9, "Check digit for Expiry 320514 is 9 (got {$cdExp})");

// Test 4: verifyCheckDigit handles both numbers and filler '<'
assertTest(MrzReader::verifyCheckDigit('<<<<<<<<<<<<<<', '<') === true, 'verifyCheckDigit handles empty filler correctly');
assertTest(MrzReader::verifyCheckDigit('M4592817<', 6) === true, 'verifyCheckDigit confirms valid check digit');
assertTest(MrzReader::verifyCheckDigit('M4592817<', 5) === false, 'verifyCheckDigit rejects invalid check digit');

// Test 5: Full MRZ generation and parsing
$mockMrz = MrzReader::generateMrzTd3([
    'surname'        => 'SHARMA',
    'givenNames'     => 'AARAV',
    'passportNumber' => 'M4592817',
    'nationality'    => 'IND',
    'dob'            => '1992-05-15',
    'sex'            => 'M',
    'expiryDate'     => '2032-05-14',
]);

assertTest(strlen($mockMrz['line1']) === 44, 'MRZ Line 1 is exactly 44 characters');
assertTest(strlen($mockMrz['line2']) === 44, 'MRZ Line 2 is exactly 44 characters');

$validationRes = MrzReader::validateMrzTd3($mockMrz['line1'], $mockMrz['line2']);
assertTest($validationRes['valid'] === true, 'Generated TD3 MRZ passes all 5 check digit tests');
assertTest(($validationRes['fields']['passportNumber'] ?? '') === 'M4592817', 'Parsed passport number matches');
assertTest(($validationRes['fields']['dob'] ?? '') === '1992-05-15', 'Parsed DOB matches');
assertTest(($validationRes['fields']['expiryDate'] ?? '') === '2032-05-14', 'Parsed expiry date matches');
assertTest(($validationRes['fields']['sex'] ?? '') === 'M', 'Parsed sex matches');

// Test 6: MRZ Tamper detection
$tamperedLine2 = substr($mockMrz['line2'], 0, 9) . '9' . substr($mockMrz['line2'], 10); // corrupt passport CD
$tamperedRes = MrzReader::validateMrzTd3($mockMrz['line1'], $tamperedLine2);
assertTest($tamperedRes['valid'] === false, 'Corrupted MRZ check digit is correctly caught');

// Test 7: Name matching with punctuation & case insensitivity
assertTest(MrzReader::checkNameMatch('Aarav Sharma', 'SHARMA, AARAV') === true, 'Name matcher handles case and reversed order');
assertTest(MrzReader::checkNameMatch('Aarav  Sharma', 'Aarav-Sharma') === true, 'Name matcher handles punctuation and spaces');
assertTest(MrzReader::checkNameMatch('Aarav Sharma', 'Rohan Sharma') === false, 'Name matcher rejects different names');

// Test 8: Passport validity logic vs trip dates
$validCheck = MrzReader::checkPassportValidity('2032-05-14', '2026-12-15', 3);
assertTest($validCheck['validPastTripEnd'] === true && $validCheck['validWithMargin'] === true, 'Passport valid well past margin');

$expiredCheck = MrzReader::checkPassportValidity('2026-12-10', '2026-12-24', 3);
assertTest($expiredCheck['validPastTripEnd'] === false, 'Passport expiring before trip end date is flagged');

$marginWarningCheck = MrzReader::checkPassportValidity('2027-01-10', '2026-12-24', 3);
assertTest($marginWarningCheck['validPastTripEnd'] === true && $marginWarningCheck['validWithMargin'] === false, 'Passport within 3-month margin is flagged for warning');

// Test 9: Row validation rules simulation
echo "\n--- ROW VALIDATION RULES TESTS ---\n";

function validateRowSim(array $row, array $allRows, string $tripEnd = '2026-12-24'): array {
    $errors = [];
    $warnings = [];

    // Required checks (surname is optional if empty on passport)
    foreach (['givenNames', 'passportNumber', 'sex', 'dob', 'expiryDate'] as $req) {
        if (empty($row[$req])) {
            $errors[$req] = "{$req} is required";
        }
    }

    // Duplicate passport
    if (!empty($row['passportNumber'])) {
        $dupes = array_filter($allRows, function ($r) use ($row) {
            return strtoupper($r['passportNumber'] ?? '') === strtoupper($row['passportNumber']);
        });
        if (count($dupes) > 1) {
            $errors['passportNumber'] = 'Duplicate passport number in group';
        }
    }

    // Future DOB
    if (!empty($row['dob']) && $row['dob'] > '2026-11-13') {
        $errors['dob'] = 'DOB cannot be in the future';
    }

    // Expiry before trip end
    if (!empty($row['expiryDate']) && $row['expiryDate'] < $tripEnd) {
        $errors['expiryDate'] = 'Expires before trip end date';
    }

    // Low confidence
    if (!empty($row['lowConfidence']) && is_array($row['lowConfidence'])) {
        foreach ($row['lowConfidence'] as $field) {
            $warnings[$field] = 'Low OCR confidence';
        }
    }

    // Missing optional vs non-optional
    if (empty($row['placeOfBirth'])) $warnings['placeOfBirth'] = 'Not captured';
    if (empty($row['address'])) $warnings['address'] = 'Add in address step';

    return ['errors' => $errors, 'warnings' => $warnings, 'valid' => count($errors) === 0];
}

$rowA = [
    'givenNames'     => 'Aarav',
    'surname'        => 'Sharma',
    'passportNumber' => 'M4592817',
    'sex'            => 'M',
    'dob'            => '1992-05-15',
    'expiryDate'     => '2032-05-14',
    'placeOfBirth'   => 'Delhi',
    'address'        => '42 MG Road',
    'lowConfidence'  => [],
];

$rowB_dupe = [
    'givenNames'     => 'Rohan',
    'surname'        => 'Verma',
    'passportNumber' => 'M4592817', // DUPLICATE OF A
    'sex'            => 'M',
    'dob'            => '1988-11-20',
    'expiryDate'     => '2030-01-01',
    'placeOfBirth'   => 'Delhi',
    'address'        => 'Flat 12',
    'lowConfidence'  => [],
];

$resA = validateRowSim($rowA, [$rowA, $rowB_dupe]);
$resB = validateRowSim($rowB_dupe, [$rowA, $rowB_dupe]);
assertTest(($resA['errors']['passportNumber'] ?? '') === 'Duplicate passport number in group', 'Duplicate passport caught on Row A');
assertTest(($resB['errors']['passportNumber'] ?? '') === 'Duplicate passport number in group', 'Duplicate passport caught on Row B');

// Empty surname is valid (no error)
$rowEmptySurname = array_merge($rowA, ['surname' => '']);
$resSur = validateRowSim($rowEmptySurname, [$rowEmptySurname]);
assertTest(!isset($resSur['errors']['surname']), 'Empty surname on passport is valid with no error');

// Missing required givenNames
$rowMissingReq = array_merge($rowA, ['givenNames' => '']);
$resReq = validateRowSim($rowMissingReq, [$rowMissingReq]);
assertTest(isset($resReq['errors']['givenNames']), 'Missing required givenNames is flagged as Red error');

// Expired passport
$rowExpired = array_merge($rowA, ['expiryDate' => '2026-12-10']);
$resExp = validateRowSim($rowExpired, [$rowExpired]);
assertTest(($resExp['errors']['expiryDate'] ?? '') === 'Expires before trip end date', 'Expiring passport is flagged as Red error');

// Father/Mother/Spouse optional check (blank is normal)
$rowWithBlanks = array_merge($rowA, ['fatherName' => '', 'motherName' => '', 'spouseName' => '']);
$resBlanks = validateRowSim($rowWithBlanks, [$rowWithBlanks]);
assertTest(!isset($resBlanks['errors']['fatherName']) && !isset($resBlanks['warnings']['fatherName']), 'Blank fatherName is allowed with NO errors or warnings');

echo "\n========================================\n";
echo "Tests Completed: {$passedTests} passed, {$failedTests} failed\n";
echo "========================================\n";

if ($failedTests > 0) {
    exit(1);
}
exit(0);
