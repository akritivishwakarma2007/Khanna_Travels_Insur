<?php
/**
 * quotation_app/src/Services/OCR/MrzReader.php
 * ICAO 9303 Part 4 (TD3: 2 lines of 44 characters) parser, cleaner, validator, and reconciler.
 * Exact mathematical parity with server/services/ocr/mrzReader.js and js/issuePolicy/mrzUtils.js.
 */

declare(strict_types=1);

namespace Services\OCR;

class MrzReader {
    public const WEIGHTS = [7, 3, 1];

    public static function getCharValue(?string $char): int {
        if (!$char || $char === '<') {
            return 0;
        }
        $upper = strtoupper($char);
        $code = ord($upper[0]);
        if ($code >= 48 && $code <= 57) {
            return $code - 48; // '0'-'9'
        }
        if ($code >= 65 && $code <= 90) {
            return $code - 65 + 10; // 'A'-'Z'
        }
        return 0;
    }

    public static function calculateCheckDigit(string $input): int {
        $sum = 0;
        $len = strlen($input);
        for ($i = 0; $i < $len; $i++) {
            $val = self::getCharValue($input[$i]);
            $sum += $val * self::WEIGHTS[$i % 3];
        }
        return $sum % 10;
    }

    public static function verifyCheckDigit(string $input, $expectedDigit): bool {
        $calc = self::calculateCheckDigit($input);
        $expStr = (string)$expectedDigit;
        if ($expStr === '<') {
            return $calc === 0;
        }
        return $calc === (int)$expStr;
    }

    public static function cleanMrzLine1(?string $rawLine): ?string {
        if (!$rawLine || !is_string($rawLine)) {
            return null;
        }

        // 1. Remove all spaces
        $line = preg_replace('/\s+/', '', strtoupper($rawLine));
        if (strlen($line) < 30) {
            return null;
        }

        // Convert obvious chevron misreads («, ‹, (, [, {)
        $line = preg_replace('/[\x{00AB}\x{2039}\(\[\{]/u', '<', $line);

        // Must start with P + one char + 3-letter country code
        if (preg_match('/^P([<A-Z0-9])([A-Z]{3})(.*)$/', $line, $m)) {
            $line = 'P<' . $m[2] . $m[3];
        } elseif (preg_match('/^P([A-Z]{3})(.*)$/', $line, $m2)) {
            $line = 'P<' . $m2[1] . $m2[2];
        } else {
            return null;
        }

        $prefix = substr($line, 0, 5);
        $rest = substr($line, 5);

        // In Line 1, runs of 'K' (2 or more) are fillers misread as K
        $rest = preg_replace_callback('/K{2,}/', function ($m) {
            return str_repeat('<', strlen($m[0]));
        }, $rest);

        // Trailing K's at the end of line are fillers
        $rest = preg_replace_callback('/K+$/', function ($m) {
            return str_repeat('<', strlen($m[0]));
        }, $rest);

        // Convert K< to << and <K (followed by filler or end) to <<
        $rest = str_replace('K<', '<<', $rest);
        $rest = preg_replace('/<K(?=[<0-9]|$)/', '<<', $rest);

        $line = $prefix . $rest;

        if (strlen($line) < 44) {
            $line = str_pad($line, 44, '<');
        } elseif (strlen($line) > 44) {
            $line = substr($line, 0, 44);
        }

        return $line;
    }

    public static function cleanMrzLine2(?string $rawLine): ?string {
        if (!$rawLine || !is_string($rawLine)) {
            return null;
        }

        $line = preg_replace('/\s+/', '', strtoupper($rawLine));
        if (strlen($line) < 30) {
            return null;
        }

        $line = preg_replace('/[\x{00AB}\x{2039}\(\[\{]/u', '<', $line);
        $line = preg_replace_callback('/K+$/', function ($m) {
            return str_repeat('<', strlen($m[0]));
        }, $line);

        if (strlen($line) < 44) {
            $line = str_pad($line, 44, '<');
        } elseif (strlen($line) > 44) {
            $line = substr($line, 0, 44);
        }

        return $line;
    }

