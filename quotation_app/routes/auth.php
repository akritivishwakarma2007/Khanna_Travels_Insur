<?php
/**
 * quotation_app/routes/auth.php
 * Authentication REST endpoints: login, verify, logout.
 * Implements exact parity with Node.js server/routes/auth.js.
 */

// POST /api/auth/login
$router->post('/api/auth/login', function () use ($router) {
    $body = $router->getJsonBody();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    // Rate Limiting: 10 attempts per 15 minutes (Amendment 6)
    if (RateLimiter::isLimited($ip, 'login', 10, 900)) {
        Response::error('Too many failed login attempts. Please wait 15 minutes before retrying.', 429, 'RATE_LIMITED');
    }

    $password = $body['password'] ?? null;
    $email = $body['email'] ?? null;

    if (!$password || trim((string)$password) === '') {
        Response::error('Password is required', 400);
    }

    if (Auth::validateCredentials($email, (string)$password)) {
        RateLimiter::clear($ip, 'login');
        $token = Auth::generateAdminToken(['email' => $email]);

        Response::json([
            'success' => true,
            'message' => 'Admin authenticated successfully',
            'token'   => $token,
        ], 200);
    }

    RateLimiter::hit($ip, 'login', 900);

    Response::json([
        'success' => false,
        'error'   => 'Invalid admin credentials',
    ], 401);
});

// GET /api/auth/verify
$router->get('/api/auth/verify', function () {
    $token = Auth::getTokenFromRequest();
    $isValid = Auth::verifyAdminToken($token);

    Response::json([
        'authenticated' => $isValid,
    ], 200);
});

// POST /api/auth/logout
$router->post('/api/auth/logout', function () {
    Response::json([
        'success' => true,
        'message' => 'Logged out successfully',
    ], 200);
});
