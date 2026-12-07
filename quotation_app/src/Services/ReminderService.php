<?php
/**
 * quotation_app/src/Services/ReminderService.php
 * Personal Insurance Renewal Reminder Engine & Scheduler Logic.
 * Exact parity with Node.js server/services/mailer.js and server/jobs/sendReminders.js.
 */

require_once __DIR__ . '/EmailTemplates.php';

class ReminderService {
    public const DEFAULT_TIMINGS = [30, 14, 7, 3, 1];

    /**
     * Returns today's date formatted as YYYY-MM-DD in Asia/Kolkata (IST).
     * Respects $fakeToday argument or FAKE_TODAY env var for deterministic testing.
     */
    public static function getTodayIST(?string $fakeToday = null): string {
        $candidate = $fakeToday ?: getenv('FAKE_TODAY');
        if (is_string($candidate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($candidate))) {
            return trim($candidate);
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
        return $now->format('Y-m-d');
    }

    /**
     * Calculates integer days left from today (IST) until expiryDateStr ('YYYY-MM-DD').
     */
    public static function calculateDaysLeft(string $expiryDateStr, ?string $todayStr = null): int {
        if ($expiryDateStr === '') {
            return 0;
        }
        $today = $todayStr ?: self::getTodayIST();

        [$ey, $em, $ed] = array_map('intval', explode('-', $expiryDateStr));
        [$ty, $tm, $td] = array_map('intval', explode('-', $today));

        $expiryUtc = gmmktime(0, 0, 0, $em, $ed, $ey);
        $todayUtc = gmmktime(0, 0, 0, $tm, $td, $ty);

        return (int)round(($expiryUtc - $todayUtc) / 86400);
    }

    /**
     * Formats YYYY-MM-DD to "dd Mon yyyy" (e.g. "20 Dec 2026").
     */
    public static function formatDateDdMonYyyy(string $dateStr): string {
        $trimmed = trim($dateStr);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return $dateStr;
        }

        [$y, $m, $d] = array_map('intval', explode('-', $trimmed));
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $dayStr = str_pad((string)$d, 2, '0', STR_PAD_LEFT);
        $monStr = $months[$m - 1] ?? '';

        return "{$dayStr} {$monStr} {$y}";
    }

    /**
     * Formats human-readable relative expiry wording matching Node.js mailer.js.
     */
    public static function formatDaysLeftText(int $daysLeft): string {
        if ($daysLeft > 1) {
            return "in {$daysLeft} days";
        }
        if ($daysLeft === 1) {
            return 'in 1 day (tomorrow)';
        }
        if ($daysLeft === 0) {
            return 'today';
        }
        return abs($daysLeft) . ' days ago';
    }

    /**
     * Builds the Customer Care reminder email subject and plain-text body.
     *
     * @return array{subject: string, body: string}
     */
    public static function buildCustomerCareEmail(array $record, int $daysLeft): array {
        $type = strtolower((string)($record['type'] ?? 'vehicle'));
        $extra = is_string($record['extra_details'] ?? null)
            ? (json_decode($record['extra_details'], true) ?: [])
            : ($record['details'] ?? []);
        $typeDisplay = ($type === 'vehicle')
            ? 'Vehicle'
            : ($type === 'health' ? 'Health' : (!empty($extra['otherType']) ? trim((string)$extra['otherType']) : 'Other'));
        $fullName = trim((string)($record['fullName'] ?? ($record['full_name'] ?? '')));
        $expiryDate = (string)($record['expiryDate'] ?? ($record['expiry_date'] ?? ''));
        $policyNumber = trim((string)($record['policyNumber'] ?? ($record['policy_number'] ?? '')));
        $insurer = trim((string)($record['insurer'] ?? ''));
        $vehicleNumber = trim((string)($record['vehicleNumber'] ?? ($record['vehicle_number'] ?? '')));
        $email = trim((string)($record['email'] ?? ''));
        $phone = trim((string)($record['phone'] ?? ''));
        $notes = trim((string)($record['notes'] ?? ''));

        $formattedExpiry = self::formatDateDdMonYyyy($expiryDate);
        $daysLeftText = self::formatDaysLeftText($daysLeft);

        $subject = "Insurance expiry reminder: {$fullName} - {$typeDisplay} insurance expires on {$formattedExpiry}";

        $lines = [
            'INSURANCE EXPIRY REMINDER',
            '----------------------------------------',
            "Customer: {$fullName}",
            "Insurance type: {$typeDisplay} insurance",
            "Expiry date: {$formattedExpiry} ({$daysLeftText})",
            'Policy number: ' . ($policyNumber !== '' ? $policyNumber : 'Not specified'),
            'Insurer: ' . ($insurer !== '' ? $insurer : 'Not specified'),
        ];

        if ($type === 'vehicle' && $vehicleNumber !== '') {
            $lines[] = "Vehicle number: {$vehicleNumber}";
        }

        $lines[] = 'Customer email: ' . ($email !== '' ? $email : 'Not provided');
        $lines[] = 'Phone: ' . ($phone !== '' ? $phone : 'Not provided');

        if ($notes !== '') {
            $lines[] = "Notes: {$notes}";
        }

        $lines[] = '----------------------------------------';
        $lines[] = 'Khanna Travels Automation System';

        return [
            'subject' => $subject,
            'body'    => implode("\n", $lines),
        ];
    }

