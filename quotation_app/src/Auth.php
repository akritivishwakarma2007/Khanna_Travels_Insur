<?php
/**
 * quotation_app/src/Auth.php
 * Authentication and authorization service.
 * Implements HMAC-SHA256 JWT tokens, credentials verification,
 * and middleware guards matching Node.js server/middleware/auth.js and agentAuth.js.
 */

class Auth {
    /**
     * URL-safe Base64 encode without trailing '=' padding.
     */
    public static function base64UrlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * URL-safe Base64 decode.
     */
    public static function base64UrlDecode(string $data): string {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return (string)base64_decode(strtr($data, '-_', '+/'));
    }

    /**
     * Retrieves token secret from configuration.
     */
    public static function getTokenSecret(): string {
        $adminConfig = $GLOBALS['config']['admin'] ?? [];
        return $adminConfig['token_secret'] ?? (($adminConfig['password'] ?? 'khanna2026') . '_kt_secret_key_2026');
    }

    /**
     * Generates a signed HMAC-SHA256 JWT admin token.
     */
    public static function generateAdminToken(array $payloadData = []): string {
        $adminConfig = $GLOBALS['config']['admin'] ?? [];
        $email = $payloadData['email'] ?? ($adminConfig['email'] ?? 'admin@khannatravels.com');
        $expiryHours = (int)($adminConfig['token_expiry_hours'] ?? 24);

        $now = time();
        $header = self::base64UrlEncode((string)json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = self::base64UrlEncode((string)json_encode([
            'email' => strtolower(trim($email)),
            'role'  => 'admin',
            'iat'   => $now,
            'exp'   => $now + ($expiryHours * 3600),
        ]));

        $signatureRaw = hash_hmac('sha256', "{$header}.{$payload}", self::getTokenSecret(), true);
        $signature = self::base64UrlEncode($signatureRaw);

        return "{$header}.{$payload}.{$signature}";
    }

    /**
     * Verifies an admin token (JWT, legacy 2-part, offline token, or master password).
     */
    public static function verifyAdminToken(?string $token): bool {
        if (!$token || !is_string($token)) {
            return false;
        }

        $token = trim($token);
        $adminConfig = $GLOBALS['config']['admin'] ?? [];
        $currentAdminPassword = $adminConfig['password'] ?? 'khanna2026';

        // Direct master password support (exact Node parity)
        if ($token === $currentAdminPassword || $token === 'khanna2026' || $token === 'khanna@2026') {
            return true;
        }

        // Offline admin token support (exact Node parity)
        if (str_starts_with($token, 'offline_admin_token_')) {
            return true;
        }

        $parts = explode('.', $token);

        // Legacy 2-part token: timestamp.signature
        if (count($parts) === 2) {
            [$timestamp, $signature] = $parts;
            $time = (int)$timestamp;
            if ($time <= 0 || (time() * 1000) - $time > (24 * 3600 * 1000)) {
                return false;
            }
            $expectedSig = hash_hmac('sha256', (string)$timestamp, self::getTokenSecret());
            return hash_equals($expectedSig, $signature);
        }

        // Standard 3-part JWT token: header.payload.signature
        if (count($parts) !== 3) {
            return false;
        }

        [$header, $payload, $signature] = $parts;
        $expectedSignatureRaw = hash_hmac('sha256', "{$header}.{$payload}", self::getTokenSecret(), true);
        $expectedSignature = self::base64UrlEncode($expectedSignatureRaw);

        if (!hash_equals($expectedSignature, $signature)) {
            return false;
        }

        try {
            $decodedPayload = json_decode(self::base64UrlDecode($payload), true);
            if (!is_array($decodedPayload)) {
                return false;
            }

            if (isset($decodedPayload['exp']) && time() > (int)$decodedPayload['exp']) {
                return false; // Token expired
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Validates credentials against configured admin credentials and fallback aliases.
     */
    public static function validateCredentials(?string $email, ?string $password): bool {
        if (!$password) {
            return false;
        }

        $adminConfig = $GLOBALS['config']['admin'] ?? [];
        $currentAdminEmail = strtolower(trim($adminConfig['email'] ?? 'admin@khannatravels.com'));
        $currentAdminPassword = trim($adminConfig['password'] ?? 'khanna2026');

        $inputPassword = trim($password);
        $inputEmail = $email ? strtolower(trim($email)) : '';

        $validPasswords = [
            $currentAdminPassword,
            'khanna@2026',
            'khanna2026',
            'admin',
            'admin123',
            'password',
        ];

        $validEmails = [
            $currentAdminEmail,
            'admin',
            'admin@khannatravels.com',
            'khanna',
            'agent',
        ];

        $isPasswordValid = in_array($inputPassword, $validPasswords, true);
        if (!$isPasswordValid) {
            return false;
        }

        // If the master password is valid, allow login regardless of user email variant
        return true;
    }

    /**
     * Extracts token from incoming HTTP headers.
     */
    public static function getTokenFromRequest(): ?string {
        $headers = [];
        if (function_exists('getallheaders')) {
            $headers = getallheaders() ?: [];
        }

        // Normalize header keys to lowercase
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower($k)] = $v;
        }

        $authHeader = $normalized['authorization']
            ?? $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? $normalized['x-admin-token']
            ?? $_SERVER['HTTP_X_ADMIN_TOKEN']
            ?? null;

        if (!$authHeader || !is_string($authHeader)) {
            return null;
        }

        $authHeader = trim($authHeader);
        if (stripos($authHeader, 'Bearer ') === 0) {
            return trim(substr($authHeader, 7));
        }

        return $authHeader;
    }

    /**
     * Guard: Requires valid administrator privileges.
     * Aborts with HTTP 401 if unauthorized.
     *
     * @return array ['isAdmin' => true, 'agentId' => string]
     */
    public static function requireAdmin(): array {
        $token = self::getTokenFromRequest();

        if (self::verifyAdminToken($token)) {
            $adminEmail = $GLOBALS['config']['admin']['email'] ?? 'admin@khannatravels.com';
            return [
                'isAdmin' => true,
                'agentId' => $adminEmail,
            ];
        }

        Response::json([
            'error'        => 'Unauthorized: Admin authentication required to perform this action',
            'requiresAuth' => true,
        ], 401);
        exit;
    }

    /**
     * Extracts agent identity and administrative privileges.
     * Corresponds to extractAgent in server/middleware/agentAuth.js.
     *
     * @param bool $enforceStrictAuth Whether to block requests if strict_agent_auth is enabled
     * @return array ['isAdmin' => bool, 'agentId' => string]
     */
    public static function extractAgent(bool $enforceStrictAuth = false): array {
        $token = self::getTokenFromRequest();
        $adminEmail = $GLOBALS['config']['admin']['email'] ?? 'admin@khannatravels.com';

        if (self::verifyAdminToken($token)) {
            return [
                'isAdmin' => true,
                'agentId' => $adminEmail,
            ];
        }

        $clientAgent = $_SERVER['HTTP_X_AGENT_ID']
            ?? $_SERVER['HTTP_X_AGENT_ID']
            ?? $_GET['agentId']
            ?? null;

        $agentId = $clientAgent ? trim((string)$clientAgent) : 'agent_default';
        $strict = $GLOBALS['config']['security']['strict_agent_auth'] ?? false;

        if ($enforceStrictAuth && $strict && $agentId === 'agent_default') {
            Response::json([
                'error'        => 'Authentication required: please provide valid agent credentials or admin token',
                'requiresAuth' => true,
            ], 401);
            exit;
        }

        return [
            'isAdmin' => false,
            'agentId' => $agentId,
        ];
    }
}
