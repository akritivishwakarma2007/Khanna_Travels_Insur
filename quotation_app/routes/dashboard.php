<?php
/**
 * quotation_app/routes/dashboard.php
 * Real-time business metrics & operational dashboard REST API.
 * Phase G1: Asia/Kolkata boundary converted to UTC, strict number types.
 */

$router->get('/api/dashboard/stats', function () {
    $agentInfo = Auth::extractAgent(false); // Login required
    $isAdmin = (bool)($agentInfo['isAdmin'] ?? false);
    $agentId = $agentInfo['agentId'] ?? '';

    try {
        $pdo = Database::getConnection();

        // 1. Calculate Day and Month boundaries in Asia/Kolkata and convert to UTC
        $kolkataTz = new DateTimeZone('Asia/Kolkata');
        $utcTz = new DateTimeZone('UTC');

        $nowKolkata = new DateTime('now', $kolkataTz);

        // Start and end of today in Asia/Kolkata
        $todayStartKolkata = new DateTime($nowKolkata->format('Y-m-d 00:00:00'), $kolkataTz);
        $todayEndKolkata = new DateTime($nowKolkata->format('Y-m-d 23:59:59'), $kolkataTz);

        $todayStartUtc = (clone $todayStartKolkata)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $todayEndUtc = (clone $todayEndKolkata)->setTimezone($utcTz)->format('Y-m-d H:i:s');

        // Start and end of this month in Asia/Kolkata
        $monthStartKolkata = new DateTime($nowKolkata->format('Y-m-01 00:00:00'), $kolkataTz);
        $monthEndKolkata = new DateTime($nowKolkata->format('Y-m-t 23:59:59'), $kolkataTz);

        $monthStartUtc = (clone $monthStartKolkata)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $monthEndUtc = (clone $monthEndKolkata)->setTimezone($utcTz)->format('Y-m-d H:i:s');

        // 2. Quotes Today (created_at between todayStartUtc and todayEndUtc)
        $qTodayStmt = $pdo->prepare("SELECT COUNT(*) FROM quotes WHERE created_at >= ? AND created_at <= ?");
        $qTodayStmt->execute([$todayStartUtc, $todayEndUtc]);
        $quotesToday = (int)$qTodayStmt->fetchColumn();

        // 3. Policies This Month
        $pMonthSql = "SELECT COUNT(*) FROM policies WHERE issued_at >= ? AND issued_at <= ?";
        $pMonthParams = [$monthStartUtc, $monthEndUtc];
        if (!$isAdmin) {
            $pMonthSql .= " AND agent_id = ?";
            $pMonthParams[] = $agentId;
        }
        $pMonthStmt = $pdo->prepare($pMonthSql);
        $pMonthStmt->execute($pMonthParams);
        $policiesThisMonth = (int)$pMonthStmt->fetchColumn();

        // 4. Premium Totals (All-time and This Month)
        $premAllSql = "SELECT COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.premium')) AS DECIMAL(12,2))), 0) FROM policies WHERE 1=1";
        $premAllParams = [];
        if (!$isAdmin) {
            $premAllSql .= " AND agent_id = ?";
            $premAllParams[] = $agentId;
        }
        $premAllStmt = $pdo->prepare($premAllSql);
        $premAllStmt->execute($premAllParams);
        $totalPremium = (float)$premAllStmt->fetchColumn();

        $premMonthSql = "SELECT COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.premium')) AS DECIMAL(12,2))), 0) FROM policies WHERE issued_at >= ? AND issued_at <= ?";
        $premMonthParams = [$monthStartUtc, $monthEndUtc];
        if (!$isAdmin) {
            $premMonthSql .= " AND agent_id = ?";
            $premMonthParams[] = $agentId;
        }
        $premMonthStmt = $pdo->prepare($premMonthSql);
        $premMonthStmt->execute($premMonthParams);
        $monthPremium = (float)$premMonthStmt->fetchColumn();

        // 5. Drafts Expiring in 24h (expires_at > UTC_TIMESTAMP() AND expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR) AND status = 'active')
        $draftSql = "SELECT COUNT(*) FROM saved_quotes WHERE expires_at > UTC_TIMESTAMP() AND expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR) AND status = 'active'";
        $draftParams = [];
        if (!$isAdmin) {
            $draftSql .= " AND agent_id = ?";
            $draftParams[] = $agentId;
        }
        $draftStmt = $pdo->prepare($draftSql);
        $draftStmt->execute($draftParams);
        $draftsExpiring24h = (int)$draftStmt->fetchColumn();

        // 6. Policies by Insurer
        $insSql = "SELECT 
            COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.insurer')), ''), 'Other / Direct') AS insurer,
            COUNT(*) AS count,
            COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(quote_details, '$.premium')) AS DECIMAL(12,2))), 0) AS total_premium
        FROM policies
        WHERE 1=1";
        $insParams = [];
        if (!$isAdmin) {
            $insSql .= " AND agent_id = ?";
            $insParams[] = $agentId;
        }
        $insSql .= " GROUP BY insurer ORDER BY count DESC";
        $insStmt = $pdo->prepare($insSql);
        $insStmt->execute($insParams);
        $insurerRows = $insStmt->fetchAll();

        $policiesByInsurer = array_map(function ($row) {
            return [
                'insurer'      => (string)$row['insurer'],
                'count'        => (int)$row['count'],
                'totalPremium' => (float)$row['total_premium'],
            ];
        }, $insurerRows);

        Response::json([
            'quotesToday'       => $quotesToday,
            'policiesThisMonth' => $policiesThisMonth,
            'totalPremium'      => $totalPremium,
            'monthPremium'      => $monthPremium,
            'draftsExpiring24h' => $draftsExpiring24h,
            'policiesByInsurer' => $policiesByInsurer,
            'timezone'          => 'Asia/Kolkata',
            'calculatedAt'      => Response::isoNow()
        ]);
    } catch (Throwable $e) {
        Response::error($e->getMessage(), 500);
    }
});
