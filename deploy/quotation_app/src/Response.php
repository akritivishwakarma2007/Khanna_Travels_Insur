<?php
/**
 * quotation_app/src/Response.php
 * Unified HTTP JSON responder.
 * Complies with Amendment 2 (ISO timestamps with ms and Z)
 * and Amendment 3 (Decimal numeric casting, JSON column decoding, empty object handling).
 */

class Response {
    /**
     * Generates an ISO 8601 UTC timestamp with milliseconds and 'Z'.
     * Example: "2026-11-24T10:14:32.456Z"
     */
    public static function isoNow(): string {
        $micro = microtime(true);
        $seconds = (int)$micro;
        $ms = (int)round(($micro - $seconds) * 1000);
        if ($ms >= 1000) {
            $seconds++;
            $ms = 0;
        }
        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $ms);
    }

    /**
     * Formats a date string, DateTime, or Unix timestamp into ISO 8601 UTC with ms and 'Z'.
     */
    public static function formatIso(mixed $date): ?string {
        if ($date === null || $date === '') {
            return null;
        }

        try {
            if ($date instanceof DateTimeInterface) {
                $dt = (new DateTimeImmutable('@' . $date->getTimestamp()))->setTimezone(new DateTimeZone('UTC'));
                return $dt->format('Y-m-d\TH:i:s.v\Z');
            }

            if (is_numeric($date)) {
                $dt = new DateTimeImmutable("@{$date}", new DateTimeZone('UTC'));
                return $dt->format('Y-m-d\TH:i:s.000\Z');
            }

            $dt = new DateTimeImmutable((string)$date, new DateTimeZone('UTC'));
            return $dt->format('Y-m-d\TH:i:s.v\Z');
        } catch (Throwable) {
            return (string)$date;
        }
    }

    /**
     * Sends a JSON response with the specified HTTP status code.
     */
    public static function json(mixed $data, int $statusCode = 200, array $headers = []): void {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');

            foreach ($headers as $key => $val) {
                header("{$key}: {$val}");
            }
        }

        // JSON_PRESERVE_ZERO_FRACTION keeps 10.0 as 10.0
        // JSON_UNESCAPED_SLASHES prevents \/ escaping
        // JSON_UNESCAPED_UNICODE keeps UTF-8 characters crisp
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }

    /**
     * Sends a standardized JSON error response.
     */
    public static function error(string $message, int $statusCode = 500, ?string $code = null, ?array $details = null): void {
        $payload = ['error' => $message];

        if ($code !== null) {
            $payload['code'] = $code;
            $payload['message'] = $message;
        }

        if ($details !== null) {
            $payload['details'] = $details;
        }

        self::json($payload, $statusCode);
    }

    /**
     * Amendment 3: Casts DECIMAL strings to float/int, decodes JSON columns,
     * and guarantees both 'id' and '_id' exist on relational rows.
     */
    public static function sanitizeRow(array $row, array $decimalColumns = [], array $jsonColumns = []): array {
        if (isset($row['id']) && !isset($row['_id'])) {
            $row['_id'] = (string)$row['id'];
            $row['id'] = (int)$row['id'];
        }

        foreach ($decimalColumns as $col) {
            if (isset($row[$col]) && is_numeric($row[$col])) {
                $floatVal = (float)$row[$col];
                $row[$col] = (floor($floatVal) == $floatVal) ? (int)$floatVal : $floatVal;
            }
        }

        foreach ($jsonColumns as $col) {
            if (isset($row[$col])) {
                if (is_string($row[$col])) {
                    $decoded = json_decode($row[$col], true);
                    $row[$col] = $decoded !== null ? $decoded : $row[$col];
                }
            }
        }

        return $row;
    }
}
