<?php
/**
 * quotation_app/tests/test-email-templates.php
 * Automated unit & MIME tests for EmailTemplates, MailService headers/CID, and ReminderService wiring.
 * Runs cleanly without live SMTP connections or MySQL.
 *
 * Run: php quotation_app/tests/test-email-templates.php
 */

declare(strict_types=1);

foreach ([
    getenv('COMPOSER_AUTOLOAD_PATH') ?: null,
    dirname(__DIR__) . '/vendor/autoload.php',
    dirname(__DIR__, 2) . '/vendor/autoload.php',
] as $composerAutoload) {
    if ($composerAutoload && file_exists($composerAutoload)) {
        require_once $composerAutoload;
        break;
    }
}

$cfgFile = dirname(__DIR__) . '/config.php';
$exampleCfgFile = dirname(__DIR__) . '/config.example.php';
if (file_exists($cfgFile)) {
    $GLOBALS['config'] = require $cfgFile;
} elseif (file_exists($exampleCfgFile)) {
    $GLOBALS['config'] = require $exampleCfgFile;
} else {
    $GLOBALS['config'] = ['env' => 'testing', 'mail' => ['dry_run' => true]];
}

require_once dirname(__DIR__) . '/src/Response.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Services/EmailTemplates.php';
require_once dirname(__DIR__) . '/src/Services/MailService.php';
require_once dirname(__DIR__) . '/src/Services/ReminderService.php';

$passed = 0;
$failed = 0;

