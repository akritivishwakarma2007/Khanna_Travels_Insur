<?php
/**
 * quotation_app/src/Services/RateCalculator.php
 * Actuarial Travel Insurance Rate Comparison Engine.
 * 100% logic and formula parity with Node.js server/routes/compare.js.
 */

class RateCalculator {
    public const ALL_COVERAGE_AMOUNTS = [
        50000, 75000, 100000, 150000, 200000, 250000, 300000, 500000, 600000, 750000, 1000000
    ];

    /**
     * Calculates insurance quotes matching passenger age, duration, destination, and coverage.
     *
     * @param array $body Request payload
     * @return array Standardized comparison result
     * @throws InvalidArgumentException on invalid input dates or parameters
     */
    public static function compare(array $body): array {
        $dob = $body['dob'] ?? null;
        $departureDate = $body['departureDate'] ?? null;
        $returnDate = $body['returnDate'] ?? null;
        $region = $body['region'] ?? null;
        $coverage = $body['coverage'] ?? null;
        $customerName = trim($body['customerName'] ?? '');
        $travellingCountry = $body['travellingCountry'] ?? null;
        $arrivalCountry = $body['arrivalCountry'] ?? null;
        $medicalOption = $body['medicalOption'] ?? 'all';
        $durationOption = $body['durationOption'] ?? 'all';

        $destCountry = trim($travellingCountry ?: ($arrivalCountry ?: 'Worldwide'));
        $origCountry = trim($body['departureCountry'] ?? 'India');

        $age = isset($body['age']) && is_numeric($body['age']) ? (int)$body['age'] : null;
        $travelDays = isset($body['travelDays']) && is_numeric($body['travelDays']) ? (int)$body['travelDays'] : null;

        // 1. Compute age and travelDays if dates are provided
        if ($departureDate && $returnDate && $dob) {
            $depTime = strtotime($departureDate);
            $retTime = strtotime($returnDate);
            $birthTime = strtotime($dob);

            if ($depTime === false || $retTime === false || $birthTime === false) {
                throw new InvalidArgumentException('Invalid date format. Use YYYY-MM-DD.', 400);
            }
            if ($retTime < $depTime) {
                throw new InvalidArgumentException('Return date cannot be before departure date', 400);
            }

            // Exact match with JavaScript Date age calculation
            $depY = (int)date('Y', $depTime);
            $depM = (int)date('n', $depTime);
            $depD = (int)date('j', $depTime);

            $birthY = (int)date('Y', $birthTime);
            $birthM = (int)date('n', $birthTime);
            $birthD = (int)date('j', $birthTime);

            $computedAge = $depY - $birthY;
            $mDiff = $depM - $birthM;
            if ($mDiff < 0 || ($mDiff === 0 && $depD < $birthD)) {
                $computedAge--;
            }
            $age = $computedAge;

            $msPerDay = 86400;
            // Floor of timestamp difference in days + 1 (matches Node Math.floor((retDate - depDate) / msPerDay) + 1)
            $travelDays = (int)floor(($retTime - $depTime) / $msPerDay) + 1;
        }

        if ($age === null) {
            throw new InvalidArgumentException('Date of birth or age is required', 400);
        }
        if ($travelDays === null) {
            throw new InvalidArgumentException('Travel dates or travel days are required', 400);
        }
        if (!$region || trim((string)$region) === '') {
            throw new InvalidArgumentException('Region is required', 400);
        }
        if ($travelDays > 365) {
            throw new InvalidArgumentException('Travel duration cannot exceed 365 days', 400);
        }

        $normalizedRegion = str_contains(strtolower((string)$region), 'inc') ? 'Including' : 'Excluding';
        $numRequestedCoverage = $coverage ? (int)$coverage : 50000;

        // 2. Fetch matched rates from database or seed fallback
        $matchedRows = self::fetchMatchedRates($normalizedRegion, $age, $travelDays);
        $totalCompaniesCount = self::fetchTotalActiveCompaniesCount();

        // Grouped results dictionary: [ 50000 => [], 75000 => [], ... ]
        $groupedResults = [];
        foreach (self::ALL_COVERAGE_AMOUNTS as $amt) {
            $groupedResults[$amt] = [];
        }

        $allMatchedPremiums = [];
        $matchedCompaniesSet = [];

        foreach ($matchedRows as $row) {
            $planName = $row['plan_name'];
            $planNameLower = strtolower($planName);
            $medicalCover = (bool)$row['medical_cover'];

            // Apply Super Age (Age > 70) filtering
            if ($age > 70) {
                // Duration filter
                if ($travelDays <= 30) {
                    if (str_contains($planNameLower, 'more than 30')) continue;
                } else {
                    if (str_contains($planNameLower, 'within 30') || str_contains($planNameLower, 'less than 30')) continue;
                }

                // Medical option filter
                if ($medicalOption === 'with_medical') {
                    $hasMed = $medicalCover || (str_contains($planNameLower, 'with medical') && !str_contains($planNameLower, 'without medical'));
                    if (!$hasMed) continue;
                } elseif ($medicalOption === 'without_medical') {
                    $isWithout = !$medicalCover || str_contains($planNameLower, 'without medical');
                    if (!$isWithout) continue;
                }
            }

            $prem = (float)$row['premium'] == (int)$row['premium'] ? (int)$row['premium'] : (float)$row['premium'];
            $cov = (int)$row['coverage'];

            $resultItem = [
                'companyId'    => (string)$row['company_id'],
                'companyName'  => $row['company_name'],
                'planId'       => (string)$row['plan_id'],
                'planName'     => $row['plan_name'],
                'productLine'  => $row['product_line'] ?? '',
                'medicalCover' => $medicalCover,
                'coverage'     => $cov,
                'region'       => $row['region'],
                'premium'      => $prem,
                'currency'     => $row['currency'] ?? 'INR',
                'ageFrom'      => (int)$row['age_from'],
                'ageTo'        => (int)$row['age_to'],
                'daysFrom'     => (int)$row['days_from'],
                'daysTo'       => (int)$row['days_to'],
                'travelDays'   => $travelDays,
                'age'          => $age,
            ];

            if (!isset($groupedResults[$cov])) {
                $groupedResults[$cov] = [];
            }
            $groupedResults[$cov][] = $resultItem;

            $allMatchedPremiums[] = $prem;
            $matchedCompaniesSet[(string)$row['company_id']] = true;
        }

        // 3. Sort each coverage tier by premium ASC, tie-break by companyName ASC
        $coverageStats = [];
        $allCoverages = array_unique(array_merge(self::ALL_COVERAGE_AMOUNTS, array_map('intval', array_keys($groupedResults))));
        sort($allCoverages, SORT_NUMERIC);

        foreach ($allCoverages as $amt) {
            $list = $groupedResults[$amt] ?? [];
            usort($list, function ($a, $b) {
                if ($a['premium'] !== $b['premium']) {
                    return $a['premium'] <=> $b['premium'];
                }
                return strcmp($a['companyName'] ?? '', $b['companyName'] ?? '');
            });

            if (!empty($list)) {
                $list[0]['isBestPrice'] = true;
            }

            $groupedResults[$amt] = $list;

            $companiesInTier = [];
            foreach ($list as $item) {
                $companiesInTier[$item['companyId']] = true;
            }
            $matchedCompaniesCount = count($companiesInTier);

            $coverageStats[(string)$amt] = [
                'matchedPlansCount'       => count($list),
                'matchedCompaniesCount'   => $matchedCompaniesCount,
                'unmatchedCompaniesCount' => max(0, $totalCompaniesCount - $matchedCompaniesCount),
            ];
        }

        // 4. Compute overall resultsSummary
        $lowestPremium = !empty($allMatchedPremiums) ? min($allMatchedPremiums) : null;
        $highestPremium = !empty($allMatchedPremiums) ? max($allMatchedPremiums) : null;
        $averagePremium = !empty($allMatchedPremiums) ? (int)round(array_sum($allMatchedPremiums) / count($allMatchedPremiums)) : null;

        $resultsSummary = [
            'totalCompaniesMatched'   => count($matchedCompaniesSet),
            'totalCompaniesAvailable' => $totalCompaniesCount,
            'lowestPremium'           => $lowestPremium,
            'highestPremium'          => $highestPremium,
            'averagePremium'          => $averagePremium,
        ];

        // 5. First non-empty coverage tier
        $firstNonEmptyCoverage = 50000;
        foreach ($allCoverages as $amt) {
            if (!empty($groupedResults[$amt])) {
                $firstNonEmptyCoverage = $amt;
                break;
            }
        }

        $primaryResults = !empty($groupedResults[$numRequestedCoverage])
            ? $groupedResults[$numRequestedCoverage]
            : ($groupedResults[$firstNonEmptyCoverage] ?? []);

        return [
            'customerName'          => $customerName,
            'dob'                   => $dob ?: '',
            'age'                   => $age,
            'departureCountry'      => $origCountry,
            'arrivalCountry'        => $destCountry,
            'travellingCountry'     => $destCountry,
            'departureDate'         => $departureDate ?: '',
            'returnDate'            => $returnDate ?: '',
            'travelDays'            => $travelDays,
            'defaultActiveCoverage' => $firstNonEmptyCoverage,
            'coverageRequested'     => $numRequestedCoverage,
            'region'                => $normalizedRegion,
            'medicalOption'         => $medicalOption ?: 'all',
            'durationOption'        => $durationOption ?: 'all',
            'resultsSummary'        => $resultsSummary,
            'coverageStats'         => $coverageStats,
            'groupedResults'        => $groupedResults,
            'results'               => $primaryResults,
        ];
    }