    public static function parseMrzLine1Name(?string $line1): array {
        if (!$line1 || strlen($line1) < 10) {
            return ['surname' => '', 'givenNames' => '', 'emptySurname' => false];
        }

        $namesPart = substr($line1, 5);
        $firstSep = strpos($namesPart, '<<');

        if ($firstSep === 0) {
            // Empty surname on the passport (MRZ starts with P<IND<<GIVEN)
            $givenRaw = trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', rtrim(substr($namesPart, 2), '<'))));
            return [
                'surname'      => '',
                'givenNames'   => $givenRaw,
                'emptySurname' => true,
            ];
        }

        if ($firstSep !== false) {
            $surnameRaw = trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', substr($namesPart, 0, $firstSep))));
            $givenRaw = trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', rtrim(substr($namesPart, $firstSep + 2), '<'))));
            return [
                'surname'      => $surnameRaw,
                'givenNames'   => $givenRaw,
                'emptySurname' => false,
            ];
        }

        $surnameRaw = trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', rtrim($namesPart, '<'))));
        return [
            'surname'      => $surnameRaw,
            'givenNames'   => '',
            'emptySurname' => false,
        ];
    }

    public static function parseMrzDate(?string $yymmdd, string $type = 'dob'): ?string {
        if (!$yymmdd || strlen($yymmdd) !== 6 || !preg_match('/^\d{6}$/', $yymmdd)) {
            return null;
        }

        $yy = (int)substr($yymmdd, 0, 2);
        $mm = substr($yymmdd, 2, 2);
        $dd = substr($yymmdd, 4, 2);

        $currentYear = (int)gmdate('Y');
        $currentYY = $currentYear % 100;

        if ($type === 'expiry') {
            $yyyy = $yy >= ($currentYY - 10) ? 2000 + $yy : 1900 + $yy;
        } else {
            $yyyy = (2000 + $yy > $currentYear) ? 1900 + $yy : 2000 + $yy;
        }

        return sprintf('%04d-%s-%s', $yyyy, $mm, $dd);
    }

    public static function toMrzDate(?string $yyyymmdd): string {
        if (!$yyyymmdd || !is_string($yyyymmdd)) {
            return '<<<<<<';
        }
        $clean = preg_replace('/\D/', '', $yyyymmdd);
        if (strlen($clean) === 8) {
            return substr($clean, 2); // take YYMMDD
        }
        return substr(str_pad($clean, 6, '<'), 0, 6);
    }

    public static function validateMrzCheckDigits(?string $line2): array {
        if (!$line2 || strlen($line2) !== 44) {
            return ['valid' => false, 'errors' => ['Line 2 must be 44 characters']];
        }

        $errors = [];

        // 1. Passport number (0-8) + check digit (9)
        $pNumStr = substr($line2, 0, 9);
        $pNumCd = substr($line2, 9, 1);
        $pNumValid = self::verifyCheckDigit($pNumStr, $pNumCd);
        if (!$pNumValid) {
            $errors[] = 'Passport number check digit failed';
        }

        // 2. Nationality (10-12)
        $nationality = str_replace('<', '', substr($line2, 10, 3));

        // 3. DOB (13-18) + check digit (19)
        $dobStr = substr($line2, 13, 6);
        $dobCd = substr($line2, 19, 1);
        $dobValid = self::verifyCheckDigit($dobStr, $dobCd);
        if (!$dobValid) {
            $errors[] = 'DOB check digit failed';
        }

        // 4. Sex (20)
        $sex = substr($line2, 20, 1);

        // 5. Expiry (21-26) + check digit (27)
        $expStr = substr($line2, 21, 6);
        $expCd = substr($line2, 27, 1);
        $expValid = self::verifyCheckDigit($expStr, $expCd);
        if (!$expValid) {
            $errors[] = 'Expiry date check digit failed';
        }

        // 6. Composite (43) over chars 0-9, 13-19, 21-42
        $compositeInput = substr($line2, 0, 10) . substr($line2, 13, 7) . substr($line2, 21, 22);
        $compositeCd = substr($line2, 43, 1);
        $compositeValid = self::verifyCheckDigit($compositeInput, $compositeCd);
        if (!$compositeValid) {
            $errors[] = 'Composite check digit failed';
        }

        return [
            'valid'  => count($errors) === 0,
            'errors' => $errors,
            'fields' => [
                'passportNumber' => str_replace('<', '', $pNumStr),
                'nationality'    => $nationality,
                'sex'            => $sex === '<' ? 'X' : $sex,
                'dobStr'         => $dobStr,
                'expStr'         => $expStr,
                'dob'            => self::parseMrzDate($dobStr, 'dob'),
                'expiryDate'     => self::parseMrzDate($expStr, 'expiry'),
                'checkDigits'    => [
                    'passportNumber' => $pNumValid,
                    'dob'            => $dobValid,
                    'expiryDate'     => $expValid,
                    'composite'      => $compositeValid,
                ]
            ]
        ];
    }

