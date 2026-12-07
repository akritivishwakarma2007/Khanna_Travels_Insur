<?php
/**
 * quotation_app/src/Services/EmailTemplates.php
 * Pure HTML + plain-text email template builders for Personal Insurance reminders
 * and SMTP diagnostics. Contains no database queries and performs no sending.
 */

class EmailTemplates {
    public const EMAIL_LOGO_CID = 'khanna_email_logo';

    /**
     * Returns absolute path to optional embedded email logo when present on disk.
     */
    public static function getEmbeddedLogoPath(): ?string {
        $path = dirname(__DIR__, 2) . '/assets/email-logo.png';
        return (is_file($path) && is_readable($path)) ? $path : null;
    }

    /**
     * Strips CR, LF, null bytes and normalizes whitespace for single-line header values.
     */
    public static function cleanSingleLine(mixed $val): string {
        $str = str_replace(["\r", "\n", "\0"], ' ', (string)($val ?? ''));
        $collapsed = preg_replace('/\s+/', ' ', $str);
        return trim((string)($collapsed ?? $str));
    }

    /**
     * Strips CR/LF/control chars while preserving line breaks inside multiline notes.
     */
    private static function cleanMultilineText(mixed $val): string {
        $str = str_replace(["\0"], '', (string)($val ?? ''));
        $str = str_replace(["\r\n", "\r"], "\n", $str);
        return trim($str);
    }

    /**
     * Strict UTF-8 HTML escaping for every dynamic value.
     */
    public static function esc(mixed $val): string {
        return htmlspecialchars((string)($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Formats YYYY-MM-DD in Asia/Kolkata as "12 Dec 2026".
     */
    public static function formatDateIst(string $dateStr): string {
        $trimmed = trim($dateStr);
        if ($trimmed === '') {
            return 'Not specified';
        }
        try {
            $tz = new DateTimeZone('Asia/Kolkata');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
                $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz);
                if ($dt !== false) {
                    return $dt->format('d M Y');
                }
            }
            $dt = new DateTimeImmutable($trimmed, $tz);
            return $dt->setTimezone($tz)->format('d M Y');
        } catch (Throwable) {
            return self::cleanSingleLine($trimmed);
        }
    }

    /**
     * Extracts customer first name for greeting cleanly.
     */
    public static function extractFirstName(string $fullName): string {
        $clean = self::cleanSingleLine($fullName);
        if ($clean === '') {
            return 'Customer';
        }
        $parts = preg_split('/\s+/', $clean);
        return !empty($parts[0]) ? $parts[0] : 'Customer';
    }

    /**
     * Returns last 4 characters of policy number, or '' if empty.
     */
    public static function policyLast4(string $policyNumber): string {
        $clean = self::cleanSingleLine($policyNumber);
        if ($clean === '') {
            return '';
        }
        return mb_substr($clean, -4, null, 'UTF-8');
    }

    /**
     * Sanitises phone for tel: links (digits and '+' only).
     */
    public static function sanitizeTelHref(string $phone): string {
        $clean = preg_replace('/[^+\d]/', '', trim($phone)) ?? '';
        // Only leading '+' is meaningful in tel: URIs; keep '+' at index 0 only
        if ($clean !== '' && str_contains($clean, '+')) {
            $hasLeadingPlus = str_starts_with($clean, '+');
            $digitsOnly = str_replace('+', '', $clean);
            $clean = ($hasLeadingPlus ? '+' : '') . $digitsOnly;
        }
        return preg_match('/\d/', $clean) ? $clean : '';
    }

    /**
     * Resolves clean Profile fields (contactNumber, email, address). Never hardcodes defaults.
     *
     * @return array{contactNumber: string, email: string, address: string}
     */
    private static function normalizeProfile(?array $profile): array {
        $p = $profile ?? [];
        $phone = self::cleanSingleLine($p['contactNumber'] ?? ($p['contact_number'] ?? ''));
        $email = self::cleanSingleLine($p['email'] ?? '');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = '';
        }
        $address = self::cleanSingleLine($p['address'] ?? '');
        return [
            'contactNumber' => $phone,
            'email'         => $email,
            'address'       => $address,
        ];
    }

    /**
     * Extracts decoded extra details array from record.
     */
    private static function extractDetails(array $record): array {
        $raw = $record['details'] ?? ($record['extra_details'] ?? []);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($raw) ? $raw : [];
    }