    /**
     * Queries matched rates using the composite index in MariaDB,
     * or falls back to seed JSON if the database has not yet been seeded.
     */
    private static function fetchMatchedRates(string $normalizedRegion, int $age, int $travelDays): array {
        if (Database::isConnected()) {
            try {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare("
                    SELECT 
                        c.id AS company_id, c.company_name,
                        p.id AS plan_id, p.plan_name, p.product_line, p.medical_cover,
                        r.coverage, r.region, r.age_from, r.age_to, r.days_from, r.days_to, r.premium, r.currency
                    FROM rates r
                    JOIN plans p ON p.id = r.plan_id
                    JOIN companies c ON c.id = p.company_id
                    WHERE c.is_active = 1 AND p.is_active = 1
                      AND (r.region = ? OR (r.region LIKE '%Inc%' AND ? = 'Including'))
                      AND ? >= r.age_from AND ? <= r.age_to
                      AND ? >= r.days_from AND ? <= r.days_to
                ");
                $stmt->execute([$normalizedRegion, $normalizedRegion, $age, $age, $travelDays, $travelDays]);
                $rows = $stmt->fetchAll();

                if (!empty($rows)) {
                    return $rows;
                }
            } catch (Throwable $e) {
                error_log("[RateCalculator] DB query error, falling back to seed: " . $e->getMessage());
            }
        }

        // Fallback to local seed JSON
        return self::fetchMatchedRatesFromSeed($normalizedRegion, $age, $travelDays);
    }

    /**
     * Computes rates from seed JSON file for offline / unseeded states.
     */
    public static function fetchMatchedRatesFromSeed(string $normalizedRegion, int $age, int $travelDays): array {
        $seedPath = dirname(__DIR__, 2) . '/sql/khanna-travels-seed-data.json';
        if (!file_exists($seedPath)) {
            $seedPath = dirname(__DIR__, 3) . '/server/khanna-travels-seed-data.json';
        }
        if (!file_exists($seedPath)) return [];

        $seed = json_decode((string)file_get_contents($seedPath), true);
        if (!is_array($seed)) return [];

        $reqIsInc = str_contains(strtolower($normalizedRegion), 'inc');
        $rows = [];

        foreach ($seed as $cIdx => $c) {
            if (isset($c['isActive']) && $c['isActive'] === false) continue;
            $companyId = $c['_id'] ?? 'comp_' . ($cIdx + 1);
            $companyName = $c['companyName'] ?? '';

            foreach (($c['plans'] ?? []) as $pIdx => $p) {
                if (isset($p['isActive']) && $p['isActive'] === false) continue;
                $planId = $p['_id'] ?? 'plan_' . ($cIdx + 1) . '_' . ($pIdx + 1);
                $planName = $p['planName'] ?? '';
                $productLine = $p['productLine'] ?? '';
                $medicalCover = (bool)($p['medicalCover'] ?? false);

                foreach (($p['rates'] ?? []) as $r) {
                    $rateRegion = $r['region'] ?? '';
                    $rateIsInc = str_contains(strtolower($rateRegion), 'inc');
                    $matchesRegion = (strcasecmp(trim($rateRegion), $normalizedRegion) === 0) || ($rateIsInc === $reqIsInc);

                    $aFrom = (int)($r['ageFrom'] ?? 0);
                    $aTo = (int)($r['ageTo'] ?? 0);
                    $dFrom = (int)($r['daysFrom'] ?? 0);
                    $dTo = (int)($r['daysTo'] ?? 0);

                    if ($matchesRegion && $age >= $aFrom && $age <= $aTo && $travelDays >= $dFrom && $travelDays <= $dTo) {
                        $rows[] = [
                            'company_id'    => $companyId,
                            'company_name'  => $companyName,
                            'plan_id'       => $planId,
                            'plan_name'     => $planName,
                            'product_line'  => $productLine,
                            'medical_cover' => $medicalCover ? 1 : 0,
                            'coverage'      => (int)($r['coverage'] ?? 0),
                            'region'        => $rateRegion,
                            'age_from'      => $aFrom,
                            'age_to'        => $aTo,
                            'days_from'     => $dFrom,
                            'days_to'       => $dTo,
                            'premium'       => (float)($r['premium'] ?? 0),
                            'currency'      => $r['currency'] ?? 'INR',
                        ];
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * Obtains the total count of active companies.
     */
    private static function fetchTotalActiveCompaniesCount(): int {
        if (Database::isConnected()) {
            try {
                $pdo = Database::getConnection();
                $stmt = $pdo->query("SELECT COUNT(*) FROM companies WHERE is_active = 1");
                $cnt = (int)$stmt->fetchColumn();
                if ($cnt > 0) return $cnt;
            } catch (Throwable) {}
        }

        // Default count from seed
        return 4;
    }
}
