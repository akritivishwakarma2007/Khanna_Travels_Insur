<?php
/**
 * quotation_app/src/Services/OCR/PrintedFieldsReader.php
 * Indian Passport Printed Fields Reader, Label Matcher, and Name Reconciler.
 * Exact parity with server/services/ocr/printedFieldsReader.js.
 */

declare(strict_types=1);

namespace Services\OCR;

class PrintedFieldsReader {
    public const LABEL_DEFINITIONS = [
        ['key' => 'surname', 'pattern' => '/\b(?:surn[a-z]{3,4}|sumame)\b/i'],
        ['key' => 'givenNames', 'pattern' => '/\b(?:given\s*(?:names?|narnes?)(?:\s*\([sS]\))?|givenname)\b/i'],
        ['key' => 'placeOfBirth', 'pattern' => '/\bplace\s+of\s+bi[rlt1]th\b/i'],
        ['key' => 'placeOfIssue', 'pattern' => '/\bplace\s+of\s+[il1]ssue\b/i'],
        ['key' => 'dob', 'pattern' => '/\bdate\s+of\s+bi[rlt1]th\b/i'],
        ['key' => 'issueDate', 'pattern' => '/\bdate\s+of\s+[il1]ssue\b/i'],
        ['key' => 'expiryDate', 'pattern' => '/\bdate\s+of\s+exp[il1]ry\b/i'],
        ['key' => 'nationality', 'pattern' => '/\bnationality\b/i'],
        ['key' => 'sex', 'pattern' => '/\b(?:sex|gender)\b/i'],
        ['key' => 'passportNumber', 'pattern' => '/\bpassport\s*(?:no\.?|number)\b/i'],
        ['key' => 'countryCode', 'pattern' => '/\bcountry\s*code\b/i'],
        ['key' => 'type', 'pattern' => '/\btype\b/i'],
        ['key' => 'fatherName', 'pattern' => '/\b(?:(?:name\s+of\s+)?father(?:\s*[\/\\\\]\s*legal\s+guardian)?|legal\s+guardian)\b/i'],
        ['key' => 'motherName', 'pattern' => '/\b(?:name\s+of\s+)?mother\b/i'],
        ['key' => 'spouseName', 'pattern' => '/\b(?:name\s+of\s+)?spouse\b/i'],
        ['key' => 'address', 'pattern' => '/\baddress\b/i'],
        ['key' => 'fileNumber', 'pattern' => '/\bfile\s*(?:no\.?|number)\b/i'],
    ];

    public static function extractRawLines($textOrArray): array {
        if (!$textOrArray) {
            return [];
        }
        if (is_array($textOrArray)) {
            $res = [];
            foreach ($textOrArray as $l) {
                $t = trim((string)$l);
                if ($t !== '') {
                    $res[] = $t;
                }
            }
            return $res;
        }
        $parts = preg_split('/[\r\n]+/', (string)$textOrArray);
        $res = [];
        foreach ($parts as $p) {
            $t = trim($p);
            if ($t !== '') {
                $res[] = $t;
            }
        }
        return $res;
    }

    public static function stripDevanagari(?string $str): string {
        if (!$str) {
            return '';
        }
        return preg_replace('/[\x{0900}-\x{097F}]/u', '', $str);
    }

    public static function isMrzLine(?string $line): bool {
        if (!$line || !is_string($line)) {
            return false;
        }
        $clean = preg_replace('/\s+/', '', strtoupper($line));
        if (strlen($clean) < 30) {
            return false;
        }

        if (str_starts_with($clean, 'P<') || str_starts_with($clean, 'P«') || str_starts_with($clean, 'P‹')) {
            return true;
        }
        if (str_contains($clean, '<') || str_contains($clean, '«') || str_contains($clean, '‹')) {
            $mrzChars = preg_replace('/[^A-Z0-9<«‹]/', '', $clean);
            if (strlen($mrzChars) / strlen($clean) > 0.8) {
                return true;
            }
        }
        return false;
    }

