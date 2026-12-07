<?php
/**
 * quotation_app/src/Services/MailService.php
 * Secure SMTP mail delivery wrapper powered by PHPMailer.
 *
 * Security & privacy guarantees:
 * - Enforces SMTP over TLS only ('ssl' SMTPS or 'tls' STARTTLS); plaintext SMTP is disallowed.
 * - Strict socket & execution timeouts (15s).
 * - Never logs message bodies, credentials, or personal data / email addresses.
 * - dry_run=true writes a short log line only with no recipient address or body.
 */

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/EmailTemplates.php';

class MailService {
    public const DEFAULT_TIMEOUT_SECONDS = 15;

    /**
     * Retrieves normalized mail configuration from $GLOBALS['config']['mail'] or override.
     */
    public static function getConfig(?array $override = null): array {
        $cfg = $override ?? ($GLOBALS['config']['mail'] ?? []);
        $envDryRun = getenv('DRY_RUN');
        $dryRun = $cfg['dry_run'] ?? false;
        if ($envDryRun !== false && $envDryRun !== '') {
            $dryRun = filter_var($envDryRun, FILTER_VALIDATE_BOOLEAN);
        }

        return [
            'host'          => trim((string)($cfg['host'] ?? '')),
            'port'          => (int)($cfg['port'] ?? 587),
            'secure'        => strtolower(trim((string)($cfg['secure'] ?? 'tls'))),
            'username'      => trim((string)($cfg['username'] ?? '')),
            'password'      => (string)($cfg['password'] ?? ''),
            'from'          => trim((string)($cfg['from'] ?? '')),
            'customer_care' => trim((string)($cfg['customer_care'] ?? '')),
            'app_url'       => trim((string)($cfg['app_url'] ?? '')),
            'dry_run'       => (bool)$dryRun,
        ];
    }

    /**
     * Resolves PHPMailer encryption mode; enforces TLS-only ('ssl' or 'tls').
     *
     * @throws InvalidArgumentException if an insecure or unsupported mode is configured
     */
    public static function resolveTlsEncryption(string $secure): string {
        $normalized = strtolower(trim($secure));
        if ($normalized === 'ssl' || $normalized === 'smtps') {
            return PHPMailer::ENCRYPTION_SMTPS;
        }
        if ($normalized === 'tls' || $normalized === 'starttls' || $normalized === '') {
            return PHPMailer::ENCRYPTION_STARTTLS;
        }
        throw new InvalidArgumentException("Unsupported mail.secure mode; only 'ssl' or 'tls' is permitted.");
    }

    /**
     * Parses a "Display Name <email@domain>" or plain "email@domain" string.
     *
     * @return array{email: string, name: string}
     */
    public static function parseAddress(string $rawAddress): array {
        $raw = trim($rawAddress);
        if (preg_match('/^(.+?)\s*<([^>]+)>$/', $raw, $m)) {
            $name = trim($m[1], " \t\n\r\0\x0B\"'");
            $email = trim($m[2]);
            return ['email' => $email, 'name' => $name];
        }
        return ['email' => $raw, 'name' => ''];
    }

    /**
     * Strips email addresses, newlines, and excessive text so error logs never leak PII or message bodies.
     */
    public static function sanitizeError(string $message): string {
        $clean = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[redacted-email]', $message) ?? $message;
        $clean = preg_replace('/[\r\n\t]+/', ' ', $clean) ?? $clean;
        $clean = trim($clean);
        if (strlen($clean) > 200) {
            $clean = substr($clean, 0, 197) . '...';
        }
        return $clean !== '' ? $clean : 'SMTP delivery failed';
    }

    /**
     * Sends a plain-text UTF-8 email using PHPMailer over TLS.
     *
     * @param string      $to          Recipient email address
     * @param string      $subject     Email subject
     * @param string      $textBody    Plain-text body
     * @param array       $context     Optional non-PII logging tags: ['kind' => ..., 'ref' => ..., 'dryRun' => ?bool, 'config' => ?array]
     * @return array{success: bool, dryRun: bool, error: ?string}
     */
    public static function sendPlainText(string $to, string $subject, string $textBody, array $context = []): array {
        return self::deliver($to, $subject, $textBody, false, $context);
    }

    /**
     * Sends a multipart HTML + plain-text email over TLS-only SMTP with safe headers & optional embedded CID logo.
     *
     * @return array{success: bool, dryRun: bool, error: ?string}
     */
    public static function sendMultipart(
        string $to,
        string $subject,
        string $htmlBody,
        string $textBody,
        array $context = []
    ): array {
        $context['textBody'] = $textBody;
        return self::deliver($to, $subject, $htmlBody, true, $context);
    }

    /**
     * Builds and configures a PHPMailer instance without calling send() (also usable for MIME preSend tests).
     */
    public static function prepareMailer(
        string $to,
        string $subject,
        string $body,
        bool $isHtml,
        array $context = [],
        ?array $cfgOverride = null
    ): PHPMailer {
        $cfg = self::getConfig($cfgOverride ?? ($context['config'] ?? null));
        $recipient = EmailTemplates::cleanSingleLine($to);
        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid recipient email address');
        }

        if ($cfg['host'] === '' || $cfg['username'] === '' || $cfg['password'] === '') {
            throw new InvalidArgumentException('SMTP settings are not configured');
        }

