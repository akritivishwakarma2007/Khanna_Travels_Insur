<?php
/**
 * quotation_app/src/bootstrap.php
 * Application bootstrap, error handling, config loading, and class registration.
 */

declare(strict_types=1);

// Enforce UTC timezone globally
date_default_timezone_set('UTC');

// Load Composer dependencies (PHPMailer, Dompdf, PhpSpreadsheet, etc.)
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

// Locate and load private config
$configPath = dirname(__DIR__) . '/config.php';
if (!file_exists($configPath)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Application configuration file (config.php) is missing.'], JSON_UNESCAPED_SLASHES);
    exit;
}

$GLOBALS['config'] = require $configPath;

// Configure error reporting based on environment
$isDev = ($GLOBALS['config']['env'] ?? 'production') === 'development';
ini_set('display_errors', $isDev ? '1' : '0');
ini_set('display_startup_errors', $isDev ? '1' : '0');
error_reporting(E_ALL);

// Global uncaught exception and error handler
set_exception_handler(function (Throwable $e) use ($isDev) {
    error_log("[Khanna API Error] " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }

    $response = [
        'error' => $isDev ? $e->getMessage() : 'An internal server error occurred.'
    ];

    if ($isDev) {
        $response['trace'] = explode("\n", $e->getTraceAsString());
    }

    echo json_encode($response, JSON_UNESCAPED_SLASHES);
    exit;
});

// Autoloader for src/ classes
spl_autoload_register(function (string $className) {
    $srcDir = __DIR__;
    $cleanClass = ltrim($className, '\\');
    $rel = str_replace('\\', '/', $cleanClass) . '.php';
    $baseName = basename($rel);

    $candidates = [
        $srcDir . '/' . $rel,
        $srcDir . '/' . $baseName,
        $srcDir . '/Services/' . $baseName,
        $srcDir . '/Services/OCR/' . $baseName,
    ];

    foreach ($candidates as $file) {
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

// Instantiate the master Router
$router = new Router();

// Register routes
require_once dirname(__DIR__) . '/routes/health.php';
require_once dirname(__DIR__) . '/routes/auth.php';
require_once dirname(__DIR__) . '/routes/companies.php';
require_once dirname(__DIR__) . '/routes/plans.php';
require_once dirname(__DIR__) . '/routes/rates.php';
require_once dirname(__DIR__) . '/routes/compare.php';
require_once dirname(__DIR__) . '/routes/saved_quotes.php';
require_once dirname(__DIR__) . '/routes/quotes.php';
require_once dirname(__DIR__) . '/routes/policies.php';
require_once dirname(__DIR__) . '/routes/dashboard.php';
require_once dirname(__DIR__) . '/routes/passport.php';
require_once dirname(__DIR__) . '/routes/visa_links.php';
require_once dirname(__DIR__) . '/routes/admin_health.php';
require_once dirname(__DIR__) . '/routes/insurance.php';
require_once dirname(__DIR__) . '/routes/profile.php';

// Return router to caller
return $router;
