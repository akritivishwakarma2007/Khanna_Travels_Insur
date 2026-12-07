<?php
/**
 * router.php
 * Development router for PHP built-in web server (php -S).
 * Simulates Apache .htaccess URL rewriting for /api/* and serves static assets.
 */

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = rawurldecode($uri);

// Forward all /api/* requests to api/index.php
if (str_starts_with($uri, '/api')) {
    require __DIR__ . '/api/index.php';
    exit;
}

// Map root / to index.html
if ($uri === '/' || $uri === '') {
    require __DIR__ . '/index.html';
    exit;
}

// If physical file exists, let built-in server serve it
$filePath = __DIR__ . $uri;
if (file_exists($filePath) && !is_dir($filePath)) {
    return false;
}

http_response_code(404);
echo "404 Not Found";
