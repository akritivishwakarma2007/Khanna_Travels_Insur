<?php
/**
 * quotation_app/tests/send_test_email.php
 * CLI smoke-test script to verify PHPMailer + SMTP TLS configuration and redesigned templates.
 *
 * Usage:
 *   php quotation_app/tests/send_test_email.php <recipient-email>
 *   php quotation_app/tests/send_test_email.php <recipient-email> --variant=customer --type=health --days=1
 *   php quotation_app/tests/send_test_email.php <recipient-email> --variant=care --type=vehicle --days=7 --status=failed
 *
 * Options:
 *   --variant=test|customer|care                (default: test)
 *   --type=vehicle|health                       (default: vehicle)
 *   --days=<int>                                (default: 30)
 *   --status=sent|not_sent_no_consent|failed    (default: sent, for --variant=care)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Forbidden: CLI execution only.\n";
    exit(1);
}

$recipient = '';
$variant = 'test';
$type = 'vehicle';
$days = 30;
$status = 'sent';

for ($i = 1; $i < $argc; $i++) {
    $arg = trim((string)$argv[$i]);
    if ($arg === '') {
        continue;
    }
    if (str_starts_with($arg, '--variant=')) {
        $variant = strtolower(trim(substr($arg, 10)));
    } elseif (str_starts_with($arg, '--type=')) {
        $type = strtolower(trim(substr($arg, 7)));
    } elseif (str_starts_with($arg, '--days=')) {
        $days = (int)substr($arg, 7);
    } elseif (str_starts_with($arg, '--status=')) {
        $status = strtolower(trim(substr($arg, 9)));
    } elseif (!str_starts_with($arg, '--') && $recipient === '') {
        $recipient = $arg;
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        exit(1);
    }
}

if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php quotation_app/tests/send_test_email.php <recipient-email> [--variant=test|customer|care] [--type=vehicle|health] [--days=30] [--status=sent|not_sent_no_consent|failed]\n");
    exit(1);
}

if (!in_array($variant, ['test', 'customer', 'care'], true)) {
    fwrite(STDERR, "Error: --variant must be one of: test, customer, care.\n");
    exit(1);
}
if (!in_array($type, ['vehicle', 'health'], true)) {
    fwrite(STDERR, "Error: --type must be vehicle or health.\n");
    exit(1);
}
if (!in_array($status, ['sent', 'not_sent_no_consent', 'failed'], true)) {
    fwrite(STDERR, "Error: --status must be sent, not_sent_no_consent, or failed.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

$cfg = MailService::getConfig();
echo "Mail config -> host: " . ($cfg['host'] !== '' ? $cfg['host'] : '(not set)')
    . ", port: {$cfg['port']}, secure: {$cfg['secure']}, dry_run: " . ($cfg['dry_run'] ? 'true' : 'false')
    . ", variant: {$variant}\n";

if ($variant === 'test') {
    $result = ReminderService::sendTestEmailTo($recipient);
} else {
    $profile = ReminderService::getAgencyProfile();
    $careEmail = ($profile['email'] ?? '') !== '' ? $profile['email'] : $cfg['customer_care'];
    $istToday = new DateTimeImmutable(ReminderService::getTodayIST(), new DateTimeZone('Asia/Kolkata'));
    $expiryStr = $istToday->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');

    $sampleRecord = $type === 'health'
        ? [
            'id'            => 999,
            'type'          => 'health',
            'fullName'      => 'Meera Kapoor',
            'phone'         => '+91 90000 00003',
            'email'         => $recipient,
            'insurer'       => 'Star Health',
            'policyNumber'  => 'FAKE-HLT-11224488',
            'vehicleNumber' => '',
            'expiryDate'    => $expiryStr,
            'notes'         => 'CLI sample test reminder.',
            'details'       => [
                'membersCovered' => [
                    ['name' => 'Meera Kapoor'],
                    ['name' => 'Kabir Kapoor'],
                ],
            ],
        ]
        : [
            'id'            => 998,
            'type'          => 'vehicle',
            'fullName'      => 'Aarav Mehta',
            'phone'         => '+91 90000 00002',
            'email'         => $recipient,
            'insurer'       => 'HDFC Ergo',
            'policyNumber'  => 'FAKE-VEH-98765432',
            'vehicleNumber' => 'MH01XX0001',
            'expiryDate'    => $expiryStr,
            'notes'         => 'CLI sample test reminder.',
            'details'       => [],
        ];

    if ($variant === 'customer') {
        $msg = EmailTemplates::customerReminder($sampleRecord, $days, $profile);
        $ctx = [
            'kind'    => 'customer_cli_test',
            'ref'     => 'cli',
            'replyTo' => $careEmail,
        ];
        if (($profile['email'] ?? '') !== '') {
            $ctx['listUnsubscribe'] = $profile['email'];
        }
    } else {
        $msg = EmailTemplates::careReminder(
            $sampleRecord,
            $days,
            $profile,
            $status,
            $cfg['app_url'] ?? ''
        );
        $ctx = [
            'kind'    => 'care_cli_test',
            'ref'     => 'cli',
            'replyTo' => $careEmail,
        ];
    }

    echo "Subject -> {$msg['subject']}\n";
    $result = MailService::sendMultipart($recipient, $msg['subject'], $msg['html'], $msg['text'], $ctx);
}

if ($result['success']) {
    if ($result['dryRun']) {
        echo "OK (dry_run=true): Skipped network delivery and wrote short log line.\n";
    } else {
        echo "OK: Email sent successfully.\n";
    }
    exit(0);
}

fwrite(STDERR, "FAILED: " . ($result['error'] ?? 'Unknown error') . "\n");
exit(1);
