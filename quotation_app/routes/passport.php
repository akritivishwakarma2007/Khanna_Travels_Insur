<?php
/**
 * quotation_app/routes/passport.php
 * Passport OCR & Verification REST API.
 * In-memory file processing, rate limiting, and AZAPI/Gemini orchestration.
 * Exact parity with server/routes/passport.js.
 */

use Services\OCR\AddressParser;
use Services\OCR\OcrService;

// ── GET /api/passport/pincode/:pin — PIN code lookup ─────────────────────────
$router->get('/api/passport/pincode/:pin', function ($params) {
    $pin = preg_replace('/\D/', '', (string)($params['pin'] ?? ''));
    if (strlen($pin) !== 6) {
        Response::error('PIN code must be 6 digits', 400);
    }

    $result = AddressParser::lookupPinCode($pin);
    if (!$result) {
        Response::error('PIN code not found', 404);
    }

    Response::json($result);
});

// ── POST /api/passport/extract — OCR passport extraction ─────────────────────
$router->post('/api/passport/extract', function () {
    // Header requirement: Cache-Control: no-store
    header('Cache-Control: no-store');

    // Authentication: requires valid admin token OR an active agent (x-agent-id)
    $token = Auth::getTokenFromRequest();
    $agentId = $_SERVER['HTTP_X_AGENT_ID'] ?? ($_GET['agentId'] ?? null);
    if (!Auth::verifyAdminToken($token) && (!$agentId || $agentId === 'agent_default')) {
        Response::json([
            'error'        => 'Unauthorized: Admin authentication required to perform this action',
            'requiresAuth' => true,
        ], 401);
        exit;
    }

    // Rate Limiting: 30 requests / minute per client
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $rateLimitKey = 'passport:' . $ip;
    if (!RateLimiter::check($rateLimitKey, 30, 60)) {
        Response::json([
            'code'    => 'RATE_LIMITED',
            'message' => 'Rate limit exceeded. Please wait a minute before retrying.',
        ], 429);
        return;
    }

    $maxBytes = 10 * 1024 * 1024; // 10 MB

    // Fast check for oversized upload body
    if (isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > $maxBytes) {
        Response::json([
            'code'    => 'TOO_LARGE',
            'message' => 'File is larger than 10 MB.',
        ], 413);
        return;
    }

    // Inspect uploaded files from $_FILES
    if (empty($_FILES)) {
        Response::json([
            'code'    => 'NO_FILE',
            'message' => 'Attach the passport photo page.',
        ], 400);
        return;
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    $filesToProcess = [];

    // Helper to process a single $_FILES item
    $processFileItem = function ($fileItem) use (&$filesToProcess, $allowedMimes, $allowedExts, $maxBytes) {
        if (!isset($fileItem['name'])) {
            return;
        }

        if (($fileItem['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($fileItem['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE || ($fileItem['size'] ?? 0) > $maxBytes) {
            Response::json([
                'code'    => 'TOO_LARGE',
                'message' => 'File is larger than 10 MB.',
            ], 413);
            exit;
        }

        if (!isset($fileItem['tmp_name']) || empty($fileItem['tmp_name']) || $fileItem['error'] !== UPLOAD_ERR_OK) {
            return;
        }

        $origName = $fileItem['name'] ?? 'passport.jpg';
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        // Use finfo to check real MIME type
        $mime = $fileItem['type'] ?? 'application/octet-stream';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $detected = finfo_file($finfo, $fileItem['tmp_name']);
            finfo_close($finfo);
            if ($detected) {
                $mime = $detected;
            }
        }

        if (!in_array($mime, $allowedMimes, true) && !in_array($ext, $allowedExts, true)) {
            Response::json([
                'code'    => 'BAD_FILE',
                'message' => 'Upload a JPG, PNG, WEBP or PDF.',
            ], 400);
            exit;
        }

        // Read strictly into memory (zero persistence on disk)
        $buffer = file_get_contents($fileItem['tmp_name']);
        if ($buffer === false || strlen($buffer) === 0) {
            return;
        }

        $filesToProcess[] = [
            'buffer'       => $buffer,
            'mimetype'     => $mime,
            'originalname' => $origName,
            'size'         => strlen($buffer),
        ];
    };

    // Iterate through all $_FILES entries (support front, back, files[], or arbitrary keys)
    foreach ($_FILES as $key => $fileData) {
        if (is_array($fileData['name'])) {
            // Multiple files under same input name (e.g. files[])
            $count = count($fileData['name']);
            for ($i = 0; $i < $count; $i++) {
                $processFileItem([
                    'name'     => $fileData['name'][$i],
                    'type'     => $fileData['type'][$i],
                    'tmp_name' => $fileData['tmp_name'][$i],
                    'error'    => $fileData['error'][$i],
                    'size'     => $fileData['size'][$i],
                ]);
            }
        } else {
            $processFileItem($fileData);
        }
    }

    if (empty($filesToProcess)) {
        Response::json([
            'code'    => 'NO_FILE',
            'message' => 'Attach the passport photo page.',
        ], 400);
        return;
    }

    try {
        $normalizedData = OcrService::extractPassport($filesToProcess);
        Response::json($normalizedData, 200);
    } catch (Throwable $err) {
        $msg = $err->getMessage();

        if (str_contains($msg, 'Attach the passport photo page')) {
            Response::json([
                'code'    => 'NO_FILE',
                'message' => 'Attach the passport photo page.',
            ], 400);
            return;
        }

        if (str_contains($msg, 'Image is too small')) {
            Response::json([
                'code'    => 'IMAGE_TOO_SMALL',
                'message' => 'Image is too small. Upload a clearer photo or a 300 DPI scan.',
            ], 400);
            return;
        }

        if (str_contains($msg, 'No passport photo page was found')) {
            Response::json([
                'code'    => 'NO_DOCUMENT',
                'message' => 'No passport photo page was found in this file.',
            ], 422);
            return;
        }

        if (str_contains($msg, 'OCR API key is not configured') || str_contains($msg, 'AUTH_FAILED')) {
            Response::json([
                'code'    => 'AUTH_FAILED',
                'message' => $msg ?: 'OCR authentication failed. Please verify OCR_API_KEY and GEMINI_API_KEY in config.php.',
            ], 502);
            return;
        }

        Response::json([
            'code'    => 'OCR_FAILED',
            'message' => $msg ?: "The passport reader didn't respond or timed out. Please enter details manually or retry.",
        ], 502);
    }
});
