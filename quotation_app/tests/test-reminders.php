<?php
/**
 * quotation_app/tests/test-reminders.php
 * Automated CLI unit & integration tests for MailService and ReminderService.
 * Runs cleanly without requiring live SMTP credentials or MariaDB.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/routes/insurance.php';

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
echo "PERSONAL INSURANCE REMINDERS TEST SUITE\n";
echo "========================================\n\n";

// 1. Date & IST Calculations
assertTest("formatDateDdMonYyyy formats '2026-12-20' as '20 Dec 2026'", ReminderService::formatDateDdMonYyyy('2026-12-20') === '20 Dec 2026');
assertTest("calculateDaysLeft('2026-12-20', '2026-12-06') === 14", ReminderService::calculateDaysLeft('2026-12-20', '2026-12-06') === 14);
assertTest("calculateDaysLeft('2026-12-20', '2026-12-19') === 1", ReminderService::calculateDaysLeft('2026-12-20', '2026-12-19') === 1);
assertTest("calculateDaysLeft('2026-12-20', '2026-12-20') === 0", ReminderService::calculateDaysLeft('2026-12-20', '2026-12-20') === 0);
assertTest("calculateDaysLeft('2026-12-20', '2026-12-25') === -5", ReminderService::calculateDaysLeft('2026-12-20', '2026-12-25') === -5);

// 2. Relative Days Left Text (Node parity)
assertTest("formatDaysLeftText(14) === 'in 14 days'", ReminderService::formatDaysLeftText(14) === 'in 14 days');
assertTest("formatDaysLeftText(1) === 'in 1 day (tomorrow)'", ReminderService::formatDaysLeftText(1) === 'in 1 day (tomorrow)');
assertTest("formatDaysLeftText(0) === 'today'", ReminderService::formatDaysLeftText(0) === 'today');
assertTest("formatDaysLeftText(-3) === '3 days ago'", ReminderService::formatDaysLeftText(-3) === '3 days ago');

// 3. Exact Email Template Parity with Node.js mailer.js
$vehicleRec = [
    'id'                 => 101,
    'type'               => 'vehicle',
    'fullName'           => 'Rahul Sharma',
    'email'              => 'rahul@example.com',
    'phone'              => '+91 9876543210',
    'policyNumber'       => 'POL-001',
    'insurer'            => 'Tata AIG',
    'vehicleNumber'      => 'MH 12 AB 1234',
    'issueDate'          => '2025-12-21',
    'expiryDate'         => '2026-12-20',
    'notifyCustomerCare' => true,
    'notifyCustomer'     => true,
    'customerConsent'    => true,
];

$careMsg = ReminderService::buildCustomerCareEmail($vehicleRec, 14);
$expectedCareSubject = 'Insurance expiry reminder: Rahul Sharma - Vehicle insurance expires on 20 Dec 2026';
$expectedCareBody = implode("\n", [
    'INSURANCE EXPIRY REMINDER',
    '----------------------------------------',
    'Customer: Rahul Sharma',
    'Insurance type: Vehicle insurance',
    'Expiry date: 20 Dec 2026 (in 14 days)',
    'Policy number: POL-001',
    'Insurer: Tata AIG',
    'Vehicle number: MH 12 AB 1234',
    'Customer email: rahul@example.com',
    'Phone: +91 9876543210',
    '----------------------------------------',
    'Khanna Travels Automation System',
]);
assertTest("Customer Care subject matches Node template", $careMsg['subject'] === $expectedCareSubject);
assertTest("Customer Care body matches Node template byte-for-byte", $careMsg['body'] === $expectedCareBody);

$testProfile = [
    'email'         => 'care@example.com',
    'contactNumber' => '+91 9000000000',
    'address'       => 'Test Address',
];
$custMsg = ReminderService::buildCustomerEmail($vehicleRec, 14, $testProfile);
$expectedCustSubject = 'Your vehicle insurance expires on 20 Dec 2026';
$expectedCustBody = implode("\n", [
    'Dear Rahul Sharma,',
    '',
    'This is a friendly reminder from Khanna Travels that your vehicle insurance policy (POL-001) is due to expire on 20 Dec 2026 (in 14 days).',
    '',
    'To ensure uninterrupted coverage, please reach out to us to renew your policy or compare updated rates:',
    '• Email: care@example.com',
    '• Phone: +91 9000000000',
    '• Address: Test Address',
    '• Website: https://khannatravels.com',
    '',
    'If you do not want these reminders, reply to this email.',
    '',
    'Warm regards,',
    'Khanna Travels Team',
    'Holidays Redefined',
]);
assertTest("Customer subject matches Node template", $custMsg['subject'] === $expectedCustSubject);
assertTest("Customer body matches Node template byte-for-byte", $custMsg['body'] === $expectedCustBody);

// Health record omits Vehicle number line
$healthRec = [
    'type'         => 'health',
    'fullName'     => 'Priya Patel',
    'expiryDate'   => '2026-12-20',
    'policyNumber' => '',
    'insurer'      => '',
    'email'        => '',
    'phone'        => '',
];
$healthCareMsg = ReminderService::buildCustomerCareEmail($healthRec, 1);
assertTest("Health care email uses 'Health insurance' and omits vehicle number", str_contains($healthCareMsg['body'], 'Insurance type: Health insurance') && !str_contains($healthCareMsg['body'], 'Vehicle number:'));
assertTest("Health care email uses fallback labels when optional fields missing", str_contains($healthCareMsg['body'], 'Policy number: Not specified') && str_contains($healthCareMsg['body'], 'Phone: Not provided'));

// 4. MailService Privacy, Dry-Run Logging, and TLS Enforcement
$tmpLog = tempnam(sys_get_temp_dir(), 'mail_test_log_');
$prevErrLog = ini_set('error_log', $tmpLog);

$dryRes = MailService::sendPlainText(
    'secret.customer@example.com',
    'Confidential Subject',
    'Sensitive body text Rahul Sharma',
    [
        'kind'   => 'customer',
        'ref'    => '42',
        'dryRun' => true,
        'config' => ['dry_run' => true],
    ]
);
ini_set('error_log', $prevErrLog !== false ? $prevErrLog : '');
$logContents = (string)file_get_contents($tmpLog);
@unlink($tmpLog);

assertTest("dry_run=true returns success=true and dryRun=true", $dryRes['success'] === true && $dryRes['dryRun'] === true);
assertTest("dry_run log contains short line without recipient email", str_contains($logContents, 'dry_run=true') && !str_contains($logContents, 'secret.customer@example.com'));
assertTest("dry_run log contains NO subject or body text", !str_contains($logContents, 'Confidential Subject') && !str_contains($logContents, 'Sensitive body text'));

$sanitized = MailService::sanitizeError("SMTP Error: Could not deliver to user.pii@domain.com\nBody leaked");
assertTest("sanitizeError redacts email addresses and strips newlines", str_contains($sanitized, '[redacted-email]') && !str_contains($sanitized, 'user.pii@domain.com') && !str_contains($sanitized, "\n"));

// TLS-only validation check
$tlsInvalidThrown = false;
try {
    MailService::resolveTlsEncryption('none');
} catch (InvalidArgumentException) {
    $tlsInvalidThrown = true;
}
assertTest("MailService rejects non-TLS encryption mode ('none')", $tlsInvalidThrown);

// 5. Consent Off Check in sendReminderForRecord (dry-run)
$tmpLog2 = tempnam(sys_get_temp_dir(), 'mail_test_log2_');
$prevErrLog2 = ini_set('error_log', $tmpLog2);
$noConsentRes = ReminderService::sendReminderForRecord([
    'id'                 => 202,
    'type'               => 'health',
    'fullName'           => 'Priya Patel',
    'email'              => 'priya@example.com',
    'expiryDate'         => '2026-12-20',
    'notifyCustomerCare' => true,
    'notifyCustomer'     => true,
    'customerConsent'    => false,
], [
    'dryRun'   => true,
    'todayStr' => '2026-12-06',
    'profile'  => $testProfile,
]);
ini_set('error_log', $prevErrLog2 !== false ? $prevErrLog2 : '');
@unlink($tmpLog2);

assertTest("Customer Care sent when customerConsent is false", $noConsentRes['careSent'] === true);
assertTest("Customer email NOT sent when customerConsent is false", $noConsentRes['customerSent'] === false);
assertTest("Overall sendReminderForRecord success=true when only care email required", $noConsentRes['success'] === true);

// 6. Scheduler Rule & Idempotency Simulation via Mock PDO
class MockInsurancePdo extends PDO {
    public array $rows = [];
    public function __construct(array $rows) {
        $this->rows = $rows;
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $activeRows = array_values(array_filter($this->rows, fn($r) => $r['status'] === 'active'));
        return new MockInsuranceStmt($this, $activeRows, 'select');
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return new MockInsuranceStmt($this, $this->rows, $query);
    }
}

class MockInsuranceStmt extends PDOStatement {
    private MockInsurancePdo $db;
    private array $rows;
    private string $sql;
    public function __construct(MockInsurancePdo $db, array $rows, string $sql) {
        $this->db = $db;
        $this->rows = $rows;
        $this->sql = $sql;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        return $this->rows;
    }
    public function execute(?array $params = null): bool {
        if (str_contains($this->sql, "status = 'expired'")) {
            [$logJson, $id] = $params;
            foreach ($this->db->rows as &$r) {
                if ($r['id'] === $id && $r['status'] === 'active') {
                    $r['status'] = 'expired';
                    $r['log'] = $logJson;
                }
            }
        } elseif (str_contains($this->sql, 'SET reminders_sent = ?')) {
            [$sentJson, $logJson, $id] = $params;
            foreach ($this->db->rows as &$r) {
                if ($r['id'] === $id && $r['status'] === 'active') {
                    $r['reminders_sent'] = $sentJson;
                    $r['log'] = $logJson;
                }
            }
        } elseif (str_contains($this->sql, 'SET log = ?')) {
            [$logJson, $id] = $params;
            foreach ($this->db->rows as &$r) {
                if ($r['id'] === $id) {
                    $r['log'] = $logJson;
                }
            }
        }
        return true;
    }
}

$defaultRemJson = json_encode(array_map(fn($d) => ['daysBefore' => $d, 'enabled' => true], ReminderService::DEFAULT_TIMINGS));
$mockDb = new MockInsurancePdo([
    [
        'id'                   => 1,
        'type'                 => 'vehicle',
        'full_name'            => 'Rahul Sharma',
        'email'                => 'rahul@example.com',
        'phone'                => '+91 9876543210',
        'policy_number'        => 'POL-001',
        'insurer'              => 'Tata AIG',
        'vehicle_number'       => 'MH 12 AB 1234',
        'issue_date'           => '2025-12-21',
        'expiry_date'          => '2026-12-20',
        'reminders'            => $defaultRemJson,
        'notify_customer_care' => 1,
        'notify_customer'      => 1,
        'customer_consent'     => 1,
        'notes'                => '',
        'documents'            => '[]',
        'status'               => 'active',
        'reminders_sent'       => '[]',
        'log'                  => '[]',
        'created_by'           => 'admin',
        'created_at'           => '2026-12-01 00:00:00',
        'updated_at'           => '2026-12-01 00:00:00',
    ],
    [
        'id'                   => 2,
        'type'                 => 'health',
        'full_name'            => 'Amit Kumar',
        'email'                => 'amit@example.com',
        'phone'                => '',
        'policy_number'        => 'POL-003',
        'insurer'              => '',
        'vehicle_number'       => '',
        'issue_date'           => '2025-11-20',
        'expiry_date'          => '2026-11-20',
        'reminders'            => $defaultRemJson,
        'notify_customer_care' => 1,
        'notify_customer'      => 0,
        'customer_consent'     => 0,
        'notes'                => '',
        'documents'            => '[]',
        'status'               => 'active',
        'reminders_sent'       => '[]',
        'log'                  => '[]',
        'created_by'           => 'admin',
        'created_at'           => '2026-12-01 00:00:00',
        'updated_at'           => '2026-12-01 00:00:00',
    ],
]);

$tmpLog3 = tempnam(sys_get_temp_dir(), 'mail_test_log3_');
$prevErrLog3 = ini_set('error_log', $tmpLog3);
$run1 = ReminderService::processReminders($mockDb, [
    'fakeToday' => '2026-12-06',
    'dryRun'    => true,
    'profile'   => $testProfile,
]);
$run2 = ReminderService::processReminders($mockDb, [
    'fakeToday' => '2026-12-06',
    'dryRun'    => true,
    'profile'   => $testProfile,
]);
ini_set('error_log', $prevErrLog3 !== false ? $prevErrLog3 : '');
@unlink($tmpLog3);

$sentAfterRun1 = array_map(fn($x) => (int)$x['daysBefore'], json_decode($mockDb->rows[0]['reminders_sent'], true));
assertTest("Run 1 on 2026-12-06 sends 1 set and expires 1 overdue record", $run1['totalProcessed'] === 2 && $run1['remindersSent'] === 1 && $run1['expiredCount'] === 1 && $run1['errors'] === 0);
assertTest("Run 1 marks due timings [30, 14] as sent", $sentAfterRun1 === [30, 14]);
assertTest("Overdue record #2 marked expired", $mockDb->rows[1]['status'] === 'expired');
assertTest("Run 2 on same day sends 0 duplicate reminders (idempotent)", $run2['totalProcessed'] === 1 && $run2['remindersSent'] === 0);

// 7. Failure Retry Check: unconfigured live SMTP (dryRun=false) does NOT mark remindersSent
$mockFailDb = new MockInsurancePdo([
    [
        'id'                   => 3,
        'type'                 => 'vehicle',
        'full_name'            => 'Retry Test',
        'email'                => '',
        'phone'                => '',
        'policy_number'        => 'POL-RETRY',
        'insurer'              => '',
        'vehicle_number'       => '',
        'issue_date'           => '2025-12-21',
        'expiry_date'          => '2026-12-20',
        'reminders'            => $defaultRemJson,
        'notify_customer_care' => 1,
        'notify_customer'      => 0,
        'customer_consent'     => 0,
        'notes'                => '',
        'documents'            => '[]',
        'status'               => 'active',
        'reminders_sent'       => '[]',
        'log'                  => '[]',
        'created_by'           => 'admin',
        'created_at'           => '2026-12-01 00:00:00',
        'updated_at'           => '2026-12-01 00:00:00',
    ],
]);

$tmpLog4 = tempnam(sys_get_temp_dir(), 'mail_test_log4_');
$prevErrLog4 = ini_set('error_log', $tmpLog4);
$failRun = ReminderService::processReminders($mockFailDb, [
    'fakeToday' => '2026-12-06',
    'dryRun'    => false,
    'profile'   => $testProfile,
    'config'    => ['host' => '', 'username' => '', 'password' => '', 'dry_run' => false],
]);
ini_set('error_log', $prevErrLog4 !== false ? $prevErrLog4 : '');
@unlink($tmpLog4);

assertTest("Failed SMTP send increments errors count", $failRun['errors'] === 1 && $failRun['remindersSent'] === 0);
assertTest("Failed SMTP send leaves reminders_sent empty for retry", $mockFailDb->rows[0]['reminders_sent'] === '[]');

// 8. Check default reminder normalization helper in insurance.php
$norm = normalizeInsuranceReminders(null);
assertTest("normalizeInsuranceReminders(null) returns 5 default timings [30,14,7,3,1]", count($norm) === 5 && $norm[0]['daysBefore'] === 30 && $norm[4]['daysBefore'] === 1);

echo "\n========================================\n";
echo "Tests Completed: {$passedTests} passed, {$failedTests} failed (Total: {$totalTests})\n";
echo "========================================\n";

exit($failedTests > 0 ? 1 : 0);
