<?php
/**
 * quotation_app/src/Database.php
 * PDO connection manager for MariaDB/MySQL.
 * Strict prepared statements, utf8mb4, and UTC time_zone (+00:00).
 */

class Database {
    private static ?PDO $pdo = null;
    private static ?bool $connectionFailed = false;
    private static ?string $lastError = null;

    /**
     * Obtains the shared PDO instance.
     *
     * @return PDO
     * @throws RuntimeException if connection fails
     */
    public static function getConnection(): PDO {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $config = $GLOBALS['config']['db'] ?? [];
        $host     = $config['host'] ?? '127.0.0.1';
        $port     = $config['port'] ?? 3306;
        $database = $config['database'] ?? 'quotation_db';
        $username = $config['username'] ?? 'root';
        $password = $config['password'] ?? '';
        $charset  = $config['charset'] ?? 'utf8mb4';

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset={$charset}";

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            // Amendment 2: Set PDO connection time_zone to UTC (+00:00)
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset} COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'",
            PDO::ATTR_TIMEOUT            => 4,
        ];

        try {
            self::$pdo = new PDO($dsn, $username, $password, $options);
            self::$connectionFailed = false;
            self::$lastError = null;
            return self::$pdo;
        } catch (PDOException $e) {
            self::$connectionFailed = true;
            self::$lastError = $e->getMessage();
            throw new RuntimeException("Database connection failed: " . $e->getMessage(), 503, $e);
        }
    }

    /**
     * Checks if the database is reachable.
     */
    public static function isConnected(): bool {
        try {
            $pdo = self::getConnection();
            $stmt = $pdo->query("SELECT 1");
            return $stmt !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Measures database ping latency in milliseconds.
     */
    public static function pingMs(): ?int {
        try {
            $start = microtime(true);
            $pdo = self::getConnection();
            $pdo->query("SELECT 1");
            return max(1, (int)round((microtime(true) - $start) * 1000));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns the last error message if connection failed.
     */
    public static function getLastError(): ?string {
        return self::$lastError;
    }
}
