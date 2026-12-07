<?php
/**
 * quotation_app/src/Crypto.php
 * Application-level AES-256-GCM encryption at rest.
 * 100% binary and string format compatible with Node.js server/utils/crypto.js.
 */

class Crypto {
    private const ALGORITHM = 'aes-256-gcm';
    private const IV_LENGTH = 12; // 96-bit IV recommended for GCM
    private const TAG_LENGTH = 16; // 128-bit authentication tag

    /**
     * Derives a 32-byte raw binary key via SHA-256 hash.
     */
    private static function getDerivedKey(?string $customKey = null): string {
        $envKey = $customKey ?? ($GLOBALS['config']['security']['data_encryption_key'] ?? 'khanna_travels_default_secure_key_2026');
        return hash('sha256', $envKey, true); // true = raw 32-byte binary
    }

    /**
     * Encrypts a string using AES-256-GCM.
     * Output format: "ivHex:authTagHex:ciphertextHex" (identical to server/utils/crypto.js)
     */
    public static function encryptText(?string $text, ?string $customKey = null): ?string {
        if ($text === null) return null;

        $key = self::getDerivedKey($customKey);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            (string)$text,
            self::ALGORITHM,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false) {
            error_log('[Crypto] Encryption error: ' . openssl_error_string());
            return null;
        }

        return bin2hex($iv) . ':' . bin2hex($tag) . ':' . bin2hex($ciphertext);
    }

    /**
     * Decrypts an encrypted string produced by encryptText.
     */
    public static function decryptText(?string $encryptedStr, ?string $customKey = null): ?string {
        if (!$encryptedStr || !is_string($encryptedStr)) return null;

        $parts = explode(':', $encryptedStr);
        if (count($parts) !== 3) return null;

        [$ivHex, $tagHex, $cipherHex] = $parts;
        $key = self::getDerivedKey($customKey);

        $iv = hex2bin($ivHex);
        $tag = hex2bin($tagHex);
        $ciphertext = hex2bin($cipherHex);

        if ($iv === false || $tag === false || $ciphertext === false) {
            return null;
        }

        $decrypted = openssl_decrypt(
            $ciphertext,
            self::ALGORITHM,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return $decrypted !== false ? $decrypted : null;
    }

    /**
     * Encrypts an arbitrary JSON-serializable structure.
     */
    public static function encryptJson(mixed $data, ?string $customKey = null): ?string {
        if ($data === null) return null;
        return self::encryptText(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $customKey);
    }

    /**
     * Decrypts an encrypted JSON string back into an array or primitive.
     */
    public static function decryptJson(?string $encryptedStr, ?string $customKey = null): mixed {
        if (!$encryptedStr) return null;
        $jsonStr = self::decryptText($encryptedStr, $customKey);
        return $jsonStr !== null ? json_decode($jsonStr, true) : null;
    }

    /**
     * Computes an HMAC-SHA256 blind index for exact search on encrypted values.
     * Used for searching encrypted passport numbers without exposing raw values.
     */
    public static function hmacBlindIndex(string $value, ?string $customSecret = null): string {
        $secret = $customSecret ?? ($GLOBALS['config']['security']['blind_index_secret'] ?? 'kt_blind_index_secret_2026');
        $normalized = strtoupper(trim($value));
        return hash_hmac('sha256', $normalized, $secret);
    }
}