    public static function findMrzLines($lines): ?array {
        if (!$lines) {
            return null;
        }
        $lineArray = is_array($lines) ? $lines : preg_split('/[\r\n]+/', (string)$lines);

        $count = count($lineArray);
        for ($i = 0; $i < $count; $i++) {
            $raw1 = trim((string)$lineArray[$i]);
            $clean1 = self::cleanMrzLine1($raw1);
            if ($clean1) {
                for ($j = $i + 1; $j < min($i + 4, $count); $j++) {
                    $raw2 = trim((string)$lineArray[$j]);
                    $clean2 = self::cleanMrzLine2($raw2);
                    if ($clean2) {
                        $val = self::validateMrzCheckDigits($clean2);
                        if ($val['valid'] || strlen($clean2) === 44) {
                            return [$clean1, $clean2];
                        }
                    }
                }
            }
        }
        return null;
    }

    public static function generateMrzTd3(array $data): array {
        $issuingCountry = $data['issuingCountry'] ?? 'IND';
        $surname = $data['surname'] ?? '';
        $givenNames = $data['givenNames'] ?? '';
        $passportNumber = $data['passportNumber'] ?? '';
        $nationality = $data['nationality'] ?? 'IND';
        $dob = $data['dob'] ?? '';
        $sex = $data['sex'] ?? 'M';
        $expiryDate = $data['expiryDate'] ?? '';
        $optionalData = $data['optionalData'] ?? '';

        // Line 1: P<IND<SURNAME<<GIVEN<NAMES<<<<... (44 chars)
        $cleanSurname = preg_replace('/[^A-Z]/', '<', strtoupper($surname));
        $cleanGiven = preg_replace('/[^A-Z]/', '<', strtoupper($givenNames));
        $nameField = "{$cleanSurname}<<{$cleanGiven}";
        $nameField = preg_replace('/<+/', '<', $nameField);
        $nameField = preg_replace('/<<+/', '<<', $nameField);
        $line1Base = 'P<' . substr(str_pad(strtoupper($issuingCountry), 3, '<'), 0, 3) . $nameField;
        $line1 = substr(str_pad($line1Base, 44, '<'), 0, 44);

        // Line 2:
        $pNum = substr(str_pad(preg_replace('/[^A-Z0-9]/', '', strtoupper($passportNumber)), 9, '<'), 0, 9);
        $pNumCd = self::calculateCheckDigit($pNum);

        $nat = substr(str_pad(strtoupper($nationality), 3, '<'), 0, 3);

        $dobStr = self::toMrzDate($dob);
        $dobCd = self::calculateCheckDigit($dobStr);

        $sexUpper = strtoupper($sex);
        $sexChar = in_array($sexUpper, ['M', 'F', 'X'], true) ? $sexUpper : '<';

        $expStr = self::toMrzDate($expiryDate);
        $expCd = self::calculateCheckDigit($expStr);

        $opt = substr(str_pad(preg_replace('/[^A-Z0-9]/', '<', strtoupper($optionalData)), 14, '<'), 0, 14);
        $optCd = str_replace('<', '', $opt) !== '' ? (string)self::calculateCheckDigit($opt) : '<';

        $compositeInput = "{$pNum}{$pNumCd}{$dobStr}{$dobCd}{$expStr}{$expCd}{$opt}{$optCd}";
        $compositeCd = self::calculateCheckDigit($compositeInput);

        $line2 = "{$pNum}{$pNumCd}{$nat}{$dobStr}{$dobCd}{$sexChar}{$expStr}{$expCd}{$opt}{$optCd}{$compositeCd}";

        return ['line1' => $line1, 'line2' => $line2];
    }

