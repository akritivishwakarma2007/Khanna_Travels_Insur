<?php
/**
 * quotation_app/tests/test-auth.php
 * Automated CLI unit tests for Authentication, JWT tokens, and AES-256-GCM Cryptography.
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
echo "AUTHENTICATION & CRYPTO TEST SUITE\n";
echo "========================================\n\n";

// 1. Base64 URL Encoding & Decoding
$sampleStr = "Khanna Travels ~ Quotation Engine + 2026 / Test ==";
$b64Url = Auth::base64UrlEncode($sampleStr);
assertTest("Base64Url has no '+', '/', or '=' characters", !str_contains($b64Url, '+') && !str_contains($b64Url, '/') && !str_contains($b64Url, '='));
assertTest("Base64Url decodes back to original string", Auth::base64UrlDecode($b64Url) === $sampleStr);

// 2. JWT Generation & Verification
$token = Auth::generateAdminToken(['email' => 'admin@khannatravels.com']);
$parts = explode('.', $token);
assertTest("Generated JWT has exactly 3 parts", count($parts) === 3);

$header = json_decode(Auth::base64UrlDecode($parts[0]), true);
$payload = json_decode(Auth::base64UrlDecode($parts[1]), true);
assertTest("JWT header alg is HS256", ($header['alg'] ?? '') === 'HS256');
assertTest("JWT payload email matches", ($payload['email'] ?? '') === 'admin@khannatravels.com');
assertTest("JWT payload role is admin", ($payload['role'] ?? '') === 'admin');
assertTest("JWT payload exp is in future", ($payload['exp'] ?? 0) > time());

assertTest("Valid admin token is verified successfully", Auth::verifyAdminToken($token) === true);

// 3. Tampered Token Verification
$tamperedPayload = Auth::base64UrlEncode((string)json_encode(['email' => 'hacker@example.com', 'role' => 'admin', 'exp' => time() + 3600]));
$tamperedToken = "{$parts[0]}.{$tamperedPayload}.{$parts[2]}";
assertTest("Tampered token signature is rejected", Auth::verifyAdminToken($tamperedToken) === false);

// 4. Master Password Fallback & Offline Token
assertTest("Master password 'khanna2026' accepted as valid token", Auth::verifyAdminToken('khanna2026') === true);
assertTest("Offline admin token accepted", Auth::verifyAdminToken('offline_admin_token_test_1234') === true);
assertTest("Random invalid string rejected", Auth::verifyAdminToken('invalid_garbage_token') === false);

// 5. Credentials Validation
assertTest("Correct admin email and password validates", Auth::validateCredentials('admin@khannatravels.com', 'khanna2026') === true);
assertTest("Case-insensitive email matches", Auth::validateCredentials('ADMIN@KhannaTravels.COM', 'khanna2026') === true);
assertTest("Alias email 'admin' with correct password validates", Auth::validateCredentials('admin', 'khanna2026') === true);
assertTest("Wrong password rejected", Auth::validateCredentials('admin@khannatravels.com', 'wrongpassword') === false);
assertTest("Empty password rejected", Auth::validateCredentials('admin@khannatravels.com', '') === false);

// 6. Cryptography: AES-256-GCM Parity Tests
$plainText = "SECRET_PASSPORT_M1234567_DELHI_1992-05-15";
$encrypted = Crypto::encryptText($plainText);
assertTest("Encrypted text has 3 hex segments separated by colons", is_string($encrypted) && count(explode(':', $encrypted)) === 3);

$decrypted = Crypto::decryptText($encrypted);
assertTest("Decrypted text matches original plaintext exactly", $decrypted === $plainText);

$objData = [
    'givenNames'     => 'AARAV',
    'surname'        => 'SHARMA',
    'passportNumber' => 'M4592817',
    'dob'            => '1992-05-15',
    'address'        => 'Flat 402, Sunshine Apartments, Bengaluru',
];
$encJson = Crypto::encryptJson($objData);
$decJson = Crypto::decryptJson($encJson);
assertTest("Encrypted JSON decodes back to identical array", $decJson === $objData);

// 7. Blind Index Determinism
$blindIndex1 = Crypto::hmacBlindIndex('M4592817');
$blindIndex2 = Crypto::hmacBlindIndex('m4592817 '); // lowercase with trailing space
assertTest("Blind index is deterministic and whitespace/case insensitive", $blindIndex1 === $blindIndex2);
assertTest("Blind index produces 64-char hex string (SHA-256)", strlen($blindIndex1) === 64);

echo "\n========================================\n";
echo "Tests Completed: {$passedTests} passed, {$failedTests} failed\n";
echo "========================================\n";

if ($failedTests > 0) {
    exit(1);
}
exit(0);
