<?php
/**
 * quotation_app/src/Services/OCR/Normalizer.php
 * Passport OCR Normalizer & Side Merger.
 * Guarantees every key in the normalized schema is always present.
 * Unread/missing fields are strictly null.
 * Exact parity with server/services/ocr/normalizer.js.
 */

declare(strict_types=1);

namespace Services\OCR;

class Normalizer {
    public const MONTH_MAP = [
        'JAN' => '01', 'FEB' => '02', 'MAR' => '03', 'APR' => '04', 'MAY' => '05', 'JUN' => '06',
        'JUL' => '07', 'AUG' => '08', 'SEP' => '09', 'OCT' => '10', 'NOV' => '11', 'DEC' => '12',
    ];

    public const VALID_FIELD_KEYS = [
        'givenNames',
        'surname',
        'passportNumber',
        'nationality',
        'countryCode',
        'sex',
        'dob',
        'placeOfBirth',
        'placeOfIssue',
        'issueDate',
        'expiryDate',
        'fatherName',
        'motherName',
        'spouseName',
        'address',
        'pin',
        'fileNumber',
        'issuingCountry',
        'addressLine',
        'city',
        'state',
        'pinCode',
        'country',
    ];

    public static function normalizeDate($val): ?string {
        if (!$val || !is_string($val)) {
            return null;
        }

        $clean = strtoupper(trim(str_replace([',', '.'], ' ', $val)));
        if (in_array($clean, ['NULL', 'UNDEFINED', 'NONE', 'N/A', 'NA', 'NIL'], true)) {
            return null;
        }

        // 1. YYYY-MM-DD or YYYY/MM/DD
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/', $clean, $m)) {
            $y = (int)$m[1];
            $mo = (int)$m[2];
            $d = (int)$m[3];
            if (self::isValidDateParts($y, $mo, $d)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }

        // 2. DD/MM/YYYY or DD-MM-YYYY or DD MM YYYY
        if (preg_match('/^(\d{1,2})[-\/\s](\d{1,2})[-\/\s](\d{4})$/', $clean, $m)) {
            $d = (int)$m[1];
            $mo = (int)$m[2];
            $y = (int)$m[3];
            if (self::isValidDateParts($y, $mo, $d)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }

        // 3. Named month formats, e.g. "14 APR 1990", "14/APR/1990", "14-APR-1990"
        if (preg_match('/^(\d{1,2})[-\/\s]([A-Z]{3,9})[-\/\s](\d{2,4})$/', $clean, $m)) {
            $d = (int)$m[1];
            $mText = substr($m[2], 0, 3);
            $moStr = self::MONTH_MAP[$mText] ?? null;
            $yStr = $m[3];
            if (strlen($yStr) === 2) {
                $yy = (int)$yStr;
                $currentYY = (int)date('y');
                $yStr = $yy > $currentYY ? (string)(1900 + $yy) : (string)(2000 + $yy);
            }
            if ($moStr && self::isValidDateParts((int)$yStr, (int)$moStr, $d)) {
                return sprintf('%s-%s-%02d', $yStr, $moStr, $d);
            }
        }

        // 4. Month first, e.g. "APR 14 1990"
        if (preg_match('/^([A-Z]{3,9})[-\/\s](\d{1,2})[-\/\s](\d{2,4})$/', $clean, $m)) {
            $mText = substr($m[1], 0, 3);
            $moStr = self::MONTH_MAP[$mText] ?? null;
            $d = (int)$m[2];
            $yStr = $m[3];
            if (strlen($yStr) === 2) {
                $yy = (int)$yStr;
                $currentYY = (int)date('y');
                $yStr = $yy > $currentYY ? (string)(1900 + $yy) : (string)(2000 + $yy);
            }
            if ($moStr && self::isValidDateParts((int)$yStr, (int)$moStr, $d)) {
                return sprintf('%s-%s-%02d', $yStr, $moStr, $d);
            }
        }

        return null;
    }

    private static function isValidDateParts(int $y, int $m, int $d): bool {
        if ($y < 1900 || $y > 2100) return false;
        if ($m < 1 || $m > 12) return false;
        if ($d < 1 || $d > 31) return false;
        return true;
    }

    public static function normalizeSex($val): ?string {
        if (!$val || !is_string($val)) {
            return null;
        }
        $clean = strtoupper(trim($val));
        if ($clean === 'F' || $clean === 'FEMALE') return 'F';
        if ($clean === 'M' || $clean === 'MALE') return 'M';
        if ($clean === 'X' || $clean === 'T' || $clean === '<') return 'X';
        return null;
    }

    public static function normalizeUpper($val): ?string {
        if (!$val || !is_string($val)) {
            return null;
        }
        $clean = strtoupper(trim(preg_replace('/\s+/', ' ', $val)));
        if (in_array($clean, ['NULL', 'UNDEFINED', 'NONE', 'N/A', 'NA', 'NIL'], true)) {
            return null;
        }
        return $clean !== '' ? $clean : null;
    }

    public static function normalizeAddress($val): ?string {
        if (!$val || !is_string($val)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/', ' ', $val));
        if (preg_match('/^(null|undefined|none|n\/a|nil)$/i', $clean)) {
            return null;
        }
        return $clean !== '' ? $clean : null;
    }

    public static function normalizePassportNumber($val): ?string {
        if (!$val || !is_string($val)) {
            return null;
        }
        $clean = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', $val)));
        if (in_array($clean, ['NULL', 'NONE', 'NA', 'UNDEFINED', 'NIL'], true)) {
            return null;
        }
        return $clean !== '' ? $clean : null;
    }

    public static function normalizeMrz($val): ?array {
        if (!$val) {
            return null;
        }

        $lines = [];
        if (is_array($val)) {
            foreach ($val as $l) {
                $lines[] = (string)($l ?? '');
            }
        } elseif (is_string($val)) {
            $lines = preg_split('/[\r\n]+/', $val);
        } else {
            return null;
        }

        if (count($lines) >= 2) {
            $l1 = MrzReader::cleanMrzLine1($lines[0]);
            $l2 = MrzReader::cleanMrzLine2($lines[1]);
            if ($l1 && $l2 && strlen($l1) === 44 && strlen($l2) === 44) {
                return [$l1, $l2];
            }
        }

        $cleanedLines = [];
        foreach ($lines as $line) {
            $cl = strtoupper(trim((string)$line));
            $cl = preg_replace('/[\x{00AB}\x{2039}]/u', '<', $cl);
            $cl = preg_replace('/[^A-Z0-9<]/', '', $cl);
            if ($cl !== '') {
                $cleanedLines[] = $cl;
            }
        }

        if (count($cleanedLines) === 2 && strlen($cleanedLines[0]) >= 30 && strlen($cleanedLines[1]) >= 30) {
            return [$cleanedLines[0], $cleanedLines[1]];
        }

        return null;
    }

    public static function normalize(array $raw = []): array {
        $passportNumber = self::normalizePassportNumber($raw['passportNumber'] ?? null);
        $givenNames = self::normalizeUpper($raw['givenNames'] ?? null);
        $surname = self::normalizeUpper($raw['surname'] ?? null);
        $nationality = self::normalizeUpper($raw['nationality'] ?? null);
        $sex = self::normalizeSex($raw['sex'] ?? null);
        $dob = self::normalizeDate($raw['dob'] ?? null);
        $placeOfBirth = self::normalizeUpper($raw['placeOfBirth'] ?? null);
        $placeOfIssue = self::normalizeUpper($raw['placeOfIssue'] ?? null);
        $issueDate = self::normalizeDate($raw['issueDate'] ?? null);
        $expiryDate = self::normalizeDate($raw['expiryDate'] ?? null);
        $fatherName = self::normalizeUpper($raw['fatherName'] ?? null);
        $motherName = self::normalizeUpper($raw['motherName'] ?? null);
        $spouseName = self::normalizeUpper($raw['spouseName'] ?? null);
        $address = self::normalizeAddress($raw['address'] ?? null);
        $fileNumber = self::normalizeUpper($raw['fileNumber'] ?? null);
        $issuingCountry = self::normalizeUpper($raw['issuingCountry'] ?? ($raw['countryCode'] ?? null));
        $countryCode = self::normalizeUpper($raw['countryCode'] ?? ($raw['issuingCountry'] ?? ($raw['nationality'] ?? null)));

        $addressLine = self::normalizeAddress($raw['addressLine'] ?? null);
        $city = AddressParser::cleanCity($raw['city'] ?? null);
        $state = AddressParser::cleanState($raw['state'] ?? null);
        $pinCode = self::normalizeUpper($raw['pinCode'] ?? ($raw['pin'] ?? null));
        $country = AddressParser::cleanCountry($raw['country'] ?? 'India');

        $pin = $pinCode ?: self::normalizeUpper($raw['pin'] ?? null);

        // Address fallback parsing
        if ($address && (!$city || !$state || !$pinCode)) {
            $parsedAddr = AddressParser::parseIndianAddressSync($address, ['nationality' => $nationality ?: 'IND']);
            if (!$addressLine && $parsedAddr['addressLine']) $addressLine = $parsedAddr['addressLine'];
            if (!$city && $parsedAddr['city']) $city = $parsedAddr['city'];
            if (!$state && $parsedAddr['state']) $state = $parsedAddr['state'];
            if (!$pinCode && $parsedAddr['pinCode']) {
                $pinCode = $parsedAddr['pinCode'];
                $pin = $pinCode;
            }
        }

        $mrz = self::normalizeMrz($raw['mrz'] ?? null);

        $out = [
            'givenNames'     => $givenNames,
            'surname'        => $surname,
            'passportNumber' => $passportNumber,
            'nationality'    => $nationality,
            'countryCode'    => $countryCode,
            'sex'            => $sex,
            'dob'            => $dob,
            'placeOfBirth'   => $placeOfBirth,
            'placeOfIssue'   => $placeOfIssue,
            'issueDate'      => $issueDate,
            'expiryDate'     => $expiryDate,
            'fatherName'     => $fatherName,
            'motherName'     => $motherName,
            'spouseName'     => $spouseName,
            'address'        => $address,
            'pin'            => $pin,
            'fileNumber'     => $fileNumber,
            'issuingCountry' => $issuingCountry,
            'addressLine'    => $addressLine,
            'city'           => $city,
            'state'          => $state,
            'pinCode'        => $pinCode,
            'country'        => $country,
            'mrz'            => $mrz,
            'lowConfidence'  => [],
        ];

        // Clean lowConfidence: retain only valid keys whose values are non-null
        if (!empty($raw['lowConfidence']) && is_array($raw['lowConfidence'])) {
            $filtered = [];
            foreach ($raw['lowConfidence'] as $k) {
                if (in_array($k, self::VALID_FIELD_KEYS, true) && isset($out[$k]) && $out[$k] !== null) {
                    $filtered[] = $k;
                }
            }
            $out['lowConfidence'] = array_values(array_unique($filtered));
        }

        if (!empty($raw['fieldReasons']) && is_array($raw['fieldReasons'])) {
            $out['fieldReasons'] = $raw['fieldReasons'];
        }

        return $out;
    }

    public static function mergeSides(array $front, array $back): array {
        $merged = $front;

        // Front-page values win; back-page values populate only missing fields
        foreach ($back as $key => $backVal) {
            if ($backVal === null || $backVal === '') {
                continue;
            }
            // Do NOT overwrite front MRZ with back MRZ
            if ($key === 'mrz') {
                if (empty($merged['mrz'])) {
                    $merged['mrz'] = $backVal;
                }
                continue;
            }

            if (!isset($merged[$key]) || $merged[$key] === null || $merged[$key] === '') {
                $merged[$key] = $backVal;
            }
        }

        // Merge lowConfidence
        $frontLow = $front['lowConfidence'] ?? [];
        $backLow = $back['lowConfidence'] ?? [];
        $mergedLow = array_values(array_unique(array_merge($frontLow, $backLow)));
        $merged['lowConfidence'] = $mergedLow;

        // Merge fieldReasons
        $merged['fieldReasons'] = array_merge($back['fieldReasons'] ?? [], $front['fieldReasons'] ?? []);

        return self::normalize($merged);
    }
}
