<?php
require_once dirname(__DIR__) . '/src/bootstrap.php';
try {
    $pdo = Database::getConnection();
    echo "SUCCESS: Connected to MariaDB database: " . $GLOBALS['config']['db']['database'] . "\n";
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
