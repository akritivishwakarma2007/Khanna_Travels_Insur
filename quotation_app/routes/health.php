<?php
/**
 * quotation_app/routes/health.php
 * Handles GET /api/health
 */

$router->get('/api/health', function () {
    $dbConnected = Database::isConnected();

    Response::json([
        'status' => 'ok',
        'db'     => $dbConnected ? 'connected' : 'disconnected',
        'time'   => Response::isoNow(),
    ]);
});