    public static function identifyLabel(?string $rawLine): array {
        if (!$rawLine || !is_string($rawLine) || self::isMrzLine($rawLine)) {
            return ['isLabel' => false];
        }

        $englishOnly = trim(self::stripDevanagari($rawLine));
        if ($englishOnly === '') {
            return ['isLabel' => false];
        }

        foreach (self::LABEL_DEFINITIONS as $def) {
            if (preg_match($def['pattern'], $englishOnly, $m, PREG_OFFSET_CAPTURE)) {
                $colonIdx = strpos($englishOnly, ':');
                $inlineVal = null;
                if ($colonIdx !== false && $colonIdx >= $m[0][1]) {
                    $afterColon = trim(substr($englishOnly, $colonIdx + 1));
                    $isAnother = false;
                    foreach (self::LABEL_DEFINITIONS as $d2) {
                        if ($d2['key'] !== $def['key'] && preg_match($d2['pattern'], $afterColon)) {
                            $isAnother = true;
                            break;
                        }
                    }
                    if (!$isAnother && $afterColon !== '') {
                        $inlineVal = $afterColon;
                    }
                }

                return [
                    'isLabel'     => true,
                    'key'         => $def['key'],
                    'inlineValue' => $inlineVal,
                ];
            }
        }

        return ['isLabel' => false];
    }

    public static function extractFieldsFromLines($lines): array {
        $lineArray = self::extractRawLines($lines);
        $fields = [];
        $mrzCandidateLines = [];

        $currentKey = null;
        $currentValParts = [];

        $commit = function () use (&$currentKey, &$currentValParts, &$fields) {
            if ($currentKey && count($currentValParts) > 0) {
                $fullVal = trim(preg_replace('/\s+/', ' ', self::stripDevanagari(implode(' ', $currentValParts))));
                if ($fullVal !== '') {
                    if (!isset($fields[$currentKey]) || strlen($fullVal) > strlen($fields[$currentKey])) {
                        $fields[$currentKey] = $fullVal;
                    }
                }
            }
            $currentKey = null;
            $currentValParts = [];
        };

        foreach ($lineArray as $line) {
            if (self::isMrzLine($line)) {
                $commit();
                $mrzCandidateLines[] = $line;
                continue;
            }

            $labelCheck = self::identifyLabel($line);
            if ($labelCheck['isLabel']) {
                $commit();
                $currentKey = $labelCheck['key'];
                if (!empty($labelCheck['inlineValue'])) {
                    $currentValParts[] = $labelCheck['inlineValue'];
                }
                continue;
            }

            if ($currentKey) {
                $engChars = preg_replace('/[^A-Za-z0-9]/', '', self::stripDevanagari($line));
                if (strlen($engChars) === 0) {
                    continue;
                }
                $currentValParts[] = trim($line);
            }
        }

        $commit();

        $mrz = null;
        if (count($mrzCandidateLines) >= 2) {
            $l1 = MrzReader::cleanMrzLine1($mrzCandidateLines[0]);
            $l2 = MrzReader::cleanMrzLine2($mrzCandidateLines[1]);
            if ($l1 && $l2) {
                $mrz = [$l1, $l2];
            }
        }
        if (!$mrz && count($lineArray) > 0) {
            $mrz = MrzReader::findMrzLines($lineArray);
        }

        return ['fields' => $fields, 'mrz' => $mrz];
    }

    public static function compareAndPickField($apiVal, $rawVal, string $fieldName): array {
        $cleanApi = ($apiVal !== null && $apiVal !== '') ? trim(preg_replace('/\s+/', ' ', (string)$apiVal)) : null;
        $cleanRaw = ($rawVal !== null && $rawVal !== '') ? trim(preg_replace('/\s+/', ' ', (string)$rawVal)) : null;

        if (!$cleanApi && !$cleanRaw) {
            return ['value' => null, 'status' => 'green', 'reason' => null];
        }
        if (!$cleanApi && $cleanRaw) {
            return ['value' => $cleanRaw, 'status' => 'green', 'reason' => null];
        }
        if ($cleanApi && !$cleanRaw) {
            return ['value' => $cleanApi, 'status' => 'green', 'reason' => null];
        }

        $upperApi = strtoupper($cleanApi);
        $upperRaw = strtoupper($cleanRaw);

        if ($upperApi === $upperRaw) {
            return ['value' => $cleanRaw, 'status' => 'green', 'reason' => null];
        }

        if (str_starts_with($upperRaw, $upperApi)) {
            return [
                'value'  => $cleanRaw,
                'status' => 'orange',
                'reason' => 'Value was cut short, check against passport',
            ];
        }

        if (str_starts_with($upperApi, $upperRaw)) {
            return ['value' => $cleanApi, 'status' => 'green', 'reason' => null];
        }

        return [
            'value'  => $cleanRaw,
            'status' => 'orange',
            'reason' => "Value differs from API ({$cleanApi}), check against passport",
        ];
    }