function check(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

$filledProfile = [
    'contactNumber' => '+91 98200 12345',
    'email'         => 'care@example.invalid',
    'address'       => 'Suite 5, MG Road, Mumbai',
];

$vehicleRec = [
    'id'                   => 42,
    'type'                 => 'vehicle',
    'fullName'             => 'Priya Sharma',
    'phone'                => '+91 99887 76655',
    'email'                => 'priya.sharma@example.invalid',
    'insurer'              => 'HDFC Ergo',
    'policyNumber'         => 'POL-SECRET-88991234',
    'vehicleNumber'        => 'MH02AB1234',
    'expiryDate'           => '2026-12-12',
    'notes'                => 'INTERNAL SECRET VIP NOTE',
    'notifyCustomerCare'   => true,
    'notifyCustomer'       => true,
    'customerConsent'      => true,
];

$healthRec = [
    'id'             => 43,
    'type'           => 'health',
    'fullName'       => 'Meera Kapoor',
    'phone'          => '+91 91111 22222',
    'email'          => 'meera@example.invalid',
    'insurer'        => 'Star Health',
    'policyNumber'   => 'HLT-9900-4455',
    'expiryDate'     => '2026-12-12',
    'notes'          => '',
    'details'        => [
        'membersCovered' => [
            ['name' => 'Meera Kapoor'],
            ['name' => 'Rohan Kapoor'],
        ],
    ],
];

// 1. Customer reminder content & privacy exclusions
$cust30 = EmailTemplates::customerReminder($vehicleRec, 30, $filledProfile);
check('Customer subject 30d format', $cust30['subject'] === 'Your vehicle insurance expires in 30 days · HDFC Ergo', $cust30['subject']);
check('Customer heading without insurer', str_contains($cust30['html'], 'Your vehicle insurance expires in 30 days') && !str_contains($cust30['html'], '<h1 style="margin:0 0 14px 0;font-size:20px;line-height:26px;font-weight:700;color:#14233f;">Your vehicle insurance expires in 30 days ·'));
check('Customer greeting first name only', str_contains($cust30['html'], 'Hello Priya,') && str_contains($cust30['text'], 'Hello Priya,'));
check('Customer shows last 4 policy digits only', str_contains($cust30['html'], 'ending 1234') && str_contains($cust30['text'], 'ending 1234'));
check('Customer HTML excludes full policy number', !str_contains($cust30['html'], 'POL-SECRET-88991234') && !str_contains($cust30['html'], '88991234'));
check('Customer text excludes full policy number', !str_contains($cust30['text'], 'POL-SECRET-88991234') && !str_contains($cust30['text'], '88991234'));
check('Customer HTML/text exclude customer mobile & notes', !str_contains($cust30['html'], '99887') && !str_contains($cust30['text'], '99887') && !str_contains($cust30['html'], 'INTERNAL SECRET VIP NOTE') && !str_contains($cust30['text'], 'INTERNAL SECRET VIP NOTE'));
$custHtmlBodyOnly = preg_replace('/^<!DOCTYPE html>/i', '', $cust30['html']) ?? $cust30['html'];
check('Customer HTML/text contain zero exclamation marks', !str_contains($custHtmlBodyOnly, '!') && !str_contains($cust30['text'], '!'));
check('Customer HTML contains vehicle number and IST date', str_contains($cust30['html'], 'MH02AB1234') && str_contains($cust30['html'], '12 Dec 2026'));

// 2. Customer Care email contains full operational details
$care30 = EmailTemplates::careReminder($vehicleRec, 30, $filledProfile, 'sent', 'https://quotes.example.invalid');
check('Care subject format', $care30['subject'] === '[Reminder] Priya Sharma · Vehicle insurance expires in 30 days', $care30['subject']);
check('Care contains full policy number in HTML & text', str_contains($care30['html'], 'POL-SECRET-88991234') && str_contains($care30['text'], 'POL-SECRET-88991234'));
check('Care contains mobile and notes', str_contains($care30['html'], '+91 99887 76655') && str_contains($care30['html'], 'INTERNAL SECRET VIP NOTE'));
check('Care includes Open record button and URL', str_contains($care30['html'], 'Open record') && str_contains($care30['html'], 'https://quotes.example.invalid/?record=42#personal') && str_contains($care30['text'], 'https://quotes.example.invalid/?record=42#personal'));
check('Care without appUrl omits Open record link', !str_contains(EmailTemplates::careReminder($vehicleRec, 30, $filledProfile, 'sent', '')['html'], 'Open record'));

// 3. Health record member resolution & IST date
$custHealth0 = EmailTemplates::customerReminder($healthRec, 0, $filledProfile);
check('Health N=0 subject says expires today', $custHealth0['subject'] === 'Your health insurance expires today · Star Health', $custHealth0['subject']);
check('Health shows insured members comma-separated', str_contains($custHealth0['html'], 'Meera Kapoor, Rohan Kapoor') && str_contains($custHealth0['text'], 'Meera Kapoor, Rohan Kapoor'));
check('Customer N=1 subject says expires tomorrow', EmailTemplates::customerReminder($vehicleRec, 1, $filledProfile)['subject'] === 'Your vehicle insurance expires tomorrow · HDFC Ergo');

// 4. All opening lines across N=30,14,10,7,5,3,2,1,0
$expectedOpenings = [
    30 => 'This is a friendly reminder that your policy is due for renewal soon.',
    14 => 'Your policy is due for renewal in two weeks.',
    10 => 'Your policy is due for renewal in 10 days.',
    7  => 'Your policy expires in a week. Renewing now keeps your cover unbroken.',
    5  => 'Your policy expires in 5 days. Renewing now keeps your cover unbroken.',
    3  => 'Your policy expires in 3 days. Please renew soon.',
    2  => 'Your policy expires in 2 days. Please renew soon.',
    1  => 'Your policy expires tomorrow. Call us today to renew.',
    0  => 'Your policy expires today. Call us today to renew.',
];
foreach ($expectedOpenings as $days => $expectedLine) {
    $rendered = EmailTemplates::customerReminder($vehicleRec, $days, $filledProfile);
    check("Opening line for N={$days}", str_contains($rendered['html'], $expectedLine) && str_contains($rendered['text'], $expectedLine));
}

// 5. Status chip strings on careReminder
$careNoConsent = EmailTemplates::careReminder($vehicleRec, 7, $filledProfile, 'not_sent_no_consent', '');
$careFailed = EmailTemplates::careReminder($vehicleRec, 7, $filledProfile, 'failed', '');
check('Care chip: sent', str_contains($care30['html'], 'Customer copy sent') && str_contains($care30['text'], 'Customer copy sent'));
check('Care chip: not_sent_no_consent', str_contains($careNoConsent['html'], 'Customer copy not sent (no consent)'));
check('Care chip: failed', str_contains($careFailed['html'], 'Customer copy failed'));

// 6. Profile button bar + address presence vs omission
check('Filled profile renders tel & mailto & address', str_contains($cust30['html'], 'href="tel:+919820012345"') && str_contains($cust30['html'], 'href="mailto:care@example.invalid"') && str_contains($cust30['html'], 'Khanna Travels · Suite 5, MG Road, Mumbai'));
$emptyProfCust = EmailTemplates::customerReminder($vehicleRec, 7, []);
check('Empty profile omits tel, mailto, Call, Email us, address separator',
    !str_contains($emptyProfCust['html'], 'tel:')
    && !str_contains($emptyProfCust['html'], 'mailto:')
    && !str_contains($emptyProfCust['html'], 'Call ')
    && !str_contains($emptyProfCust['html'], 'Email us')
    && !str_contains($emptyProfCust['text'], 'tel:')
    && !str_contains($emptyProfCust['text'], 'mailto:')
    && !str_contains($emptyProfCust['html'], 'Khanna Travels ·')
);

// 7. XSS escaping & CR/LF header injection neutralization
$evilRec = $vehicleRec;
$evilRec['fullName'] = "Priya\r\nBcc: attacker@evil.test";
$evilRec['insurer'] = "HDFC\nCc: bad@evil.test";
$evilRec['notes'] = '<script>alert(1)</script> & "quote"';
$evilCare = EmailTemplates::careReminder($evilRec, 3, $filledProfile, 'sent', 'javascript:alert(1)');
$evilCust = EmailTemplates::customerReminder($evilRec, 3, $filledProfile);
check('Subjects contain no CR/LF/NUL after injected name', !preg_match('/[\r\n\0]/', $evilCare['subject']) && !preg_match('/[\r\n\0]/', $evilCust['subject']));
check('XSS script tag in notes is escaped in HTML', !str_contains($evilCare['html'], '<script>') && str_contains($evilCare['html'], '&lt;script&gt;alert(1)&lt;/script&gt;'));
check('Non-http appUrl rejected from Open record button', !str_contains($evilCare['html'], 'javascript:alert(1)') && !str_contains($evilCare['html'], 'Open record'));

// 8. Preheader ~90 chars + 78-char plain-text wrapping
check('Plain text lines wrap cleanly (<=78 chars for prose lines)', (function () use ($cust30, $care30): bool {
    foreach ([$cust30['text'], $care30['text']] as $txt) {
        foreach (explode("\n", $txt) as $line) {
            if (strlen($line) > 78 && !str_contains($line, 'http')) {
                return false;
            }
        }
    }
    return true;
})());

// 9. Test email validation
$testMsg = EmailTemplates::testEmail($filledProfile, ['host' => 'smtp.example.invalid', 'port' => 587, 'secure' => 'tls']);
check('Test email contains header & no customer PII', str_contains($testMsg['html'], 'Holidays redefined') && str_contains($testMsg['html'], 'smtp.example.invalid') && !str_contains($testMsg['html'], 'Priya'));

// 10. PHPMailer MIME compilation, headers (From/Reply-To/List-Unsubscribe/CRLF-safe), & CID logo
$smtpCfg = [
    'host'          => 'smtp.example.invalid',
    'port'          => 587,
    'secure'        => 'tls',
    'username'      => 'smtp-user@example.invalid',
    'password'      => 'dummy-password',
    'from'          => 'Khanna Travels <sender@example.invalid>',
    'customer_care' => 'fallback-care@example.invalid',
    'app_url'       => 'https://quotes.example.invalid',
    'dry_run'       => false,
];

$mail = MailService::prepareMailer(
    'priya@example.invalid',
    "Vehicle insurance expires\r\nBcc: headerinj@evil.test",
    $cust30['html'],
    true,
    [
        'replyTo'         => 'care@example.invalid',
        'listUnsubscribe' => 'care@example.invalid',
        'textBody'        => $cust30['text'],
    ],
    $smtpCfg
);
$mail->preSend();
$rawMime = $mail->getSentMIMEMessage();

check('MIME Subject strips raw CR/LF header injection', !preg_match('/^Bcc:\s*headerinj@evil\.test/im', $rawMime));
check('MIME From header keeps authenticated mail.from (not Profile)', preg_match('/^From:\s*Khanna Travels\s*<sender@example\.invalid>/im', $rawMime) === 1);
check('MIME Reply-To header uses Profile email', preg_match('/^Reply-To:\s*Khanna Travels\s*<care@example\.invalid>/im', $rawMime) === 1);
check('MIME includes List-Unsubscribe header for customer emails', preg_match('/^List-Unsubscribe:\s*<mailto:care@example\.invalid>/im', $rawMime) === 1);
check('MIME includes multipart/alternative with text/plain and text/html UTF-8 parts',
    str_contains($rawMime, 'multipart/alternative')
    && preg_match('/Content-Type:\s*text\/plain;\s*charset=utf-8/i', $rawMime) === 1
    && preg_match('/Content-Type:\s*text\/html;\s*charset=utf-8/i', $rawMime) === 1
);

$injectedReplyMail = MailService::prepareMailer(
    'priya@example.invalid',
    'Reminder check',
    $cust30['html'],
    true,
    [
        'replyTo'  => "care@example.invalid\r\nBcc: spy@evil.test",
        'textBody' => $cust30['text'],
    ],
    $smtpCfg
);
$injectedReplyMail->preSend();
$injectedMime = $injectedReplyMail->getSentMIMEMessage();
check('MIME Reply-To blocks injected CRLF/Bcc header', !preg_match('/^Bcc:\s*spy@evil\.test/im', $injectedMime));

// Embedded CID logo verification using temporary 1x1 PNG in assets/email-logo.png (cleaned up in finally)
$assetsDir = dirname(__DIR__) . '/assets';
$logoPath = $assetsDir . '/email-logo.png';
$existedBefore = file_exists($logoPath);
$createdAssetsDir = false;
try {
    if (!$existedBefore) {
        if (!is_dir($assetsDir)) {
            mkdir($assetsDir, 0775, true);
            $createdAssetsDir = true;
        }
        // Valid 1x1 transparent PNG
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        file_put_contents($logoPath, $tinyPng);
    }

    $custWithLogo = EmailTemplates::customerReminder($vehicleRec, 7, $filledProfile);
    check('HTML uses cid:khanna_email_logo when email-logo.png exists', str_contains($custWithLogo['html'], 'src="cid:khanna_email_logo"') && str_contains($custWithLogo['html'], 'alt="Khanna Travels"'));

    $logoMail = MailService::prepareMailer(
        'priya@example.invalid',
        $custWithLogo['subject'],
        $custWithLogo['html'],
        true,
        [
            'replyTo'         => 'care@example.invalid',
            'listUnsubscribe' => 'care@example.invalid',
            'textBody'        => $custWithLogo['text'],
        ],
        $smtpCfg
    );
    $logoMail->preSend();
    $logoMime = $logoMail->getSentMIMEMessage();

    check('PHPMailer embeds image/png with Content-ID <khanna_email_logo> cleanly',
        str_contains($logoMime, 'multipart/related')
        && str_contains($logoMime, 'Content-ID: <khanna_email_logo>')
        && str_contains($logoMime, 'image/png')
    );
} finally {
    if (!$existedBefore && file_exists($logoPath)) {
        @unlink($logoPath);
    }
    if ($createdAssetsDir && is_dir($assetsDir) && count(scandir($assetsDir) ?: []) <= 2) {
        @rmdir($assetsDir);
    }
}

// 11. ReminderService dry_run integration check
$dryRes = ReminderService::sendReminderForRecord($vehicleRec, [
    'dryRun'    => true,
    'fakeToday' => '2026-12-05',
    'profile'   => $filledProfile,
    'config'    => $smtpCfg,
]);
check('ReminderService::sendReminderForRecord dry_run succeeds for Customer + Care',
    $dryRes['success'] === true && $dryRes['customerSent'] === true && $dryRes['careSent'] === true && $dryRes['details']['dryRun'] === true
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