    /**
     * Loads the saved Agency Profile (contactNumber, email, address) from DB if available.
     *
     * @return array{contactNumber: string, email: string, address: string}
     */
    public static function getAgencyProfile(?PDO $pdo = null): array {
        $empty = ['contactNumber' => '', 'email' => '', 'address' => ''];
        try {
            $conn = $pdo ?? (Database::isConnected() ? Database::getConnection() : null);
            if (!$conn) {
                return $empty;
            }
            $stmt = $conn->query("SELECT contact_number, email, address FROM agency_profile WHERE id = 1 LIMIT 1");
            $row = $stmt ? $stmt->fetch() : null;
            if (!$row) {
                return $empty;
            }
            return [
                'contactNumber' => trim((string)($row['contact_number'] ?? '')),
                'email'         => trim((string)($row['email'] ?? '')),
                'address'       => trim((string)($row['address'] ?? '')),
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    /**
     * Builds the Customer reminder email subject and plain-text body.
     *
     * @return array{subject: string, body: string}
     */
    public static function buildCustomerEmail(array $record, int $daysLeft, ?array $profile = null): array {
        $type = strtolower((string)($record['type'] ?? 'vehicle'));
        $extra = is_string($record['extra_details'] ?? null)
            ? (json_decode($record['extra_details'], true) ?: [])
            : ($record['details'] ?? []);
        $typeDisplay = ($type === 'vehicle')
            ? 'Vehicle'
            : ($type === 'health' ? 'Health' : (!empty($extra['otherType']) ? trim((string)$extra['otherType']) : 'Other'));
        $typeLower = strtolower($typeDisplay);
        $fullName = trim((string)($record['fullName'] ?? ($record['full_name'] ?? '')));
        $expiryDate = (string)($record['expiryDate'] ?? ($record['expiry_date'] ?? ''));
        $policyNumber = trim((string)($record['policyNumber'] ?? ($record['policy_number'] ?? '')));

        $formattedExpiry = self::formatDateDdMonYyyy($expiryDate);
        $daysLeftText = self::formatDaysLeftText($daysLeft);
        $policyDisplay = $policyNumber !== '' ? $policyNumber : 'Policy';

        $subject = "Your {$typeLower} insurance expires on {$formattedExpiry}";

        $prof = $profile ?? [];
        $contactEmail = trim((string)($prof['email'] ?? ''));
        $contactPhone = trim((string)($prof['contactNumber'] ?? ''));
        $contactAddr = trim((string)($prof['address'] ?? ''));

        $contactLines = [];
        if ($contactEmail !== '') {
            $contactLines[] = "• Email: {$contactEmail}";
        }
        if ($contactPhone !== '') {
            $contactLines[] = "• Phone: {$contactPhone}";
        }
        if ($contactAddr !== '') {
            $contactLines[] = "• Address: {$contactAddr}";
        }
        $contactLines[] = '• Website: https://khannatravels.com';

        $lines = array_merge(
            [
                "Dear {$fullName},",
                '',
                "This is a friendly reminder from Khanna Travels that your {$typeLower} insurance policy ({$policyDisplay}) is due to expire on {$formattedExpiry} ({$daysLeftText}).",
                '',
                'To ensure uninterrupted coverage, please reach out to us to renew your policy or compare updated rates:',
            ],
            $contactLines,
            [
                '',
                'If you do not want these reminders, reply to this email.',
                '',
                'Warm regards,',
                'Khanna Travels Team',
                'Holidays Redefined',
            ]
        );

        return [
            'subject' => $subject,
            'body'    => implode("\n", $lines),
        ];
    }

    /**
     * Sends reminder emails for a single insurance record (Customer Care and/or Customer).
     * Sends at most ONE set per invocation.
     *
     * @return array{success: bool, careSent: bool, customerSent: bool, details: array}
     */
    public static function sendReminderForRecord(array $record, array $options = []): array {
        $mailConfig = MailService::getConfig($options['config'] ?? null);
        $profile = $options['profile'] ?? self::getAgencyProfile($options['pdo'] ?? null);
        $profileEmail = trim((string)($profile['email'] ?? ''));
        $careRecipient = $profileEmail !== '' ? $profileEmail : $mailConfig['customer_care'];

        $isDryRun = array_key_exists('dryRun', $options) && $options['dryRun'] !== null
            ? (bool)$options['dryRun']
            : $mailConfig['dry_run'];

        $todayStr = $options['todayStr'] ?? self::getTodayIST($options['fakeToday'] ?? null);
        $expiryDate = (string)($record['expiryDate'] ?? ($record['expiry_date'] ?? ''));
        $daysLeft = self::calculateDaysLeft($expiryDate, $todayStr);
        $recordRef = (string)($record['id'] ?? ($record['_id'] ?? 'unknown'));

        $notifyCare = array_key_exists('notifyCustomerCare', $record)
            ? ($record['notifyCustomerCare'] !== false)
            : (bool)($record['notify_customer_care'] ?? true);

        $notifyCustomer = (bool)($record['notifyCustomer'] ?? ($record['notify_customer'] ?? false));
        $customerConsent = (bool)($record['customerConsent'] ?? ($record['customer_consent'] ?? false));
        $customerEmail = trim((string)($record['email'] ?? ''));

        $canNotifyCustomer = $notifyCustomer
            && $customerConsent
            && $customerEmail !== ''
            && (bool)filter_var($customerEmail, FILTER_VALIDATE_EMAIL);

        $results = [
            'at'            => Response::isoNow(),
            'daysLeft'      => $daysLeft,
            'todayStr'      => $todayStr,
            'careSent'      => false,
            'customerSent'  => false,
            'careError'     => null,
            'customerError' => null,
            'dryRun'        => $isDryRun,
        ];

        // 1. Send to Customer first (only if notifyCustomer, consent, and valid email)
        //    so Customer Care copy accurately reports whether the customer copy succeeded.
        $customerCopyStatus = 'not_sent_no_consent';
        if ($canNotifyCustomer) {
            $custMsg = EmailTemplates::customerReminder($record, $daysLeft, $profile);
            $custCtx = [
                'kind'    => 'customer',
                'ref'     => $recordRef,
                'dryRun'  => $isDryRun,
                'replyTo' => $careRecipient,
                'config'  => $options['config'] ?? null,
            ];
            if ($profileEmail !== '') {
                $custCtx['listUnsubscribe'] = $profileEmail;
            }
            $custRes = MailService::sendMultipart(
                $customerEmail,
                $custMsg['subject'],
                $custMsg['html'],
                $custMsg['text'],
                $custCtx
            );
            $results['customerSent'] = $custRes['success'];
            $results['customerError'] = $custRes['error'];
            $customerCopyStatus = $custRes['success'] ? 'sent' : 'failed';
        }

        // 2. Send to Customer Care (if notifyCustomerCare is enabled)
        if ($notifyCare) {
            $careMsg = EmailTemplates::careReminder(
                $record,
                $daysLeft,
                $profile,
                $customerCopyStatus,
                $mailConfig['app_url'] ?? ''
            );
            $careRes = MailService::sendMultipart(
                $careRecipient,
                $careMsg['subject'],
                $careMsg['html'],
                $careMsg['text'],
                [
                    'kind'    => 'customer_care',
                    'ref'     => $recordRef,
                    'dryRun'  => $isDryRun,
                    'replyTo' => $careRecipient,
                    'config'  => $options['config'] ?? null,
                ]
            );
            $results['careSent'] = $careRes['success'];
            $results['careError'] = $careRes['error'];
        }

        $success = (!$notifyCare || $results['careSent'])
            && (!$canNotifyCustomer || $results['customerSent']);

        return [
            'success'      => $success,
            'careSent'     => $results['careSent'],
            'customerSent' => $results['customerSent'],
            'details'      => $results,
        ];
    }

    /**
     * Normalizes a DB row from `insurance_records` into the unified API/reminder shape.
     */
    public static function formatRecord(array $row): array {
        $reminders = is_string($row['reminders'] ?? null)
            ? (json_decode($row['reminders'], true) ?: [])
            : ($row['reminders'] ?? []);
        $documents = is_string($row['documents'] ?? null)
            ? (json_decode($row['documents'], true) ?: [])
            : ($row['documents'] ?? []);
        $remindersSent = is_string($row['reminders_sent'] ?? null)
            ? (json_decode($row['reminders_sent'], true) ?: [])
            : ($row['remindersSent'] ?? []);
        $log = is_string($row['log'] ?? null)
            ? (json_decode($row['log'], true) ?: [])
            : ($row['log'] ?? []);
        $details = is_string($row['extra_details'] ?? null)
            ? (json_decode($row['extra_details'], true) ?: [])
            : ($row['details'] ?? ($row['extra_details'] ?? []));
        if (!is_array($details)) {
            $details = [];
        }

        return [
            '_id'                => (string)$row['id'],
            'id'                 => (int)$row['id'],
            'type'               => $row['type'],
            'fullName'           => $row['full_name'],
            'email'              => $row['email'] ?? '',
            'phone'              => $row['phone'] ?? '',
            'policyNumber'       => $row['policy_number'] ?? '',
            'insurer'            => $row['insurer'] ?? '',
            'vehicleNumber'      => $row['vehicle_number'] ?? '',
            'issueDate'          => $row['issue_date'],
            'expiryDate'         => $row['expiry_date'],
            'reminders'          => $reminders,
            'notifyCustomerCare' => (bool)$row['notify_customer_care'],
            'notifyCustomer'     => (bool)$row['notify_customer'],
            'customerConsent'    => (bool)$row['customer_consent'],
            'notes'              => $row['notes'] ?? '',
            'details'            => $details,
            'documents'          => $documents,
            'status'             => $row['status'] ?? 'active',
            'remindersSent'      => $remindersSent,
            'log'                => $log,
            'createdBy'          => $row['created_by'] ?? 'admin',
            'createdAt'          => Response::formatIso($row['created_at'] ?? null),
            'updatedAt'          => Response::formatIso($row['updated_at'] ?? null),
        ];
    }

    /**
     * Runs the daily reminder pass across all active `insurance_records` rows.
     * Safe to run repeatedly: each record is updated atomically in MariaDB right after send.
     *
     * @return array{totalProcessed: int, remindersSent: int, expiredCount: int, errors: int, todayStr: string}
     */
    public static function processReminders(PDO $pdo, array $opts = []): array {
        $mailConfig = MailService::getConfig($opts['config'] ?? null);
        $dryRun = array_key_exists('dryRun', $opts) && $opts['dryRun'] !== null
            ? (bool)$opts['dryRun']
            : $mailConfig['dry_run'];

        $todayStr = self::getTodayIST($opts['fakeToday'] ?? null);
        $profile = $opts['profile'] ?? self::getAgencyProfile($pdo);

        $stmt = $pdo->query("SELECT * FROM insurance_records WHERE status = 'active' ORDER BY expiry_date ASC, id ASC");
        $rows = $stmt->fetchAll();

        $summary = [
            'todayStr'       => $todayStr,
            'totalProcessed' => 0,
            'remindersSent'  => 0,
            'expiredCount'   => 0,
            'errors'         => 0,
        ];

        $expireStmt = $pdo->prepare("
            UPDATE insurance_records
            SET status = 'expired', log = ?, updated_at = NOW()
            WHERE id = ? AND status = 'active'
        ");

        $updateSentStmt = $pdo->prepare("
            UPDATE insurance_records
            SET reminders_sent = ?, log = ?, updated_at = NOW()
            WHERE id = ? AND status = 'active'
        ");

        $updateLogStmt = $pdo->prepare("
            UPDATE insurance_records
            SET log = ?, updated_at = NOW()
            WHERE id = ?
        ");

        foreach ($rows as $row) {
            $summary['totalProcessed']++;
            $record = self::formatRecord($row);
            $recordId = $record['id'];
            $daysLeft = self::calculateDaysLeft($record['expiryDate'], $todayStr);
            $log = is_array($record['log']) ? $record['log'] : [];

            // Rule 1: If days left < 0, mark expired and send no email
            if ($daysLeft < 0) {
                $log[] = [
                    'at'       => Response::isoNow(),
                    'daysLeft' => $daysLeft,
                    'results'  => [
                        'action'   => 'marked_expired',
                        'todayStr' => $todayStr,
                    ],
                ];
                $expireStmt->execute([json_encode($log, JSON_UNESCAPED_SLASHES), $recordId]);
                $summary['expiredCount']++;
                continue;
            }

            // Rule 2: Find enabled timings where daysLeft <= daysBefore that are not yet in remindersSent
            $alreadySentDays = [];
            foreach ($record['remindersSent'] as $sentItem) {
                if (isset($sentItem['daysBefore'])) {
                    $alreadySentDays[(int)$sentItem['daysBefore']] = true;
                }
            }

            $dueTimings = [];
            foreach ($record['reminders'] as $timing) {
                if (empty($timing['enabled'])) {
                    continue;
                }
                $daysBefore = (int)($timing['daysBefore'] ?? 0);
                if ($daysBefore > 0 && $daysLeft <= $daysBefore && !isset($alreadySentDays[$daysBefore])) {
                    $dueTimings[] = $daysBefore;
                }
            }

            if (empty($dueTimings)) {
                continue;
            }

            // Send ONE email set for this record
            try {
                $sendResult = self::sendReminderForRecord($record, [
                    'dryRun'   => $dryRun,
                    'todayStr' => $todayStr,
                    'profile'  => $profile,
                    'pdo'      => $pdo,
                    'config'   => $opts['config'] ?? null,
                ]);

                if ($sendResult['success']) {
                    $nowIso = Response::isoNow();
                    $remindersSent = is_array($record['remindersSent']) ? $record['remindersSent'] : [];
                    foreach ($dueTimings as $daysBefore) {
                        $remindersSent[] = [
                            'daysBefore' => $daysBefore,
                            'sentAt'     => $nowIso,
                        ];
                    }

                    $log[] = [
                        'at'       => $nowIso,
                        'daysLeft' => $daysLeft,
                        'results'  => [
                            'action'       => 'reminders_sent',
                            'timingsSent'  => $dueTimings,
                            'careSent'     => $sendResult['careSent'],
                            'customerSent' => $sendResult['customerSent'],
                            'dryRun'       => $dryRun,
                        ],
                    ];

                    $updateSentStmt->execute([
                        json_encode($remindersSent, JSON_UNESCAPED_SLASHES),
                        json_encode($log, JSON_UNESCAPED_SLASHES),
                        $recordId,
                    ]);
                    $summary['remindersSent']++;
                } else {
                    // Send failed — do NOT mark reminders_sent so it retries on the next run
                    $summary['errors']++;
                    $safeError = $sendResult['details']['careError']
                        ?? $sendResult['details']['customerError']
                        ?? 'Unknown send failure';

                    $log[] = [
                        'at'       => Response::isoNow(),
                        'daysLeft' => $daysLeft,
                        'results'  => [
                            'action' => 'send_failed',
                            'error'  => MailService::sanitizeError((string)$safeError),
                            'dryRun' => $dryRun,
                        ],
                    ];
                    $updateLogStmt->execute([json_encode($log, JSON_UNESCAPED_SLASHES), $recordId]);
                }
            } catch (Throwable $e) {
                $summary['errors']++;
                error_log("[ReminderService] Error processing record #{$recordId}: " . MailService::sanitizeError($e->getMessage()));
            }
        }

        return $summary;
    }

    /**
     * Sends a single test email to the specified address (used by CLI test script).
     *
     * @return array{success: bool, dryRun: bool, error: ?string}
     */
    public static function sendTestEmailTo(string $recipientEmail, ?array $configOverride = null): array {
        $cfg = MailService::getConfig($configOverride);
        $profile = self::getAgencyProfile();
        $careEmail = ($profile['email'] ?? '') !== '' ? $profile['email'] : $cfg['customer_care'];
        $msg = EmailTemplates::testEmail($profile, $cfg);

        return MailService::sendMultipart(
            $recipientEmail,
            $msg['subject'],
            $msg['html'],
            $msg['text'],
            [
                'kind'    => 'test',
                'ref'     => 'cli',
                'replyTo' => $careEmail,
                'config'  => $configOverride,
            ]
        );
    }

    /**
     * Sends a single test email to the configured customer care address (used by Settings UI).
     *
     * @return array{success: bool, dryRun: bool, error: ?string, message: string}
     */
    public static function sendTestEmailToCustomerCare(?array $configOverride = null): array {
        $cfg = MailService::getConfig($configOverride);
        $profile = self::getAgencyProfile();
        $target = $profile['email'] !== '' ? $profile['email'] : $cfg['customer_care'];
        if ($target === '') {
            return [
                'success' => false,
                'dryRun'  => $cfg['dry_run'],
                'error'   => 'Please set your Default Email in Profile before sending a test email.',
                'message' => 'Please set your Default Email in Profile before sending a test email.',
            ];
        }
        $res = self::sendTestEmailTo($target, $configOverride);

        if ($res['success']) {
            $res['message'] = $res['dryRun']
                ? 'Dry-run enabled: test email logged without delivery.'
                : 'Test email dispatched successfully to ' . $target . '.';
        } else {
            $res['message'] = $res['error'] ?: 'Failed to send test email.';
        }

        return $res;
    }
}