    public static function resolveNames(array $args): array {
        $apiSurname = $args['apiSurname'] ?? null;
        $apiGiven = $args['apiGiven'] ?? null;
        $rawSurname = $args['rawSurname'] ?? null;
        $rawGiven = $args['rawGiven'] ?? null;
        $mrzLine1 = $args['mrzLine1'] ?? null;
        $mrzLine2 = $args['mrzLine2'] ?? null;

        $lettersOnly = function (?string $s): string {
            return preg_replace('/[^A-Z]/', '', strtoupper((string)$s));
        };

        $cleanedL1 = $mrzLine1 ? MrzReader::cleanMrzLine1($mrzLine1) : null;
        $parsedMrz = $cleanedL1 ? MrzReader::parseMrzLine1Name($cleanedL1) : ['surname' => '', 'givenNames' => '', 'emptySurname' => false];

        $mSurname = $parsedMrz['surname'] ?? '';
        $mGiven = $parsedMrz['givenNames'] ?? '';
        $emptySurnameOnMrz = !empty($parsedMrz['emptySurname']) || (bool)($cleanedL1 && substr($cleanedL1, 0, 2) === 'P<' && substr($cleanedL1, 5, 2) === '<<');

        $chosenSurname = null;
        $surnameStatus = 'green';
        $surnameReason = null;

        $chosenGiven = null;
        $givenStatus = 'green';
        $givenReason = null;

        if ($apiSurname && $rawSurname) {
            $comp = self::compareAndPickField($apiSurname, $rawSurname, 'surname');
            $chosenSurname = $comp['value'];
            $surnameStatus = $comp['status'];
            $surnameReason = $comp['reason'];
        } elseif ($rawSurname) {
            $chosenSurname = $rawSurname;
        } elseif ($apiSurname) {
            $chosenSurname = $apiSurname;
        }

        if ($apiGiven && $rawGiven) {
            $comp = self::compareAndPickField($apiGiven, $rawGiven, 'givenNames');
            $chosenGiven = $comp['value'];
            $givenStatus = $comp['status'];
            $givenReason = $comp['reason'];
        } elseif ($rawGiven) {
            $chosenGiven = $rawGiven;
        } elseif ($apiGiven) {
            $chosenGiven = $apiGiven;
        }

        // Empty surname rule
        if ($emptySurnameOnMrz) {
            $chosenSurname = '';
            $surnameStatus = 'green';
            $surnameReason = null;

            if (!$chosenGiven && $mGiven) {
                $chosenGiven = $mGiven;
                $givenStatus = 'orange';
                $givenReason = 'Read from code line, check against passport.';
            }

            return [
                'surname'       => '',
                'givenNames'    => $chosenGiven ?? '',
                'surnameStatus' => 'green',
                'givenStatus'   => $givenStatus,
                'surnameReason' => null,
                'givenReason'   => $givenReason,
            ];
        }

        // If MRZ has surname, surname cannot be empty
        $surnameFromMrz = !$chosenSurname && $mSurname !== '';
        $givenFromMrz = !$chosenGiven && $mGiven !== '';

        if ($surnameFromMrz) {
            $chosenSurname = $mSurname;
            $surnameStatus = 'orange';
            $surnameReason = 'Read from code line, check against passport.';
        }

        if ($givenFromMrz) {
            $chosenGiven = $mGiven;
            $givenStatus = 'orange';
            $givenReason = 'Read from code line, check against passport.';
        }

        // Cross-check for GREEN
        if ($chosenGiven && $chosenSurname && $mSurname && $mGiven) {
            $sWords = array_filter(preg_split('/\s+/', trim($chosenSurname)));
            $gWords = array_filter(preg_split('/\s+/', trim($chosenGiven)));

            $gWordsUpper = array_map('strtoupper', $gWords);
            $overlap = false;
            foreach ($sWords as $w) {
                if (in_array(strtoupper($w), $gWordsUpper, true)) {
                    $overlap = true;
                    break;
                }
            }

            $sLetters = $lettersOnly($chosenSurname);
            $gLetters = $lettersOnly($chosenGiven);
            $mSLetters = $lettersOnly($mSurname);
            $mGLetters = $lettersOnly($mGiven);

            $sMatch = ($sLetters === $mSLetters || str_starts_with($sLetters, $mSLetters) || str_starts_with($mSLetters, $sLetters));
            $gMatch = ($gLetters === $mGLetters || str_starts_with($gLetters, $mGLetters) || str_starts_with($mGLetters, $gLetters));

            if (!$overlap && $sMatch && $gMatch) {
                if (!$surnameFromMrz && (!$surnameReason || !str_contains($surnameReason, 'cut short'))) {
                    $surnameStatus = 'green';
                    $surnameReason = null;
                }
                if (!$givenFromMrz && (!$givenReason || !str_contains($givenReason, 'cut short'))) {
                    $givenStatus = 'green';
                    $givenReason = null;
                }
            } else {
                if (!$sMatch) {
                    $surnameStatus = 'orange';
                    $surnameReason = "Code line reads {$mSurname}";
                }
                if (!$gMatch) {
                    $givenStatus = 'orange';
                    $givenReason = "Code line reads {$mGiven}";
                }
            }
        } elseif ($chosenGiven && !$chosenSurname && !$mSurname && $mGiven) {
            $surnameStatus = 'green';
            $givenStatus = 'green';
        } elseif ($chosenGiven && $chosenSurname && !$mSurname && !$mGiven) {
            $surnameStatus = 'green';
            $givenStatus = 'green';
        }

        return [
            'surname'       => $chosenSurname ?? '',
            'givenNames'    => $chosenGiven ?? '',
            'surnameStatus' => $surnameStatus,
            'givenStatus'   => $givenStatus,
            'surnameReason' => $surnameReason,
            'givenReason'   => $givenReason,
        ];
    }

