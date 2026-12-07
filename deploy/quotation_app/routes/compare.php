<?php
/**
 * quotation_app/routes/compare.php
 * Handles POST /api/compare and POST /api/quote/compare.
 * Exact parity with Node.js server/routes/compare.js.
 */

$compareHandler = function () use ($router) {
    $body = $router->getJsonBody();

    try {
        $result = RateCalculator::compare($body);
        Response::json($result, 200);
    } catch (InvalidArgumentException $e) {
        Response::error($e->getMessage(), 400);
    } catch (Throwable $e) {
        error_log('[compare] Internal error: ' . $e->getMessage());
        Response::error($e->getMessage(), 500);
    }
};

$router->post('/api/compare', $compareHandler);
$router->post('/api/quote/compare', $compareHandler);