    /**
     * Resolves insured member string for Health policies from extra_details.membersCovered or fullName fallback.
     */
    private static function resolveHealthMemberName(array $record): string {
        $details = self::extractDetails($record);
        $names = [];
        if (!empty($details['membersCovered']) && is_array($details['membersCovered'])) {
            foreach ($details['membersCovered'] as $m) {
                if (is_array($m)) {
                    $n = self::cleanSingleLine($m['name'] ?? '');
                    if ($n !== '') {
                        $names[] = $n;
                    }
                } elseif (is_string($m)) {
                    $n = self::cleanSingleLine($m);
                    if ($n !== '') {
                        $names[] = $n;
                    }
                }
            }
        }
        if (!empty($names)) {
            return implode(', ', $names);
        }
        $fallback = self::cleanSingleLine($record['fullName'] ?? ($record['full_name'] ?? ''));
        return $fallback !== '' ? $fallback : 'Policyholder';
    }

    /**
     * Wraps plain-text paragraphs nicely around 78 characters without breaking short label lines awkwardly.
     */
    public static function wrapPlainText(string $text): string {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        $wrapped = [];
        foreach ($lines as $line) {
            if (strlen($line) <= 78) {
                $wrapped[] = $line;
            } else {
                $wrapped[] = wordwrap($line, 78, "\n", false);
            }
        }
        return implode("\n", $wrapped);
    }

    private static function resolveTimingPhrase(int $daysLeft): string {
        if ($daysLeft === 1) {
            return 'expires tomorrow';
        }
        if ($daysLeft === 0) {
            return 'expires today';
        }
        if ($daysLeft < 0) {
            $ago = abs($daysLeft);
            return 'expired ' . $ago . ($ago === 1 ? ' day ago' : ' days ago');
        }
        return "expires in {$daysLeft} days";
    }

    private static function resolveCustomerOpeningLine(int $daysLeft): string {
        if ($daysLeft >= 15) {
            return 'This is a friendly reminder that your policy is due for renewal soon.';
        }
        if ($daysLeft >= 8) {
            return $daysLeft === 14
                ? 'Your policy is due for renewal in two weeks.'
                : "Your policy is due for renewal in {$daysLeft} days.";
        }
        if ($daysLeft >= 4) {
            return $daysLeft === 7
                ? 'Your policy expires in a week. Renewing now keeps your cover unbroken.'
                : "Your policy expires in {$daysLeft} days. Renewing now keeps your cover unbroken.";
        }
        if ($daysLeft >= 2) {
            return $daysLeft === 3
                ? 'Your policy expires in 3 days. Please renew soon.'
                : "Your policy expires in {$daysLeft} days. Please renew soon.";
        }
        if ($daysLeft === 1) {
            return 'Your policy expires tomorrow. Call us today to renew.';
        }
        return 'Your policy expires today. Call us today to renew.';
    }

    /**
     * Shared 600px table-based HTML layout wrapper with inline CSS and dark-mode safety.
     */
    private static function wrapHtmlShell(string $titleText, string $preheaderText, string $innerCardHtml, string $footerHtml): string {
        $hasLogo = self::getEmbeddedLogoPath() !== null;
        $brandHtml = $hasLogo
            ? '<img src="cid:' . self::EMAIL_LOGO_CID . '" alt="Khanna Travels" style="display:block;max-height:36px;width:auto;border:0;outline:none;text-decoration:none;color:#ffffff;font-size:18px;font-weight:700;" />'
            : '<div style="font-size:20px;line-height:26px;font-weight:700;color:#ffffff;margin:0;padding:0;">Khanna Travels</div>';

        $preheaderBlock = $preheaderText !== ''
            ? '<div style="display:none;font-size:1px;line-height:1px;max-height:0px;max-width:0px;opacity:0;overflow:hidden;mso-hide:all;">'
              . self::esc($preheaderText)
              . str_repeat('&#847;&zwnj;&nbsp;', 12)
              . '</div>'
            : '';

        return '<!DOCTYPE html>'
            . '<html lang="en">'
            . '<head>'
            . '<meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1.0">'
            . '<meta name="color-scheme" content="light">'
            . '<meta name="supported-color-schemes" content="light">'
            . '<title>' . self::esc($titleText) . '</title>'
            . '</head>'
            . '<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;color:#14233f;-webkit-text-size-adjust:100%;">'
            . $preheaderBlock
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f1f5f9;width:100%;border-collapse:collapse;">'
            . '<tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #dbe3ee;border-radius:12px;overflow:hidden;border-collapse:separate;">'
            . '<tr><td style="background-color:#17325f;padding:20px 24px;">'
            . $brandHtml
            . '<div style="font-size:13px;line-height:18px;color:#cbd5e1;margin-top:4px;">Holidays redefined</div>'
            . '</td></tr>'
            . '<tr><td style="background-color:#ffffff;padding:24px;color:#14233f;font-size:15px;line-height:22px;">'
            . $innerCardHtml
            . '</td></tr>'
            . '<tr><td style="background-color:#f8fafc;padding:16px 24px;border-top:1px solid #e2e8f0;color:#475569;font-size:12px;line-height:18px;">'
            . $footerHtml
            . '</td></tr>'
            . '</table>'
            . '</td></tr>'
            . '</table>'
            . '</body></html>';
    }

