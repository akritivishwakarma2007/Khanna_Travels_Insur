<?php
/**
 * quotation_app/tests/preview_emails.php
 * CLI preview generator: renders all Customer, Customer Care, and Test email
 * variants (.html and .txt) using FAKE data into a temp folder for inspection.
 * Never touches the database and never sends any email.
 *
 * Usage:
 *   php quotation_app/tests/preview_emails.php
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/EmailTemplates.php';

$timings = [30, 14, 7, 3, 1, 0];
$types = ['vehicle', 'health'];
$careStatuses = ['sent', 'not_sent_no_consent', 'failed'];

$fakeProfile = [
    'contactNumber' => '+91 90000 00001',
    'email'         => 'care@example.invalid',
    'address'       => '12 Demo Plaza, Andheri West, Mumbai 400053',
];

$tz = new DateTimeZone('Asia/Kolkata');
$baseToday = new DateTimeImmutable('2026-12-01', $tz);

$outDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'khanna_email_previews_' . date('Ymd_His');
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Failed to create output directory: {$outDir}\n");
    exit(1);
}

$links = [];
$fileCount = 0;

$writePair = function (string $slug, string $label, array $msg) use ($outDir, &$links, &$fileCount): void {
    $htmlFile = $slug . '.html';
    $txtFile = $slug . '.txt';
    file_put_contents($outDir . DIRECTORY_SEPARATOR . $htmlFile, $msg['html']);
    file_put_contents($outDir . DIRECTORY_SEPARATOR . $txtFile, "Subject: {$msg['subject']}\n\n{$msg['text']}\n");
    $fileCount += 2;
    $links[] = [
        'slug'    => $slug,
        'label'   => $label,
        'subject' => $msg['subject'],
        'html'    => $htmlFile,
        'txt'     => $txtFile,
    ];
};

foreach ($types as $type) {
    foreach ($timings as $daysLeft) {
        $expiryDate = $baseToday->modify("+{$daysLeft} days")->format('Y-m-d');
        $record = $type === 'vehicle'
            ? [
                'id'                   => 101,
                'type'                 => 'vehicle',
                'fullName'             => 'Aarav Mehta',
                'phone'                => '+91 90000 00002',
                'email'                => 'aarav.mehta@example.invalid',
                'insurer'              => 'HDFC Ergo',
                'policyNumber'         => 'FAKE-VEH-98765432',
                'vehicleNumber'        => 'MH01XX0001',
                'expiryDate'           => $expiryDate,
                'notes'                => 'Sample vehicle policy note (zero claims bonus 20%).',
                'details'              => [],
            ]
            : [
                'id'                   => 202,
                'type'                 => 'health',
                'fullName'             => 'Meera Kapoor',
                'phone'                => '+91 90000 00003',
                'email'                => 'meera.kapoor@example.invalid',
                'insurer'              => 'Star Health',
                'policyNumber'         => 'FAKE-HLT-11224488',
                'vehicleNumber'        => '',
                'expiryDate'           => $expiryDate,
                'notes'                => "Family floater policy.\nFollow up on room-rent upgrade option.",
                'details'              => [
                    'membersCovered' => [
                        ['name' => 'Meera Kapoor'],
                        ['name' => 'Kabir Kapoor'],
                    ],
                ],
            ];

        $custMsg = EmailTemplates::customerReminder($record, $daysLeft, $fakeProfile);
        $writePair("customer_{$type}_{$daysLeft}d", "Customer · " . ucfirst($type) . " · {$daysLeft}d", $custMsg);

        foreach ($careStatuses as $status) {
            $careMsg = EmailTemplates::careReminder(
                $record,
                $daysLeft,
                $fakeProfile,
                $status,
                'https://quotes.example.invalid'
            );
            $writePair(
                "care_{$type}_{$daysLeft}d_{$status}",
                "Care · " . ucfirst($type) . " · {$daysLeft}d · {$status}",
                $careMsg
            );
        }
    }
}

$testMsg = EmailTemplates::testEmail($fakeProfile, [
    'host'   => 'smtp.example.invalid',
    'port'   => 587,
    'secure' => 'tls',
]);
$writePair('test_email', 'Diagnostic · Test email', $testMsg);

$listHtml = '';
foreach ($links as $item) {
    $listHtml .= '<tr>'
        . '<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;font-weight:600;">' . EmailTemplates::esc($item['label']) . '</td>'
        . '<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;">' . EmailTemplates::esc($item['subject']) . '</td>'
        . '<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;white-space:nowrap;">'
        . '<a href="' . EmailTemplates::esc($item['html']) . '">HTML</a> · '
        . '<a href="' . EmailTemplates::esc($item['txt']) . '">TXT</a>'
        . '</td>'
        . '</tr>';
}

$indexHtml = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Khanna Travels Email Previews</title></head>'
    . '<body style="font-family:Segoe UI,Roboto,Arial,sans-serif;padding:24px;background:#f8fafc;color:#14233f;">'
    . '<h1 style="margin:0 0 8px;">Email Template Previews (Fake Data)</h1>'
    . '<p style="margin:0 0 18px;color:#475569;">Generated ' . count($links) . ' email variants (' . $fileCount . ' files).</p>'
    . '<table cellspacing="0" cellpadding="0" style="width:100%;max-width:1100px;background:#fff;border:1px solid #cbd5e1;border-collapse:collapse;">'
    . '<thead><tr style="background:#17325f;color:#fff;text-align:left;"><th style="padding:10px 12px;">Variant</th><th style="padding:10px 12px;">Subject</th><th style="padding:10px 12px;">Files</th></tr></thead>'
    . '<tbody>' . $listHtml . '</tbody>'
    . '</table></body></html>';

file_put_contents($outDir . DIRECTORY_SEPARATOR . 'index.html', $indexHtml);

echo "Email previews written to:\n{$outDir}\n";
echo "Index: {$outDir}" . DIRECTORY_SEPARATOR . "index.html\n";
echo 'Total variants: ' . count($links) . " ({$fileCount} .html/.txt files)\n";
