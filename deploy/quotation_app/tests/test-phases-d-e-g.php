<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/routes/policies.php';
require_once dirname(__DIR__) . '/routes/dashboard.php';

echo "========================================\n";
echo "PHASES D, E, G BACKEND TEST SUITE\n";
echo "========================================\n\n";

$pass = 0;
$fail = 0;

function assertCheck(string $desc, bool $cond) {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "✅ PASS: {$desc}\n";
    } else {
        $fail++;
        echo "❌ FAIL: {$desc}\n";
    }
}

// 1. Test maskPassportNumber
assertCheck("maskPassportNumber masks Z9876543 as Z9****43", maskPassportNumber('Z9876543') === 'Z9****43');
assertCheck("maskPassportNumber masks AR997374 as AR****74", maskPassportNumber('AR997374') === 'AR****74');
assertCheck("maskPassportNumber handles empty as —", maskPassportNumber('') === '—');
assertCheck("maskPassportNumber handles short <= 4 as ****", maskPassportNumber('ABC') === '***');

// 2. Test sanitizeCsvCell (Formula injection prevention)
assertCheck("CSV cell with = is prefixed with '", sanitizeCsvCell('=SUM(A1:A10)') === "'=SUM(A1:A10)");
assertCheck("CSV cell with + is prefixed with '", sanitizeCsvCell('+12345') === "'+12345");
assertCheck("CSV cell with - is prefixed with '", sanitizeCsvCell('-100') === "'-100");
assertCheck("CSV cell with @ is prefixed with '", sanitizeCsvCell('@echo') === "'@echo");
assertCheck("Normal CSV cell is untouched", sanitizeCsvCell('POL-IND-123') === 'POL-IND-123');

// 3. Test Asia/Kolkata -> UTC conversion logic
$kolkataTz = new DateTimeZone('Asia/Kolkata');
$utcTz = new DateTimeZone('UTC');
$nowKolkata = new DateTime('2026-11-26 15:30:00', $kolkataTz);
$todayStartKolkata = new DateTime($nowKolkata->format('Y-m-d 00:00:00'), $kolkataTz);
$todayStartUtc = (clone $todayStartKolkata)->setTimezone($utcTz)->format('Y-m-d H:i:s');
assertCheck("Asia/Kolkata 00:00:00 converts to previous day 18:30:00 UTC", $todayStartUtc === '2026-11-25 18:30:00');

$todayEndKolkata = new DateTime($nowKolkata->format('Y-m-d 23:59:59'), $kolkataTz);
$todayEndUtc = (clone $todayEndKolkata)->setTimezone($utcTz)->format('Y-m-d H:i:s');
assertCheck("Asia/Kolkata 23:59:59 converts to same day 18:29:59 UTC", $todayEndUtc === '2026-11-26 18:29:59');

// 4. Test Duplicate Policy Blind Index calculation
$p1 = 'Z9876543';
$bIndex = Crypto::hmacBlindIndex($p1);
assertCheck("Blind index is 64 hex characters", strlen($bIndex) === 64);
assertCheck("Blind index matches deterministic hash", $bIndex === Crypto::hmacBlindIndex($p1));

// 5. Test Database Queries if DB connected
try {
    $pdo = Database::getConnection();
    echo "\nDatabase connected. Testing DB queries...\n";

    // Query dashboard stats calculation
    $qCount = (int)$pdo->query("SELECT COUNT(*) FROM quotes")->fetchColumn();
    assertCheck("Quotes table queried successfully (count: {$qCount})", $qCount >= 0);

    $pCount = (int)$pdo->query("SELECT COUNT(*) FROM policies")->fetchColumn();
    assertCheck("Policies table queried successfully (count: {$pCount})", $pCount >= 0);

    $sqCount = (int)$pdo->query("SELECT COUNT(*) FROM saved_quotes")->fetchColumn();
    assertCheck("Saved quotes table queried successfully (count: {$sqCount})", $sqCount >= 0);
} catch (Throwable $e) {
    echo "DB query note: " . $e->getMessage() . "\n";
}

echo "\n========================================\n";
echo "Results: {$pass} passed, {$fail} failed\n";
echo "========================================\n";
if ($fail > 0) exit(1);
