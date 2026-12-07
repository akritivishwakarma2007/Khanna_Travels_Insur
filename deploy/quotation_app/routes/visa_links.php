<?php
/**
 * quotation_app/routes/visa_links.php
 * Visa Portal Directory REST API.
 * Auto-seeds from JSON on first load if table is empty.
 * Exact parity with Node.js server/routes/visaLinks.js.
 */

function normalizeVisaUrl(?string $rawUrl): string {
    $url = trim((string)$rawUrl);
    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    return $url;
}

function formatVisaLink(array $row): array {
    return [
        '_id'       => (string)$row['id'],
        'id'        => (int)$row['id'],
        'title'     => $row['title'],
        'url'       => $row['url'],
        'country'   => $row['country'] ?? '',
        'category'  => $row['category'] ?? 'Official Portal',
        'notes'     => $row['notes'] ?? '',
        'createdAt' => Response::formatIso($row['created_at']),
        'updatedAt' => Response::formatIso($row['updated_at']),
    ];
}

function autoSeedVisaLinks(PDO $pdo): void {
    $paths = [
        dirname(__DIR__) . '/sql/visa-links.json',
        dirname(__DIR__, 2) . '/server/visa-links.json',
    ];

    $jsonPath = null;
    foreach ($paths as $p) {
        if (file_exists($p)) {
            $jsonPath = $p;
            break;
        }
    }

    if (!$jsonPath) {
        return;
    }

    $raw = file_get_contents($jsonPath);
    if (!$raw) {
        return;
    }

    $items = json_decode($raw, true);
    if (!is_array($items)) {
        return;
    }

    $stmt = $pdo->prepare("
        INSERT INTO visa_links (title, url, country, category, notes, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, NOW(), NOW())
    ");

    foreach ($items as $item) {
        $title = trim($item['title'] ?? 'Visa Link');
        $url = normalizeVisaUrl($item['url'] ?? '');
        if ($url === '') continue;

        $country = trim($item['country'] ?? '');
        $category = trim($item['category'] ?? ($item['type'] ?? 'Official Portal'));
        $notes = trim($item['notes'] ?? ($item['description'] ?? ''));

        // Check if exists
        $check = $pdo->prepare("SELECT id FROM visa_links WHERE url = ? OR title = ? LIMIT 1");
        $check->execute([$url, $title]);
        if (!$check->fetch()) {
            $stmt->execute([$title, $url, $country, $category, $notes]);
        }
    }
}

// ── GET /api/visa-links — List all visa portal links ──────────────────────────
$router->get('/api/visa-links', function () {
    try {
        $pdo = Database::getConnection();

        // Check if empty, auto-seed if needed
        $countStmt = $pdo->query("SELECT COUNT(*) FROM visa_links");
        $count = (int)$countStmt->fetchColumn();

        if ($count === 0) {
            autoSeedVisaLinks($pdo);
        }

        $stmt = $pdo->query("SELECT * FROM visa_links ORDER BY country ASC, title ASC");
        $rows = $stmt->fetchAll();

        Response::json(array_map('formatVisaLink', $rows));
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── GET /api/visa-links/:id — Get single link ─────────────────────────────────
$router->get('/api/visa-links/:id', function ($params) {
    try {
        $pdo = Database::getConnection();
        $id = (int)$params['id'];

        $stmt = $pdo->prepare("SELECT * FROM visa_links WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error('Visa link not found', 404);
        }

        Response::json(formatVisaLink($row));
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── POST /api/visa-links — Add new visa portal link (Admin Only) ──────────────
$router->post('/api/visa-links', function () use ($router) {
    Auth::requireAdmin();
    $body = $router->getJsonBody();

    $title = trim($body['title'] ?? '');
    $url = trim($body['url'] ?? '');

    if ($title === '') {
        Response::error('Visa / Portal name is required', 400);
    }
    if ($url === '') {
        Response::error('Website URL is required', 400);
    }

    $cleanUrl = normalizeVisaUrl($url);
    $country = trim($body['country'] ?? '');
    $category = trim($body['category'] ?? 'Official Portal');
    $notes = trim($body['notes'] ?? '');

    try {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            INSERT INTO visa_links (title, url, country, category, notes, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, NOW(), NOW())
        ");
        $stmt->execute([$title, $cleanUrl, $country, $category, $notes]);

        $newId = (int)$pdo->lastInsertId();
        $fetch = $pdo->prepare("SELECT * FROM visa_links WHERE id = ?");
        $fetch->execute([$newId]);
        $row = $fetch->fetch();

        Response::json(formatVisaLink($row), 201);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── PUT /api/visa-links/:id — Update visa portal link (Admin Only) ────────────
$router->put('/api/visa-links/:id', function ($params) use ($router) {
    Auth::requireAdmin();
    $id = (int)$params['id'];
    $body = $router->getJsonBody();

    try {
        $pdo = Database::getConnection();

        $fetch = $pdo->prepare("SELECT * FROM visa_links WHERE id = ?");
        $fetch->execute([$id]);
        $row = $fetch->fetch();

        if (!$row) {
            Response::error('Visa link not found', 404);
        }

        $title = isset($body['title']) ? trim($body['title']) : $row['title'];
        $url = isset($body['url']) ? normalizeVisaUrl($body['url']) : $row['url'];
        $country = isset($body['country']) ? trim($body['country']) : $row['country'];
        $category = isset($body['category']) ? trim($body['category']) : $row['category'];
        $notes = isset($body['notes']) ? trim($body['notes']) : $row['notes'];

        $update = $pdo->prepare("
            UPDATE visa_links 
            SET title = ?, url = ?, country = ?, category = ?, notes = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $update->execute([$title, $url, $country, $category, $notes, $id]);

        $fetch->execute([$id]);
        $updatedRow = $fetch->fetch();

        Response::json(formatVisaLink($updatedRow));
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});

// ── DELETE /api/visa-links/:id — Delete visa portal link (Admin Only) ─────────
$router->delete('/api/visa-links/:id', function ($params) {
    Auth::requireAdmin();
    $id = (int)$params['id'];

    try {
        $pdo = Database::getConnection();

        $fetch = $pdo->prepare("SELECT id FROM visa_links WHERE id = ?");
        $fetch->execute([$id]);
        if (!$fetch->fetch()) {
            Response::error('Visa link not found or invalid ID', 404);
        }

        $del = $pdo->prepare("DELETE FROM visa_links WHERE id = ?");
        $del->execute([$id]);

        Response::json([
            'success'   => true,
            'deletedId' => (string)$id,
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});
