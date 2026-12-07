<?php
/**
 * quotation_app/tests/test-ocr-normalizer.php
 * Automated CLI unit tests for Passport OCR Normalizer, Side Merger & AZAPI Response Mapper.
 * Exact parity with server/test-ocr-normalizer.js.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Services\OCR\Normalizer;
use Services\OCR\OcrService;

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

echo "\n--- OCR NORMALIZER UNIT TESTS ---\n";

// 1. Date normalization across all required formats
assertTest(Normalizer::normalizeDate('1990-04-14') === '1990-04-14', 'normalizeDate handles YYYY-MM-DD');
assertTest(Normalizer::normalizeDate('14/04/1990') === '1990-04-14', 'normalizeDate handles DD/MM/YYYY');
assertTest(Normalizer::normalizeDate('14-04-1990') === '1990-04-14', 'normalizeDate handles DD-MM-YYYY');
assertTest(Normalizer::normalizeDate('14.04.1990') === '1990-04-14', 'normalizeDate handles DD.MM.YYYY');
assertTest(Normalizer::normalizeDate('14 APR 1990') === '1990-04-14', 'normalizeDate handles "14 APR 1990"');
assertTest(Normalizer::normalizeDate('14/APR/1990') === '1990-04-14', 'normalizeDate handles "14/APR/1990"');
assertTest(Normalizer::normalizeDate('14-APR-1990') === '1990-04-14', 'normalizeDate handles "14-APR-1990"');
assertTest(Normalizer::normalizeDate('APR 14 1990') === '1990-04-14', 'normalizeDate handles "APR 14 1990"');
assertTest(Normalizer::normalizeDate('invalid date string') === null, 'normalizeDate returns null for invalid input');
assertTest(Normalizer::normalizeDate(null) === null, 'normalizeDate returns null for null/undefined');

// 2. Sex normalization
assertTest(Normalizer::normalizeSex('FEMALE') === 'F', 'normalizeSex maps FEMALE -> F');
assertTest(Normalizer::normalizeSex('f') === 'F', 'normalizeSex maps f -> F');
assertTest(Normalizer::normalizeSex('MALE') === 'M', 'normalizeSex maps MALE -> M');
assertTest(Normalizer::normalizeSex('m') === 'M', 'normalizeSex maps m -> M');
assertTest(Normalizer::normalizeSex('X') === 'X', 'normalizeSex maps X -> X');
assertTest(Normalizer::normalizeSex('T') === 'X', 'normalizeSex maps T -> X');
assertTest(Normalizer::normalizeSex('<') === 'X', 'normalizeSex maps < -> X');
assertTest(Normalizer::normalizeSex('unknown') === null, 'normalizeSex returns null for unrecognized values');

// 3. String & text cleanup
assertTest(Normalizer::normalizePassportNumber(' M 459 2817 ') === 'M4592817', 'normalizePassportNumber strips internal spaces');
assertTest(Normalizer::normalizePassportNumber('null') === null, 'normalizePassportNumber strips literal string "null"');
assertTest(Normalizer::normalizeUpper('  aarav   kumar  ') === 'AARAV KUMAR', 'normalizeUpper trims and collapses spaces to uppercase');
assertTest(Normalizer::normalizeUpper('null') === null, 'normalizeUpper converts string "null" to null');
assertTest(Normalizer::normalizeUpper('undefined') === null, 'normalizeUpper converts string "undefined" to null');
assertTest(Normalizer::normalizeAddress('  42 MG Road, Flat 3B  ') === '42 MG Road, Flat 3B', 'normalizeAddress preserves original case');
assertTest(Normalizer::normalizeAddress('null') === null, 'normalizeAddress converts string "null" to null');
assertTest(Normalizer::normalizeDate('null') === null, 'normalizeDate converts string "null" to null');

// 4. MRZ cleanup & validation
$rawMrzWithChevrons = [
    'P«INDSHARMA««AARAV««««««««««««««««««««««««««',
    'M4592817<6IND9205152M3205149<<<<<<<<<<<<<<<4',
];
$cleanedMrz = Normalizer::normalizeMrz($rawMrzWithChevrons);
assertTest($cleanedMrz !== null && count($cleanedMrz) === 2, 'normalizeMrz accepts array of 2 lines');
assertTest(str_contains($cleanedMrz[0], '<') && !str_contains($cleanedMrz[0], '«'), 'normalizeMrz converts french chevrons « to <');
assertTest(Normalizer::normalizeMrz('Short line') === null, 'normalizeMrz rejects short lines');
assertTest(Normalizer::normalizeMrz(null) === null, 'normalizeMrz returns null for missing MRZ');

// 5. Full normalize contract
$testRaw = [
    'givenNames'     => '  aarav  ',
    'surname'        => ' sharma ',
    'passportNumber' => 'm459 2817',
    'nationality'    => ' ind ',
    'sex'            => 'male',
    'dob'            => '15/MAY/1992',
    'placeOfBirth'   => 'delhi',
    'issueDate'      => '15-05-2022',
    'expiryDate'     => '14.05.2032',
    'mrz'            => ['P<INDSHARMA<<AARAV<<<<<<<<<<<<<<<<<<<<<<<<<<', 'M4592817<6IND9205152M3205149<<<<<<<<<<<<<<<4'],
    'lowConfidence'  => ['placeOfBirth', 'nonExistentField', 'address'], // address is null, so should be filtered out
];

$normalized = Normalizer::normalize($testRaw);
$expectedKeys = [
    'givenNames', 'surname', 'passportNumber', 'nationality', 'countryCode',
    'sex', 'dob', 'placeOfBirth', 'placeOfIssue', 'issueDate', 'expiryDate',
    'fatherName', 'motherName', 'spouseName', 'address', 'pin', 'fileNumber',
    'issuingCountry', 'mrz', 'lowConfidence',
];

$allKeysPresent = true;
foreach ($expectedKeys as $k) {
    if (!array_key_exists($k, $normalized)) {
        $allKeysPresent = false;
        break;
    }
}
assertTest($allKeysPresent, 'All normalized schema keys are present in output');

assertTest($normalized['givenNames'] === 'AARAV', 'givenNames normalized to uppercase');
assertTest($normalized['sex'] === 'M', 'sex normalized to M');
assertTest($normalized['dob'] === '1992-05-15', 'dob normalized to YYYY-MM-DD');
assertTest($normalized['fatherName'] === null, 'Uncaptured fields strictly evaluate to null (not empty string)');
assertTest($normalized['address'] === null, 'Unprovided address is null');
assertTest(in_array('placeOfBirth', $normalized['lowConfidence'], true), 'Valid lowConfidence key with value is retained');
assertTest(!in_array('address', $normalized['lowConfidence'], true), 'lowConfidence key whose value is null is dropped');
assertTest(!in_array('nonExistentField', $normalized['lowConfidence'], true), 'Invalid lowConfidence key is dropped');

// 6. mergeSides logic
echo "\n--- MERGESIDES TESTS ---\n";
$frontPage = [
    'givenNames'     => 'AARAV',
    'surname'        => 'SHARMA',
    'passportNumber' => 'M4592817',
    'nationality'    => 'IND',
    'sex'            => 'M',
    'dob'            => '1992-05-15',
    'placeOfBirth'   => 'DELHI',
    'fatherName'     => null,
    'address'        => null,
    'mrz'            => ['FRONT_LINE1_OF_44_CHARS_SAMPLE_VALID_AAAA', 'FRONT_LINE2_OF_44_CHARS_SAMPLE_VALID_BBBB'],
    'lowConfidence'  => ['placeOfBirth'],
];

$backPage = [
    'givenNames'    => 'SHOULD_NOT_OVERWRITE',
    'fatherName'    => 'RAJESH SHARMA',
    'motherName'    => 'SUNITA SHARMA',
    'address'       => '42 MG Road, New Delhi',
    'fileNumber'    => 'DL106789',
    'mrz'           => ['BACK_MRZ_LINE_1_WHICH_SHOULD_BE_IGNORED_AA', 'BACK_MRZ_LINE_2_WHICH_SHOULD_BE_IGNORED_BB'],
    'lowConfidence' => ['address'],
];

$merged = Normalizer::mergeSides($frontPage, $backPage);
assertTest($merged['givenNames'] === 'AARAV', 'Front page primary field is preserved');
assertTest($merged['fatherName'] === 'RAJESH SHARMA', 'Back page populates null fatherName');
assertTest($merged['motherName'] === 'SUNITA SHARMA', 'Back page populates null motherName');
assertTest($merged['address'] === '42 MG Road, New Delhi', 'Back page populates null address');
assertTest(str_starts_with($merged['mrz'][0], 'FRONTLINE1'), 'Front page MRZ wins over back page MRZ');
assertTest(in_array('placeOfBirth', $merged['lowConfidence'], true) && in_array('address', $merged['lowConfidence'], true), 'lowConfidence keys from both sides are merged');

// 7. mapOcrResponse centralized mapping tests (AZAPI schema)
echo "\n--- MAP_OCR_RESPONSE UNIT TESTS ---\n";

$sampleAzapiJson = [
    'status' => 'Success',
    'output' => [
        'id_name'         => 'PRIYA VERMA',
        'id_number'       => 'Z9876543',
        'id_country_code' => 'IND',
        'id_nationality'  => 'INDIAN',
        'id_gender'       => 'F',
        'id_dob'          => '20/11/1995',
        'id_doi'          => '10/01/2020',
        'id_doe'          => '09/01/2030',
        'id_address'      => 'Flat 101, Bandra West, Mumbai 400050',
        'id_pin'          => '400050',
        'id_caretaker_name' => 'RAMESH VERMA',
    ]
];

$mapped = OcrService::mapOcrResponse($sampleAzapiJson);
assertTest($mapped['givenNames'] === 'PRIYA VERMA', 'mapOcrResponse puts full id_name into givenNames without guessing split');
assertTest(empty($mapped['surname']), 'mapOcrResponse leaves surname empty when OCR returns only one full-name string');
assertTest(in_array('givenNames', $mapped['lowConfidence'], true) && in_array('surname', $mapped['lowConfidence'], true), 'both givenNames and surname marked orange');
assertTest($mapped['passportNumber'] === 'Z9876543', 'mapOcrResponse maps id_number');
assertTest($mapped['nationality'] === 'IND', 'mapOcrResponse maps nationality');
assertTest($mapped['countryCode'] === 'IND', 'mapOcrResponse maps countryCode');
assertTest($mapped['sex'] === 'F', 'mapOcrResponse maps id_gender');
assertTest($mapped['dob'] === '20/11/1995', 'mapOcrResponse maps id_dob');
assertTest($mapped['issueDate'] === '10/01/2020', 'mapOcrResponse maps id_doi');
assertTest($mapped['expiryDate'] === '09/01/2030', 'mapOcrResponse maps id_doe');
assertTest($mapped['pin'] === '400050', 'mapOcrResponse maps id_pin');
assertTest($mapped['fatherName'] === 'RAMESH VERMA', 'mapOcrResponse maps id_caretaker_name');
assertTest(is_array($mapped['mrz']) && count($mapped['mrz']) === 2, 'mapOcrResponse synthesizes TD3 MRZ lines when not in upstream response');

$normFinal = Normalizer::normalize($mapped);
assertTest($normFinal['dob'] === '1995-11-20', 'normalize converts AZAPI DOB to YYYY-MM-DD');
assertTest($normFinal['issueDate'] === '2020-01-10', 'normalize converts AZAPI issueDate to YYYY-MM-DD');
assertTest($normFinal['expiryDate'] === '2030-01-09', 'normalize converts AZAPI expiryDate to YYYY-MM-DD');
assertTest($normFinal['pin'] === '400050', 'normalize preserves valid 6-digit Indian PIN');

// 8. extractPassport service test (Validation & Error handling)
echo "\n--- EXTRACT_PASSPORT SERVICE TESTS ---\n";
$caughtNoFile = false;
try {
    OcrService::extractPassport([]);
} catch (Throwable $e) {
    $caughtNoFile = str_contains($e->getMessage(), 'Attach the passport photo page');
}
assertTest($caughtNoFile, 'extractPassport raises NO_FILE when front file buffer is missing');

echo "\n========================================\n";
echo "Normalizer & OCR Client Tests: {$passedTests} passed, {$failedTests} failed\n";
echo "========================================\n";

if ($failedTests > 0) {
    exit(1);
}
exit(0);