        $encryption = self::resolveTlsEncryption($cfg['secure']);

        // From stays strictly the authenticated mailbox from config (mail.from, falling back to mail.username).
        $fromSource = $cfg['from'] !== ''
            ? $cfg['from']
            : (filter_var($cfg['username'], FILTER_VALIDATE_EMAIL)
                ? 'Khanna Travels <' . $cfg['username'] . '>'
                : $cfg['username']);
        $from = self::parseAddress($fromSource);
        if ($from['email'] === '' || !filter_var($from['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid mail.from email address');
        }
        $fromName = EmailTemplates::cleanSingleLine($from['name'] !== '' ? $from['name'] : 'Khanna Travels');

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->SMTPDebug = 0; // Never dump SMTP transcripts containing addresses/bodies
        $mail->Host = $cfg['host'];
        $mail->Port = $cfg['port'] > 0 ? $cfg['port'] : ($encryption === PHPMailer::ENCRYPTION_SMTPS ? 465 : 587);
        $mail->SMTPAuth = true;
        $mail->Username = $cfg['username'];
        $mail->Password = $cfg['password'];
        $mail->SMTPSecure = $encryption;
        $mail->SMTPAutoTLS = true;
        $mail->Timeout = self::DEFAULT_TIMEOUT_SECONDS;
        $mail->getSMTPInstance()->Timelimit = self::DEFAULT_TIMEOUT_SECONDS;

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $mail->setFrom($from['email'], $fromName);

        $replyToRaw = EmailTemplates::cleanSingleLine($context['replyTo'] ?? '');
        if ($replyToRaw !== '' && filter_var($replyToRaw, FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo($replyToRaw, $fromName);
        }

        $listUnsub = EmailTemplates::cleanSingleLine($context['listUnsubscribe'] ?? '');
        if ($listUnsub !== '' && filter_var($listUnsub, FILTER_VALIDATE_EMAIL)) {
            $mail->addCustomHeader('List-Unsubscribe', "<mailto:{$listUnsub}>");
        }

        $mail->addAddress($recipient);
        $mail->Subject = EmailTemplates::cleanSingleLine($subject);

        if ($isHtml) {
            $mail->isHTML(true);
            $mail->Body = $body;
            $textAlt = (string)($context['textBody'] ?? '');
            $mail->AltBody = $textAlt !== '' ? $textAlt : trim(strip_tags($body));

            $logoPath = EmailTemplates::getEmbeddedLogoPath();
            if ($logoPath !== null && str_contains($body, 'cid:' . EmailTemplates::EMAIL_LOGO_CID)) {
                $mail->addEmbeddedImage(
                    $logoPath,
                    EmailTemplates::EMAIL_LOGO_CID,
                    'email-logo.png',
                    PHPMailer::ENCODING_BASE64,
                    'image/png'
                );
            }
        } else {
            $mail->isHTML(false);
            $mail->Body = $body;
        }

        return $mail;
    }

    /**
     * Shared delivery path for both plain-text and multipart HTML+text emails.
     *
     * @return array{success: bool, dryRun: bool, error: ?string}
     */
    private static function deliver(string $to, string $subject, string $body, bool $isHtml, array $context = []): array {
        $cfg = self::getConfig($context['config'] ?? null);
        $isDryRun = array_key_exists('dryRun', $context) && $context['dryRun'] !== null
            ? (bool)$context['dryRun']
            : $cfg['dry_run'];

        $kind = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($context['kind'] ?? 'mail')) ?: 'mail';
        $ref = preg_replace('/[^a-zA-Z0-9_#-]/', '', (string)($context['ref'] ?? '-')) ?: '-';

        if ($isDryRun) {
            // Short log line only: no recipient address, no subject, no body.
            error_log("[MailService] dry_run=true skipped email (kind={$kind}, ref={$ref})");
            return [
                'success' => true,
                'dryRun'  => true,
                'error'   => null,
            ];
        }

        $recipient = EmailTemplates::cleanSingleLine($to);
        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            error_log("[MailService] Invalid recipient address (kind={$kind}, ref={$ref})");
            return [
                'success' => false,
                'dryRun'  => false,
                'error'   => 'Invalid recipient email address',
            ];
        }

        if ($cfg['host'] === '' || $cfg['username'] === '' || $cfg['password'] === '') {
            error_log("[MailService] SMTP credentials missing in config (kind={$kind}, ref={$ref})");
            return [
                'success' => false,
                'dryRun'  => false,
                'error'   => 'SMTP settings are not configured',
            ];
        }

        if (!class_exists(PHPMailer::class)) {
            error_log("[MailService] PHPMailer dependency missing (kind={$kind}, ref={$ref})");
            return [
                'success' => false,
                'dryRun'  => false,
                'error'   => 'PHPMailer is not installed (run composer require phpmailer/phpmailer)',
            ];
        }

        try {
            $mail = self::prepareMailer($recipient, $subject, $body, $isHtml, $context, $cfg);
            $mail->send();

            return [
                'success' => true,
                'dryRun'  => false,
                'error'   => null,
            ];
        } catch (Throwable $e) {
            $safeError = self::sanitizeError($e->getMessage());
            error_log("[MailService] SMTP send failed (kind={$kind}, ref={$ref}): {$safeError}");
            return [
                'success' => false,
                'dryRun'  => false,
                'error'   => $safeError,
            ];
        }
    }
}
