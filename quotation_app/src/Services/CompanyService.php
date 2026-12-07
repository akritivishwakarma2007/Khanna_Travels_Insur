<?php
/**
 * quotation_app/src/Services/CompanyService.php
 * Data mapping and query service for Companies, Plans, and Rates.
 * Handles snake_case database rows to camelCase JSON API formatting.
 */

class CompanyService {
    /**
     * Formats a company database row to the API shape.
     */
    public static function formatCompany(array $row, array $plans = []): array {
        return [
            '_id'         => (string)$row['id'],
            'id'          => (int)$row['id'],
            'companyName' => $row['company_name'],
            'isActive'    => (bool)$row['is_active'],
            'createdAt'   => Response::formatIso($row['created_at']),
            'updatedAt'   => Response::formatIso($row['updated_at']),
            'plans'       => $plans,
        ];
    }

    /**
     * Formats a plan database row to the API shape.
     */
    public static function formatPlan(array $row, ?array $rates = null, ?int $rateCount = null): array {
        $formatted = [
            '_id'          => (string)$row['id'],
            'id'           => (int)$row['id'],
            'companyId'    => (string)$row['company_id'],
            'planName'     => $row['plan_name'],
            'productLine'  => $row['product_line'] ?? 'Standard',
            'medicalCover' => (bool)$row['medical_cover'],
            'policyType'   => $row['policy_type'] ?? 'new',
            'isActive'     => (bool)$row['is_active'],
            'createdAt'    => Response::formatIso($row['created_at']),
            'updatedAt'    => Response::formatIso($row['updated_at']),
        ];

        if ($rateCount !== null) {
            $formatted['rateCount'] = $rateCount;
        }

        if ($rates !== null) {
            $formatted['rates'] = $rates;
        }

        return $formatted;
    }

    /**
     * Formats a rate database row to the API shape.
     */
    public static function formatRate(array $row): array {
        return [
            '_id'       => (string)$row['id'],
            'id'        => (int)$row['id'],
            'planId'    => (string)($row['plan_id'] ?? ''),
            'coverage'  => (int)$row['coverage'],
            'region'    => $row['region'],
            'ageFrom'   => (int)$row['age_from'],
            'ageTo'     => (int)$row['age_to'],
            'daysFrom'  => (int)$row['days_from'],
            'daysTo'    => (int)$row['days_to'],
            'premium'   => (float)$row['premium'] == (int)$row['premium'] ? (int)$row['premium'] : (float)$row['premium'],
            'currency'  => $row['currency'] ?? 'INR',
            'updatedAt' => Response::formatIso($row['updated_at']),
        ];
    }

    /**
     * Finds a company by ID (numeric or string) or by name.
     */
    public static function findCompany(string|int $identifier): ?array {
        $pdo = Database::getConnection();
        if (is_numeric($identifier)) {
            $stmt = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
            $stmt->execute([(int)$identifier]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM companies WHERE id = ? OR LOWER(company_name) = LOWER(?)");
            $stmt->execute([$identifier, $identifier]);
        }
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Finds a plan by ID under a specific company.
     */
    public static function findPlan(string|int $companyId, string|int $planId): ?array {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM plans WHERE id = ? AND company_id = ?");
        $stmt->execute([(int)$planId, (int)$companyId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
}