    public static function parsePrintedPassportPage($rawLinesOrText, array $apiFields = [], ?array $mrzLines = null): array {
        $lineExtraction = self::extractFieldsFromLines($rawLinesOrText);
        $rawFields = $lineExtraction['fields'] ?? [];
        $discoveredMrz = $mrzLines ?: $lineExtraction['mrz'];

        $lowConfidence = [];
        $fieldReasons = [];

        $apiSurname = $apiFields['surname'] ?? $apiFields['id_surname'] ?? $apiFields['lastName'] ?? $apiFields['last_name'] ?? null;
        $apiGiven = $apiFields['givenNames'] ?? $apiFields['given_names'] ?? $apiFields['id_given_names'] ?? $apiFields['id_given_name'] ?? $apiFields['firstName'] ?? $apiFields['first_name'] ?? null;

        $mrzL1 = $discoveredMrz[0] ?? null;
        $mrzL2 = $discoveredMrz[1] ?? null;

        $nameRes = self::resolveNames([
            'apiSurname' => $apiSurname,
            'apiGiven'   => $apiGiven,
            'rawSurname' => $rawFields['surname'] ?? null,
            'rawGiven'   => $rawFields['givenNames'] ?? null,
            'mrzLine1'   => $mrzL1,
            'mrzLine2'   => $mrzL2,
        ]);

        if (empty($nameRes['givenNames']) && empty($nameRes['surname'])) {
            $combinedName = $apiFields['id_name'] ?? $apiFields['name'] ?? $apiFields['full_name'] ?? null;
            if ($combinedName && !$mrzL1) {
                $nameRes['givenNames'] = trim((string)$combinedName);
                $nameRes['surname'] = '';
                $nameRes['givenStatus'] = 'orange';
                $nameRes['surnameStatus'] = 'orange';
                $nameRes['givenReason'] = 'Extracted as full name, check against passport.';
                $nameRes['surnameReason'] = 'Surname empty, check against passport.';
            }
        }

        if ($nameRes['givenStatus'] === 'orange') {
            $lowConfidence[] = 'givenNames';
            if ($nameRes['givenReason']) {
                $fieldReasons['givenNames'] = $nameRes['givenReason'];
            }
        }
        if ($nameRes['surnameStatus'] === 'orange') {
            $lowConfidence[] = 'surname';
            if ($nameRes['surnameReason']) {
                $fieldReasons['surname'] = $nameRes['surnameReason'];
            }
        }

        $fields = [
            'givenNames' => $nameRes['givenNames'],
            'surname'    => $nameRes['surname'],
        ];

        $otherFieldMappings = [
            ['key' => 'placeOfBirth', 'apiKeys' => ['placeOfBirth', 'id_place_of_birth', 'birthPlace']],
            ['key' => 'placeOfIssue', 'apiKeys' => ['placeOfIssue', 'id_place_of_issue', 'issuePlace']],
            ['key' => 'fatherName', 'apiKeys' => ['fatherName', 'id_caretaker_name', 'father_name', 'id_father_name']],
            ['key' => 'motherName', 'apiKeys' => ['motherName', 'mother_name', 'id_mother_name']],
            ['key' => 'spouseName', 'apiKeys' => ['spouseName', 'spouse_name', 'id_spouse_name']],
            ['key' => 'address', 'apiKeys' => ['address', 'id_address', 'fullAddress', 'residentialAddress']],
            ['key' => 'fileNumber', 'apiKeys' => ['fileNumber', 'id_file_num', 'file_number', 'id_file_number']],
            ['key' => 'passportNumber', 'apiKeys' => ['passportNumber', 'id_number', 'passportNo', 'passport_number', 'documentNumber']],
            ['key' => 'dob', 'apiKeys' => ['dob', 'id_dob', 'dateOfBirth', 'birthDate', 'birth_date']],
            ['key' => 'issueDate', 'apiKeys' => ['issueDate', 'id_doi', 'dateOfIssue', 'issue_date']],
            ['key' => 'expiryDate', 'apiKeys' => ['expiryDate', 'id_doe', 'dateOfExpiry', 'expirationDate', 'expiry_date']],
            ['key' => 'nationality', 'apiKeys' => ['nationality', 'id_nationality']],
            ['key' => 'sex', 'apiKeys' => ['sex', 'id_gender', 'gender']],
            ['key' => 'countryCode', 'apiKeys' => ['countryCode', 'id_country_code', 'country_code']],
        ];

        foreach ($otherFieldMappings as $mapping) {
            $apiVal = null;
            foreach ($mapping['apiKeys'] as $ak) {
                if (!empty($apiFields[$ak])) {
                    $apiVal = $apiFields[$ak];
                    break;
                }
            }
            $rawVal = $rawFields[$mapping['key']] ?? null;

            $comp = self::compareAndPickField($apiVal, $rawVal, $mapping['key']);
            $fields[$mapping['key']] = $comp['value'];

            if ($comp['status'] === 'orange') {
                $lowConfidence[] = $mapping['key'];
                if ($comp['reason']) {
                    $fieldReasons[$mapping['key']] = $comp['reason'];
                }
            }
        }

        // Confidence boost from MRZ check digits
        if ($mrzL2) {
            $val2 = MrzReader::validateMrzCheckDigits($mrzL2);
            if ($val2['valid'] && !empty($val2['fields']['checkDigits'])) {
                $cd = $val2['fields']['checkDigits'];
                if ($cd['passportNumber']) {
                    $lowConfidence = array_diff($lowConfidence, ['passportNumber']);
                    unset($fieldReasons['passportNumber']);
                }
                if ($cd['dob']) {
                    $lowConfidence = array_diff($lowConfidence, ['dob']);
                    unset($fieldReasons['dob']);
                }
                if ($cd['expiryDate']) {
                    $lowConfidence = array_diff($lowConfidence, ['expiryDate']);
                    unset($fieldReasons['expiryDate']);
                }
                if ($cd['composite']) {
                    $lowConfidence = array_diff($lowConfidence, ['nationality', 'sex']);
                    unset($fieldReasons['nationality'], $fieldReasons['sex']);
                }
            }
        }

        return [
            'fields'        => $fields,
            'lowConfidence' => array_values(array_unique($lowConfidence)),
            'fieldReasons'  => $fieldReasons,
            'mrz'           => $discoveredMrz,
        ];
    }
}