    private static function renderDetailRowsHtml(array $rows): string {
        $html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;border-collapse:collapse;background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">';
        $count = count($rows);
        foreach ($rows as $idx => $row) {
            $borderBottom = ($idx < $count - 1) ? 'border-bottom:1px solid #e2e8f0;' : '';
            $valHtml = !empty($row['multiline'])
                ? nl2br(self::esc($row['value']))
                : self::esc($row['value']);
            $html .= '<tr>'
                . '<td valign="top" style="padding:10px 14px;' . $borderBottom . 'width:38%;font-size:14px;line-height:20px;color:#475569;font-weight:600;">' . self::esc($row['label']) . '</td>'
                . '<td valign="top" style="padding:10px 14px;' . $borderBottom . 'width:62%;font-size:14px;line-height:20px;color:#14233f;font-weight:600;word-break:break-word;">' . $valHtml . '</td>'
                . '</tr>';
        }
        $html .= '</table>';
        return $html;
    }

    /**
     * Builds the Customer renewal reminder email.
     * Privacy rule: NEVER includes full policy number, customer mobile, or internal notes.
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function customerReminder(array $record, int $daysLeft, ?array $profile = []): array {
        $prof = self::normalizeProfile($profile);
        $rawType = strtolower(self::cleanSingleLine($record['type'] ?? 'vehicle'));
        $isHealth = ($rawType === 'health');
        $typeLower = $isHealth ? 'health' : ($rawType === 'vehicle' ? 'vehicle' : 'insurance');
        $headingType = $isHealth ? 'health' : ($rawType === 'vehicle' ? 'vehicle' : 'personal');

        $insurer = self::cleanSingleLine($record['insurer'] ?? '');
        $firstName = self::extractFirstName((string)($record['fullName'] ?? ($record['full_name'] ?? '')));
        $expiryRaw = (string)($record['expiryDate'] ?? ($record['expiry_date'] ?? ''));
        $formattedDate = self::formatDateIst($expiryRaw);
        $timingPhrase = self::resolveTimingPhrase($daysLeft);

        $subjectBase = "Your {$headingType} insurance {$timingPhrase}";
        $subject = self::cleanSingleLine($insurer !== '' ? "{$subjectBase} · {$insurer}" : $subjectBase);
        $heading = $subjectBase;

        $policyFull = (string)($record['policyNumber'] ?? ($record['policy_number'] ?? ''));
        $last4 = self::policyLast4($policyFull);
        $policySummary = $last4 !== '' ? "ending {$last4}" : 'on file';

        $preheader = $last4 !== ''
            ? "Policy ending {$last4} is due on {$formattedDate}. Renew in minutes with one call."
            : "Your policy is due on {$formattedDate}. Renew in minutes with one call.";

        $openingLine = self::resolveCustomerOpeningLine($daysLeft);

        $vehicleNumber = self::cleanSingleLine($record['vehicleNumber'] ?? ($record['vehicle_number'] ?? ''));
        $specificLabel = $isHealth ? 'Insured member' : ($rawType === 'vehicle' ? 'Vehicle' : 'Policy type');
        $specificValue = $isHealth
            ? self::resolveHealthMemberName($record)
            : ($rawType === 'vehicle'
                ? ($vehicleNumber !== '' ? $vehicleNumber : 'On file')
                : ($typeLower !== '' ? ucfirst($typeLower) : 'Personal'));

        $daysLeftLabel = $daysLeft === 1
            ? '1 day left'
            : ($daysLeft >= 0 ? "{$daysLeft} days left" : abs($daysLeft) . ' days overdue');

        $rows = [
            ['label' => 'Insurer', 'value' => $insurer !== '' ? $insurer : 'On file'],
            ['label' => 'Policy number', 'value' => $policySummary],
            ['label' => $specificLabel, 'value' => $specificValue],
            ['label' => 'Expires on', 'value' => "{$formattedDate} ({$daysLeftLabel})"],
        ];

        $noteLine = $isHealth
            ? 'Renewing on time helps you avoid a break in your cover.'
            : 'Valid motor insurance is required to drive in India. Renewing before the date avoids a gap in cover.';

        $telHref = self::sanitizeTelHref($prof['contactNumber']);
        $buttonsHtml = '';
        $btnCells = [];
        if ($telHref !== '' && $prof['contactNumber'] !== '') {
            $btnCells[] = '<td style="padding:0 10px 10px 0;">'
                . '<a href="tel:' . self::esc($telHref) . '" style="display:inline-block;background-color:#17325f;color:#ffffff;text-decoration:none;font-size:14px;font-weight:700;padding:12px 18px;border-radius:8px;line-height:18px;">'
                . 'Call ' . self::esc($prof['contactNumber'])
                . '</a></td>';
        }
        if ($prof['email'] !== '') {
            $btnCells[] = '<td style="padding:0 10px 10px 0;">'
                . '<a href="mailto:' . self::esc($prof['email']) . '" style="display:inline-block;background-color:#ffffff;color:#17325f;text-decoration:none;font-size:14px;font-weight:700;padding:11px 18px;border-radius:8px;border:1px solid #17325f;line-height:18px;">'
                . 'Email us'
                . '</a></td>';
        }
        if (!empty($btnCells)) {
            $buttonsHtml = '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin-top:20px;border-collapse:collapse;"><tr>'
                . implode('', $btnCells)
                . '</tr></table>';
        }

        $bodyHtml = '<h1 style="margin:0 0 14px 0;font-size:20px;line-height:26px;font-weight:700;color:#14233f;">' . self::esc($heading) . '</h1>'
            . '<p style="margin:0 0 12px 0;font-size:15px;line-height:22px;color:#14233f;">Hello ' . self::esc($firstName) . ',</p>'
            . '<p style="margin:0 0 18px 0;font-size:15px;line-height:22px;color:#334155;">' . self::esc($openingLine) . '</p>'
            . self::renderDetailRowsHtml($rows)
            . '<p style="margin:16px 0 0 0;font-size:14px;line-height:21px;color:#475569;">' . self::esc($noteLine) . '</p>'
            . $buttonsHtml;

        $addressLine = $prof['address'] !== ''
            ? 'Khanna Travels · ' . $prof['address']
            : 'Khanna Travels';
        $footerHtml = '<div style="margin:0 0 6px 0;color:#334155;font-weight:600;font-size:12px;line-height:18px;">' . self::esc($addressLine) . '</div>'
            . '<div style="margin:0;color:#64748b;font-size:12px;line-height:18px;">You\'re getting this because you asked us to remind you about this policy. Reply STOP and we\'ll stop sending reminders.</div>';

        $html = self::wrapHtmlShell($subject, $preheader, $bodyHtml, $footerHtml);

        $textLines = [
            'Khanna Travels - Holidays redefined',
            '',
            $heading,
            '',
            "Hello {$firstName},",
            '',
            $openingLine,
            '',
        ];
        foreach ($rows as $row) {
            $textLines[] = $row['label'] . ': ' . $row['value'];
        }
        $textLines[] = '';
        $textLines[] = $noteLine;
        if ($telHref !== '' && $prof['contactNumber'] !== '') {
            $textLines[] = '';
            $textLines[] = 'Call ' . $prof['contactNumber'] . ': tel:' . $telHref;
        }
        if ($prof['email'] !== '') {
            $textLines[] = 'Email us: mailto:' . $prof['email'];
        }
        $textLines[] = '';
        $textLines[] = $addressLine;
        $textLines[] = "You're getting this because you asked us to remind you about this policy. Reply STOP and we'll stop sending reminders.";

        return [
            'subject' => $subject,
            'html'    => $html,
            'text'    => self::wrapPlainText(implode("\n", $textLines)),
        ];
    }

    /**
     * Builds the internal Customer Care reminder follow-up email.
     * Status: 'sent' | 'not_sent_no_consent' | 'failed'
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function careReminder(
        array $record,
        int $daysLeft,
        ?array $profile = [],
        string $customerCopyStatus = 'not_sent_no_consent',
        ?string $appUrl = null
    ): array {
        $rawType = strtolower(self::cleanSingleLine($record['type'] ?? 'vehicle'));
        $isHealth = ($rawType === 'health');
        $typeCap = $isHealth ? 'Health' : ($rawType === 'vehicle' ? 'Vehicle' : 'Personal');

        $fullName = self::cleanSingleLine($record['fullName'] ?? ($record['full_name'] ?? ''));
        if ($fullName === '') {
            $fullName = 'Customer';
        }
        $mobile = self::cleanSingleLine($record['phone'] ?? '');
        $email = self::cleanSingleLine($record['email'] ?? '');
        $insurer = self::cleanSingleLine($record['insurer'] ?? '');
        $policyNumber = self::cleanSingleLine($record['policyNumber'] ?? ($record['policy_number'] ?? ''));
        $vehicleNumber = self::cleanSingleLine($record['vehicleNumber'] ?? ($record['vehicle_number'] ?? ''));
        $expiryRaw = (string)($record['expiryDate'] ?? ($record['expiry_date'] ?? ''));
        $formattedDate = self::formatDateIst($expiryRaw);
        $notes = self::cleanMultilineText($record['notes'] ?? '');

        $timingPhrase = self::resolveTimingPhrase($daysLeft);
        $subject = self::cleanSingleLine("[Reminder] {$fullName} · {$typeCap} insurance {$timingPhrase}");

        $statusChipMap = [
            'sent' => [
                'label' => 'Customer copy sent',
                'bg'    => '#dcfce7',
                'color' => '#166534',
                'bd'    => '#bbf7d0',
            ],
            'failed' => [
                'label' => 'Customer copy failed',
                'bg'    => '#fee2e2',
                'color' => '#991b1b',
                'bd'    => '#fecaca',
            ],
            'not_sent_no_consent' => [
                'label' => 'Customer copy not sent (no consent)',
                'bg'    => '#f1f5f9',
                'color' => '#334155',
                'bd'    => '#cbd5e1',
            ],
        ];
        $chip = $statusChipMap[$customerCopyStatus] ?? $statusChipMap['not_sent_no_consent'];

        $specificLabel = $isHealth ? 'Insured member' : ($rawType === 'vehicle' ? 'Vehicle' : 'Policy detail');
        $specificValue = $isHealth
            ? self::resolveHealthMemberName($record)
            : ($rawType === 'vehicle'
                ? ($vehicleNumber !== '' ? $vehicleNumber : 'Not specified')
                : ($typeCap));

        $typeAndInsurer = "{$typeCap} insurance" . ($insurer !== '' ? " · {$insurer}" : '');
        $daysLeftLabel = $daysLeft === 1
            ? 'tomorrow'
            : ($daysLeft === 0 ? 'today' : ($daysLeft > 1 ? "in {$daysLeft} days" : abs($daysLeft) . ' days ago'));

        $rows = [
            ['label' => 'Customer', 'value' => $fullName],
            ['label' => 'Mobile', 'value' => $mobile !== '' ? $mobile : 'Not provided'],
            ['label' => 'Email', 'value' => $email !== '' ? $email : 'Not provided'],
            ['label' => 'Type and insurer', 'value' => $typeAndInsurer],
            ['label' => 'Policy number', 'value' => $policyNumber !== '' ? $policyNumber : 'Not specified'],
            ['label' => $specificLabel, 'value' => $specificValue],
            ['label' => 'Expires on', 'value' => "{$formattedDate} ({$daysLeftLabel})"],
            ['label' => 'Notes', 'value' => $notes !== '' ? $notes : 'None', 'multiline' => true],
        ];

        $resolvedAppUrl = $appUrl !== null
            ? trim($appUrl)
            : trim((string)($GLOBALS['config']['mail']['app_url'] ?? ''));

        $openBtnHtml = '';
        $openUrl = '';
        if ($resolvedAppUrl !== '' && preg_match('#^https?://#i', $resolvedAppUrl) && filter_var($resolvedAppUrl, FILTER_VALIDATE_URL)) {
            $recId = (int)($record['id'] ?? ($record['_id'] ?? 0));
            $baseClean = rtrim(self::cleanSingleLine($resolvedAppUrl), '/');
            $openUrl = $recId > 0 ? "{$baseClean}/?record={$recId}#personal" : "{$baseClean}/#personal";
            $openBtnHtml = '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin-top:20px;border-collapse:collapse;"><tr><td>'
                . '<a href="' . self::esc($openUrl) . '" style="display:inline-block;background-color:#17325f;color:#ffffff;text-decoration:none;font-size:14px;font-weight:700;padding:12px 18px;border-radius:8px;line-height:18px;">'
                . 'Open record'
                . '</a></td></tr></table>';
        }

        $bodyHtml = '<h1 style="margin:0 0 10px 0;font-size:20px;line-height:26px;font-weight:700;color:#14233f;">Reminder to follow up</h1>'
            . '<div style="margin:0 0 18px 0;">'
            . '<span style="display:inline-block;background-color:' . $chip['bg'] . ';color:' . $chip['color'] . ';border:1px solid ' . $chip['bd'] . ';font-size:13px;font-weight:700;line-height:18px;padding:4px 12px;border-radius:999px;">'
            . self::esc($chip['label'])
            . '</span></div>'
            . self::renderDetailRowsHtml($rows)
            . $openBtnHtml;

        $footerText = "Internal email. Contains customer details, so don't forward it outside Khanna Travels.";
        $footerHtml = '<div style="margin:0;color:#475569;font-size:12px;line-height:18px;">' . self::esc($footerText) . '</div>';

        $preheader = "Reminder to follow up: {$fullName} - {$typeAndInsurer} ({$formattedDate}).";
        $html = self::wrapHtmlShell($subject, $preheader, $bodyHtml, $footerHtml);

        $textLines = [
            'Khanna Travels - Holidays redefined',
            '',
            'Reminder to follow up',
            'Status: ' . $chip['label'],
            '',
        ];
        foreach ($rows as $row) {
            $textLines[] = $row['label'] . ': ' . $row['value'];
        }
        if ($openUrl !== '') {
            $textLines[] = '';
            $textLines[] = 'Open record: ' . $openUrl;
        }
        $textLines[] = '';
        $textLines[] = $footerText;

        return [
            'subject' => $subject,
            'html'    => $html,
            'text'    => self::wrapPlainText(implode("\n", $textLines)),
        ];
    }

    /**
     * Builds the diagnostic Test Email (same clean design, no customer data).
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function testEmail(?array $profile = [], ?array $mailInfo = null): array {
        $prof = self::normalizeProfile($profile);
        $info = $mailInfo ?? ($GLOBALS['config']['mail'] ?? []);

        $istNow = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A \I\S\T');
        $subject = self::cleanSingleLine("Khanna Travels · Test email ({$istNow})");

        $host = self::cleanSingleLine($info['host'] ?? '');
        $port = (int)($info['port'] ?? 587);
        $secure = strtoupper(self::cleanSingleLine($info['secure'] ?? 'tls'));

        $rows = [
            ['label' => 'Email status', 'value' => 'Test email'],
            ['label' => 'SMTP host', 'value' => $host !== '' ? $host : 'Not configured'],
            ['label' => 'Port & TLS', 'value' => ($port > 0 ? $port : 587) . ' · ' . ($secure ?: 'TLS')],
            ['label' => 'Profile reply-to', 'value' => $prof['email'] !== '' ? $prof['email'] : 'Not set'],
            ['label' => 'Generated at', 'value' => $istNow],
        ];

        $bodyHtml = '<h1 style="margin:0 0 12px 0;font-size:20px;line-height:26px;font-weight:700;color:#14233f;">Test email</h1>'
            . '<p style="margin:0 0 18px 0;font-size:15px;line-height:22px;color:#334155;">This is a test email from Khanna Travels verifying SMTP delivery, TLS encryption, and HTML layout. No customer data is included.</p>'
            . self::renderDetailRowsHtml($rows);

        $addressLine = $prof['address'] !== ''
            ? 'Khanna Travels · ' . $prof['address']
            : 'Khanna Travels';
        $footerHtml = '<div style="margin:0 0 4px 0;color:#334155;font-weight:600;font-size:12px;line-height:18px;">' . self::esc($addressLine) . '</div>'
            . '<div style="margin:0;color:#64748b;font-size:12px;line-height:18px;">Test email notification. No customer details included.</div>';

        $html = self::wrapHtmlShell($subject, 'Khanna Travels test email confirming SMTP delivery works.', $bodyHtml, $footerHtml);

        $textLines = [
            'Khanna Travels - Holidays redefined',
            '',
            'Test email',
            '',
            'This is a test email from Khanna Travels verifying SMTP delivery, TLS encryption, and layout. No customer data is included.',
            '',
        ];
        foreach ($rows as $row) {
            $textLines[] = $row['label'] . ': ' . $row['value'];
        }
        $textLines[] = '';
        $textLines[] = $addressLine;

        return [
            'subject' => $subject,
            'html'    => $html,
            'text'    => self::wrapPlainText(implode("\n", $textLines)),
        ];
    }
}
