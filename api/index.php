<?php
declare(strict_types=1);

// Public front controller: forwards API requests to the private app core.
$candidates = [
    getenv('QUOTATION_APP_DIR') ? getenv('QUOTATION_APP_DIR') . '/src/bootstrap.php' : null,
    // /home/USER/public_html/quotation/api -> /home/USER/quotation_app
    dirname(__DIR__, 3) . '/quotation_app/src/bootstrap.php',
    // /home/USER/public_html/api -> /home/USER/quotation_app
    dirname(__DIR__, 2) . '/quotation_app/src/bootstrap.php',
    // local repo layout
    dirname(__DIR__) . '/quotation_app/src/bootstrap.php',
];

$bootstrapFile = null;
foreach ($candidates as $candidate) {
    if ($candidate && file_exists($candidate)) {
        $bootstrapFile = $candidate;
        break;
    }
}

if (!$bootstrapFile) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'error' => 'Application bootstrap could not be located. Ensure quotation_app is installed outside public_html.'
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

/** @var Router $router */
$router = require $bootstrapFile;
$router->dispatch();