    public static function validateMrzTd3(?string $line1, ?string $line2): array {
        $errors = [];
        $fields = [
            'documentCode'   => '',
            'issuingCountry' => '',
            'surname'        => '',
            'givenNames'     => '',
            'passportNumber' => '',
            'nationality'    => '',
            'dob'            => null,
            'sex'            => '',
            'expiryDate'     => null,
            'optionalData'   => '',
        ];

        $l1 = strtoupper(trim((string)$line1));
        $l2 = strtoupper(trim((string)$line2));

        if (strlen($l1) !== 44) {
            $errors[] = "MRZ Line 1 must be exactly 44 characters (received " . strlen($l1) . ")";
        }
        if (strlen($l2) !== 44) {
            $errors[] = "MRZ Line 2 must be exactly 44 characters (received " . strlen($l2) . ")";
        }

        if (count($errors) > 0) {
            return ['valid' => false, 'errors' => $errors, 'fields' => $fields];
        }

        // Parse Line 1
        $fields['documentCode'] = str_replace('<', '', substr($l1, 0, 2));
        $fields['issuingCountry'] = str_replace('<', '', substr($l1, 2, 3));

        $namesPart = substr($l1, 5);
        $nameParts = explode('<<', $namesPart);
        $fields['surname'] = trim(str_replace('<', ' ', $nameParts[0] ?? ''));
        $fields['givenNames'] = trim(str_replace('<', ' ', implode(' ', array_slice($nameParts, 1))));

        // Parse Line 2
        $pNumStr = substr($l2, 0, 9);
        $pNumCd = substr($l2, 9, 1);
        $fields['passportNumber'] = str_replace('<', '', $pNumStr);
        $fields['nationality'] = str_replace('<', '', substr($l2, 10, 3));

        $dobStr = substr($l2, 13, 6);
        $dobCd = substr($l2, 19, 1);
        $fields['dob'] = self::parseMrzDate($dobStr, 'dob');

        $sexChar = substr($l2, 20, 1);
        $fields['sex'] = $sexChar === '<' ? 'X' : $sexChar;

        $expStr = substr($l2, 21, 6);
        $expCd = substr($l2, 27, 1);
        $fields['expiryDate'] = self::parseMrzDate($expStr, 'expiry');

        $optStr = substr($l2, 28, 14);
        $optCd = substr($l2, 42, 1);
        $fields['optionalData'] = str_replace('<', '', $optStr);

        $compositeCd = substr($l2, 43, 1);

        $val2 = self::validateMrzCheckDigits($l2);

        return [
            'valid'  => $val2['valid'],
            'errors' => $val2['errors'],
            'fields' => $fields,
        ];
    }

    public static function checkNameMatch(?string $name1, ?string $name2): bool {
        if (!$name1 || !$name2) {
            return false;
        }

        $normalize = function (string $s): array {
            $clean = preg_replace('/[^A-Za-z0-9]/', ' ', strtoupper($s));
            $parts = preg_split('/\s+/', trim($clean));
            sort($parts);
            return array_filter($parts);
        };

        $parts1 = $normalize($name1);
        $parts2 = $normalize($name2);

        return implode(' ', $parts1) === implode(' ', $parts2);
    }

    public static function checkPassportValidity(?string $expiryDate, ?string $tripEndDate, int $marginMonths = 3): array {
        if (!$expiryDate || !$tripEndDate) {
            return ['validPastTripEnd' => false, 'validWithMargin' => false];
        }

        $expTime = strtotime($expiryDate);
        $tripTime = strtotime($tripEndDate);
        $marginTime = strtotime("+{$marginMonths} months", $tripTime);

        return [
            'validPastTripEnd' => $expTime >= $tripTime,
            'validWithMargin'  => $expTime >= $marginTime,
        ];
    }
}
