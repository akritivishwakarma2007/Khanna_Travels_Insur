<?php
/**
 * quotation_app/src/Services/OCR/OcrService.php
 * Real Passport OCR Service with AZAPI.ai Client & Gemini Vision AI Fallback/Augmentation.
 * Exact parity with server/services/ocr/index.js.
 */

declare(strict_types=1);

namespace Services\OCR;

use Exception;

class OcrService {
    public static function synthesizeTd3Mrz(array $data): ?array {
        $passportNumber = $data['passportNumber'] ?? null;
        $dob = $data['dob'] ?? null;
        $expiryDate = $data['expiryDate'] ?? null;

        if (!$passportNumber || !$dob || !$expiryDate) {
            return null;
        }

        $calc = function (string $str): int {
            return MrzReader::calculateCheckDigit($str);
        };

        $toMrzDate = function (?string $dateStr): string {
            if (!$dateStr) return '<<<<<<';
            if (preg_match('/^(\d{4})[.\/-](\d{2})[.\/-](\d{2})$/', $dateStr, $m)) {
                return substr($m[1], 2) . $m[2] . $m[3];
            }
            if (preg_match('/^(\d{2})[.\/-](\d{2})[.\/-](\d{4})$/', $dateStr, $m)) {
                return substr($m[3], 2) . $m[2] . $m[1];
            }
            $clean = preg_replace('/\D/', '', (string)$dateStr);
            if (strlen($clean) === 8) return substr($clean, 2);
            return substr(str_pad($clean, 6, '<'), 0, 6);
        };

        $nat = substr(str_pad(preg_replace('/[^A-Z]/', '', strtoupper($data['nationality'] ?? 'IND')), 3, '<'), 0, 3);
        $sName = preg_replace('/[^A-Z]/', '', strtoupper($data['surname'] ?? ''));
        $gNames = preg_replace('/[^A-Z]/', '<', strtoupper($data['givenNames'] ?? ''));
        $line1 = substr(str_pad("P<{$nat}{$sName}<<{$gNames}", 44, '<'), 0, 44);

        $pNum = substr(str_pad(preg_replace('/[^A-Z0-9]/', '', strtoupper($passportNumber)), 9, '<'), 0, 9);
        $pNumCd = $calc($pNum);

        $dobStr = $toMrzDate($dob);
        $dobCd = $calc($dobStr);

        $sex = strtoupper($data['sex'] ?? 'X');
        $sexChar = in_array($sex[0] ?? 'X', ['M', 'F', 'X'], true) ? $sex[0] : 'X';

        $expStr = $toMrzDate($expiryDate);
        $expCd = $calc($expStr);

        $opt = '<<<<<<<<<<<<<<';
        $optCd = '<';

        $compositeInput = "{$pNum}{$pNumCd}{$dobStr}{$dobCd}{$expStr}{$expCd}{$opt}{$optCd}";
        $compositeCd = $calc($compositeInput);

        $line2 = "{$pNum}{$pNumCd}{$nat}{$dobStr}{$dobCd}{$sexChar}{$expStr}{$expCd}{$opt}{$optCd}{$compositeCd}";

        return [$line1, $line2];
    }

    public static function mapOcrResponse(array $ocrJson = []): array {
        if (empty($ocrJson)) {
            return self::getEmptyRawShape();
        }

        $d = $ocrJson['output'] ?? $ocrJson['data'] ?? $ocrJson['result'] ?? $ocrJson['response'] ?? $ocrJson['passport'] ?? $ocrJson;
        if (!is_array($d)) {
            return self::getEmptyRawShape();
        }

        // Extract MRZ
        $mrz = null;
        if (!empty($d['mrz']) && is_array($d['mrz'])) {
            $mrz = $d['mrz'];
        } elseif (!empty($d['mrz_line1']) && !empty($d['mrz_line2'])) {
            $mrz = [$d['mrz_line1'], $d['mrz_line2']];
        } elseif (!empty($d['mrz_line_1']) && !empty($d['mrz_line_2'])) {
            $mrz = [$d['mrz_line_1'], $d['mrz_line_2']];
        } elseif (!empty($d['mrz']) && is_string($d['mrz'])) {
            $mrz = preg_split('/[\r\n]+/', $d['mrz']);
        } elseif (!empty($d['machineReadableZone']['lines'])) {
            $mrz = $d['machineReadableZone']['lines'];
        }

        $rawLinesInput = $ocrJson['rawLines'] ?? $ocrJson['lines'] ?? $ocrJson['rawText'] ?? $ocrJson['text']
            ?? $d['rawLines'] ?? $d['lines'] ?? $d['rawText'] ?? $d['text'] ?? [];

        $parsedPage = PrintedFieldsReader::parsePrintedPassportPage($rawLinesInput, $d, $mrz);
        $fields = $parsedPage['fields'] ?? [];

        $lowConfidence = $parsedPage['lowConfidence'] ?? [];
        $fieldReasons = $parsedPage['fieldReasons'] ?? [];

        if (!empty($d['lowConfidence']) && is_array($d['lowConfidence'])) {
            $lowConfidence = array_merge($lowConfidence, $d['lowConfidence']);
        } elseif (!empty($d['low_confidence']) && is_array($d['low_confidence'])) {
            $lowConfidence = array_merge($lowConfidence, $d['low_confidence']);
        } elseif (!empty($d['uncertainFields']) && is_array($d['uncertainFields'])) {
            $lowConfidence = array_merge($lowConfidence, $d['uncertainFields']);
        }

        $mrz = $parsedPage['mrz'] ?? $mrz;

        $givenNames = $fields['givenNames'] ?? null;
        $surname = $fields['surname'] ?? null;

        $passportNumber = $fields['passportNumber'] ?? ($d['id_number'] ?? ($d['passportNumber'] ?? ($d['passportNo'] ?? ($d['passport_number'] ?? ($d['documentNumber'] ?? null)))));
        $rawCountryCode = $fields['countryCode'] ?? ($d['id_country_code'] ?? ($d['countryCode'] ?? ($d['country_code'] ?? null)));
        $rawNat = $fields['nationality'] ?? ($d['id_nationality'] ?? ($d['nationality'] ?? null));
        $nationality = ($rawNat === 'INDIAN' ? 'IND' : $rawNat) ?: $rawCountryCode ?: null;
        $countryCode = $rawCountryCode ?: $nationality ?: 'IND';
        $sex = $fields['sex'] ?? ($d['id_gender'] ?? ($d['sex'] ?? ($d['gender'] ?? null)));
        $dob = $fields['dob'] ?? ($d['id_dob'] ?? ($d['dob'] ?? ($d['dateOfBirth'] ?? ($d['birthDate'] ?? ($d['birth_date'] ?? null)))));
        $placeOfBirth = $fields['placeOfBirth'] ?? ($d['id_place_of_birth'] ?? ($d['placeOfBirth'] ?? ($d['birthPlace'] ?? null)));
        $placeOfIssue = $fields['placeOfIssue'] ?? ($d['id_place_of_issue'] ?? ($d['placeOfIssue'] ?? ($d['issuePlace'] ?? null)));
        $issueDate = $fields['issueDate'] ?? ($d['id_doi'] ?? ($d['issueDate'] ?? ($d['dateOfIssue'] ?? ($d['issue_date'] ?? null))));
        $expiryDate = $fields['expiryDate'] ?? ($d['id_doe'] ?? ($d['expiryDate'] ?? ($d['dateOfExpiry'] ?? ($d['expirationDate'] ?? ($d['expiry_date'] ?? null)))));
        $fatherName = $fields['fatherName'] ?? ($d['id_caretaker_name'] ?? ($d['fatherName'] ?? ($d['father_name'] ?? ($d['id_father_name'] ?? null))));
        $motherName = $fields['motherName'] ?? ($d['motherName'] ?? ($d['mother_name'] ?? ($d['id_mother_name'] ?? null)));
        $spouseName = $fields['spouseName'] ?? ($d['spouseName'] ?? ($d['spouse_name'] ?? ($d['id_spouse_name'] ?? null)));
        $address = $fields['address'] ?? ($d['id_address'] ?? ($d['address'] ?? ($d['fullAddress'] ?? ($d['residentialAddress'] ?? null))));
        $fileNumber = $fields['fileNumber'] ?? ($d['id_file_num'] ?? ($d['fileNumber'] ?? ($d['file_number'] ?? ($d['id_file_number'] ?? null))));
        $issuingCountry = $rawCountryCode ?: ($d['issuingCountry'] ?? ($d['issuing_country'] ?? ($d['country'] ?? 'IND')));

        // Address parsing
        $addressLine = $d['addressLine'] ?? ($d['address_line'] ?? ($d['street'] ?? null));
        $city = $d['city'] ?? ($d['district'] ?? null);
        $state = $d['state'] ?? null;
        $pinCode = $d['pinCode'] ?? ($d['pincode'] ?? ($d['pin'] ?? ($d['id_pin'] ?? ($d['id_pincode'] ?? null))));
        $country = $d['country'] ?? 'India';

        if ($address) {
            $addrParsed = AddressParser::parseIndianAddressSync($address, ['nationality' => $nationality ?: 'IND']);
            if (!$addressLine && !empty($addrParsed['addressLine'])) $addressLine = $addrParsed['addressLine'];
            if (!$city && !empty($addrParsed['city'])) $city = $addrParsed['city'];
            if (!$state && !empty($addrParsed['state'])) $state = $addrParsed['state'];
            if (!$pinCode && !empty($addrParsed['pinCode'])) $pinCode = $addrParsed['pinCode'];
            if (!$country && !empty($addrParsed['country'])) $country = $addrParsed['country'];

            if (!empty($addrParsed['lowConfidence'])) {
                $lowConfidence = array_merge($lowConfidence, $addrParsed['lowConfidence']);
            }
            if (!empty($addrParsed['fieldStatuses'])) {
                foreach ($addrParsed['fieldStatuses'] as $k => $info) {
                    if (!empty($info['message'])) {
                        $fieldReasons[$k] = $info['message'];
                    }
                }
            }
        }

        $pin = $pinCode ?: ($d['id_pin'] ?? ($d['pin'] ?? null));
        if (!$pin && $address) {
            if (preg_match('/\b([1-9]\d{5})\b/', $address, $pinM)) {
                $pin = $pinM[1];
            }
        }

        // Synthesize MRZ if not provided by OCR
        if (!$mrz && $passportNumber && $dob && $expiryDate) {
            $mrz = self::synthesizeTd3Mrz([
                'passportNumber' => $passportNumber,
                'nationality'    => $nationality ?: 'IND',
                'sex'            => $sex ?: 'X',
                'dob'            => $dob,
                'expiryDate'     => $expiryDate,
                'surname'        => $surname ?: '',
                'givenNames'     => $givenNames ?: '',
            ]);
        }

        return [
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
            'lowConfidence'  => array_values(array_unique($lowConfidence)),
            'fieldReasons'   => $fieldReasons,
        ];
    }

    public static function getEmptyRawShape(): array {
        return [
            'givenNames'     => null,
            'surname'        => null,
            'passportNumber' => null,
            'nationality'    => null,
            'countryCode'    => null,
            'sex'            => null,
            'dob'            => null,
            'placeOfBirth'   => null,
            'placeOfIssue'   => null,
            'issueDate'      => null,
            'expiryDate'     => null,
            'fatherName'     => null,
            'motherName'     => null,
            'spouseName'     => null,
            'address'        => null,
            'pin'            => null,
            'fileNumber'     => null,
            'issuingCountry' => null,
            'addressLine'    => null,
            'city'           => null,
            'state'          => null,
            'pinCode'        => null,
            'country'        => null,
            'mrz'            => null,
            'lowConfidence'  => [],
            'fieldReasons'   => [],
        ];
    }

    public static function classifyPageResult(array $mapped, array $rawJson): array {
        $rawOutput = $rawJson['output'] ?? $rawJson['data'] ?? $rawJson;
        $rawText = strtolower(json_encode($rawOutput));

        $hasMrz = !empty($mapped['mrz']) && is_array($mapped['mrz']) && count(array_filter($mapped['mrz'], function ($l) {
            return is_string($l) && str_starts_with(trim($l), 'P<');
        })) > 0;

        $hasPassportNum = !empty($mapped['passportNumber']) && trim((string)$mapped['passportNumber']) !== '';
        $hasCoreData = (!empty($mapped['givenNames']) || !empty($mapped['surname'])) && (!empty($mapped['dob']) || !empty($mapped['expiryDate']));
        $hasFrontLabels = str_contains($rawText, 'surname') || str_contains($rawText, 'given') || str_contains($rawText, 'date of birth') || str_contains($rawText, 'date of expiry');

        $isDataPage = $hasMrz || ($hasPassportNum && ($hasCoreData || !empty($mapped['dob']) || !empty($mapped['expiryDate']))) || ($hasFrontLabels && ($hasPassportNum || $hasCoreData));

        $hasAddress = !empty($mapped['address']) && trim((string)$mapped['address']) !== '';
        $hasFamily = !empty($mapped['fatherName']) || !empty($mapped['motherName']) || !empty($mapped['spouseName']);
        $hasFileNo = !empty($mapped['fileNumber']) && trim((string)$mapped['fileNumber']) !== '';
        $hasBackLabels = str_contains($rawText, 'address') || str_contains($rawText, 'father') || str_contains($rawText, 'mother') || str_contains($rawText, 'spouse') || str_contains($rawText, 'file') || str_contains($rawText, 'guardian');

        $isBackPage = $hasAddress || $hasFamily || $hasFileNo || ($hasBackLabels && ($hasAddress || $hasFamily || !empty($mapped['pin'])));

        return ['isDataPage' => $isDataPage, 'isBackPage' => $isBackPage];
    }

    public static function callAzapiOcr(array $pageFile, string $ocrApiUrl, string $ocrApiKey, int $timeoutMs): array {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'cURL extension not available'];
        }

        $ch = curl_init($ocrApiUrl);

        $tmpFile = tempnam(sys_get_temp_dir(), 'azapi_');
        file_put_contents($tmpFile, $pageFile['buffer']);

        $cfile = new \CURLFile($tmpFile, $pageFile['mimetype'] ?? 'image/jpeg', $pageFile['originalname'] ?? 'passport_page.jpg');
        $postData = ['front' => $cfile];

        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: {$ocrApiKey}",
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, $timeoutMs);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        @unlink($tmpFile);

        if ($response === false) {
            return ['ok' => false, 'error' => $curlErr ?: 'cURL request failed'];
        }

        $json = json_decode($response, true);

        if ($httpCode === 401 || $httpCode === 403) {
            return ['ok' => false, 'status' => $httpCode, 'error' => 'AUTH_FAILED'];
        }

        if ($httpCode >= 400 || !$json) {
            return ['ok' => false, 'status' => $httpCode, 'json' => $json, 'rawText' => $response];
        }

        if (($json['status'] ?? '') === 'Failed' || (array_key_exists('output', $json) && $json['output'] === null && ($json['status'] ?? '') !== 'Success')) {
            return ['ok' => false, 'status' => 200, 'json' => $json, 'rawText' => $response];
        }

        return ['ok' => true, 'status' => $httpCode, 'json' => $json];
    }

    public static function extractMrzWithAi(string $fileBuffer, string $mimeType = 'image/jpeg'): ?array {
        $apiKey = $GLOBALS['config']['ocr']['gemini_api_key']
            ?? $GLOBALS['config']['api_keys']['gemini_api_key']
            ?? '';
        if (!$apiKey || !$fileBuffer || !function_exists('curl_init')) {
            return null;
        }

        $base64Data = base64_encode($fileBuffer);
        $prompt = "You are a passport MRZ and data reader.
Analyze this Indian passport photo/scan.
Extract the Machine Readable Zone (MRZ) lines and printed fields accurately as JSON with these keys:
{
  \"mrzLine1\": \"ICAO 9303 TD3 Line 1 (starts with P<IND..., exactly 44 chars, or null)\",
  \"mrzLine2\": \"ICAO 9303 TD3 Line 2 (9-char passport number + check digit + IND + 6-digit DOB + check digit + sex + 6-digit expiry + check digit, exactly 44 chars, or null)\",
  \"surname\": \"printed Surname field exactly as printed on the passport (null if blank)\",
  \"givenNames\": \"printed Given Name(s) field exactly as printed\",
  \"passportNumber\": \"printed passport number\",
  \"dob\": \"printed date of birth (DD/MM/YYYY or YYYY-MM-DD)\",
  \"expiryDate\": \"printed expiry date (DD/MM/YYYY or YYYY-MM-DD)\",
  \"issueDate\": \"printed date of issue\",
  \"sex\": \"printed sex (M/F/X)\",
  \"nationality\": \"IND\",
  \"placeOfBirth\": \"printed place of birth exactly as printed (full line including commas/spaces)\",
  \"placeOfIssue\": \"printed place of issue exactly as printed\",
  \"fatherName\": \"printed father / legal guardian name if on back page\",
  \"motherName\": \"printed mother name if on back page\",
  \"spouseName\": \"printed spouse name if on back page\",
  \"address\": \"printed address if on back page\",
  \"fileNumber\": \"printed file number\",
  \"rawLines\": [\"array of each printed line of text from top to bottom on the page\"]
}
Only return valid JSON without markdown wrapping.";

        $candidateModels = ['gemini-3.5-flash-lite', 'gemini-3.8-flash', 'gemini-flash-latest'];

        foreach ($candidateModels as $model) {
            $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}");
            $reqBody = [
                'contents' => [[
                    'parts' => [
                        ['text' => $prompt],
                        ['inlineData' => ['mimeType' => $mimeType ?: 'image/jpeg', 'data' => $base64Data]],
                    ]
                ]],
                'generationConfig' => ['responseMimeType' => 'application/json'],
            ];

            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($reqBody));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);

            $res = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code === 200 && is_string($res)) {
                $json = json_decode($res, true);
                $txt = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;
                if ($txt) {
                    $aiData = json_decode($txt, true);
                    if ($aiData) {
                        return $aiData;
                    }
                }
            }
        }

        return null;
    }

    public static function extractPassport(array $files): array {
        $rawFiles = [];
        if (isset($files['front']) && !empty($files['front']['buffer'])) {
            $rawFiles[] = $files['front'];
            if (!empty($files['back']['buffer'])) {
                $rawFiles[] = $files['back'];
            }
        } elseif (is_array($files)) {
            foreach ($files as $f) {
                if (!empty($f['buffer'])) {
                    $rawFiles[] = $f;
                }
            }
        }

        if (count($rawFiles) === 0) {
            $err = new Exception('Attach the passport photo page.', 400);
            throw $err;
        }

        $ocrConfig = $GLOBALS['config']['ocr'] ?? ($GLOBALS['config']['api_keys'] ?? []);
        $ocrApiUrl = $ocrConfig['api_url'] ?? ($ocrConfig['ocr_api_url'] ?? 'https://ocr.azapi.ai/ind0005d');
        $ocrApiKey = $ocrConfig['api_key'] ?? ($ocrConfig['ocr_api_key'] ?? '');
        $geminiKey = $ocrConfig['gemini_api_key'] ?? ($ocrConfig['gemini_key'] ?? '');
        $timeoutMs = (int)($ocrConfig['timeout_ms'] ?? ($GLOBALS['config']['app']['ocr_timeout_ms'] ?? 25000));

        if (!$ocrApiKey && !$geminiKey) {
            $err = new Exception('OCR API key is not configured. Please set OCR_API_KEY or GEMINI_API_KEY in config.php.', 502);
            throw $err;
        }

        // 1. Preprocess images: dimension validation (reject < 980 px), EXIF auto-rotation, contrast
        $preprocessed = [];
        foreach ($rawFiles as $rf) {
            $prep = ImagePreprocessor::preprocessPassportImage($rf['buffer'], $rf['mimetype'] ?? 'image/jpeg');
            $preprocessed[] = array_merge($rf, [
                'buffer'        => $prep['processedBuffer'],
                'mrzCropBuffer' => $prep['mrzCropBuffer'],
                'originalWidth' => $prep['width'],
            ]);
        }

        // 2. Call AZAPI OCR for candidate pages
        $pageResponses = [];
        if ($ocrApiKey) {
            foreach ($preprocessed as $page) {
                $pageResponses[] = self::callAzapiOcr($page, $ocrApiUrl, $ocrApiKey, $timeoutMs);
            }
        }

        // 3. Classify each page (Front Data Page vs Back Page)
        $frontData = null;
        $backData = null;
        $hasFront = false;
        $hasBack = false;
        $frontCandidatePage = null;

        foreach ($pageResponses as $idx => $res) {
            if (!$res['ok'] || empty($res['json'])) {
                continue;
            }

            $mapped = self::mapOcrResponse($res['json']);
            $classification = self::classifyPageResult($mapped, $res['json']);

            if ($classification['isDataPage']) {
                if (!$frontData) {
                    $frontData = $mapped;
                    $hasFront = true;
                    $frontCandidatePage = $preprocessed[$idx];
                } else {
                    $frontData = Normalizer::mergeSides($frontData, $mapped);
                }
            }

            if ($classification['isBackPage']) {
                if (!$backData) {
                    $backData = $mapped;
                    $hasBack = true;
                } else {
                    $backData = Normalizer::mergeSides($backData, $mapped);
                    $hasBack = true;
                }
            }
        }

        // 4. Gemini AI fallback if front page not found via AZAPI
        if (!$hasFront && $geminiKey) {
            foreach ($preprocessed as $page) {
                $aiData = self::extractMrzWithAi($page['buffer'], $page['mimetype'] ?? 'image/jpeg');
                if ($aiData && (!empty($aiData['passportNumber']) || (!empty($aiData['mrzLine1']) && !empty($aiData['mrzLine2'])) || (!empty($aiData['surname']) || !empty($aiData['givenNames'])))) {
                    $candidateMrz = (!empty($aiData['mrzLine1']) && !empty($aiData['mrzLine2'])) ? [$aiData['mrzLine1'], $aiData['mrzLine2']] : null;
                    $parsedAi = PrintedFieldsReader::parsePrintedPassportPage($aiData['rawLines'] ?? [], $aiData, $candidateMrz);
                    $frontData = array_merge(self::getEmptyRawShape(), $parsedAi['fields'], [
                        'mrz'           => $parsedAi['mrz'] ?: $candidateMrz,
                        'lowConfidence' => $parsedAi['lowConfidence'] ?? [],
                        'fieldReasons'  => $parsedAi['fieldReasons'] ?? [],
                    ]);
                    $hasFront = true;
                    $frontCandidatePage = $page;
                    break;
                }
            }
        }

        // 5. Augment with Gemini AI if MRZ or surname or placeOfBirth is needed
        if ($frontCandidatePage && $geminiKey && (empty($frontData['mrz']) || empty($frontData['surname']) || empty($frontData['placeOfBirth']) || strlen($frontData['placeOfBirth']) < 15)) {
            $aiData = self::extractMrzWithAi($frontCandidatePage['buffer'], $frontCandidatePage['mimetype'] ?? 'image/jpeg');
            if ($aiData) {
                if (!$frontData) {
                    $frontData = self::getEmptyRawShape();
                    $hasFront = true;
                }

                $candidateMrz = (!empty($aiData['mrzLine1']) && !empty($aiData['mrzLine2'])) ? [$aiData['mrzLine1'], $aiData['mrzLine2']] : ($frontData['mrz'] ?? null);
                $cleanAi = array_merge($frontData, $aiData, ['id_name' => null, 'name' => null]);
                $parsedAi = PrintedFieldsReader::parsePrintedPassportPage($aiData['rawLines'] ?? [], $cleanAi, $candidateMrz);

                if (!empty($parsedAi['mrz'])) {
                    $frontData['mrz'] = $parsedAi['mrz'];
                }
                if (!empty($parsedAi['fields']['givenNames'])) $frontData['givenNames'] = $parsedAi['fields']['givenNames'];
                if (isset($parsedAi['fields']['surname'])) $frontData['surname'] = $parsedAi['fields']['surname'];
                if (!empty($parsedAi['fields']['placeOfBirth'])) {
                    $frontData['placeOfBirth'] = $parsedAi['fields']['placeOfBirth'];
                }
                if (!empty($parsedAi['fields']['placeOfIssue'])) {
                    $frontData['placeOfIssue'] = $parsedAi['fields']['placeOfIssue'];
                }

                $frontData['lowConfidence'] = array_values(array_unique(array_merge($frontData['lowConfidence'] ?? [], $parsedAi['lowConfidence'] ?? [])));
                $frontData['fieldReasons'] = array_merge($frontData['fieldReasons'] ?? [], $parsedAi['fieldReasons'] ?? []);
            }
        }

        if (!$hasFront || !$frontData) {
            $err = new Exception('No passport photo page was found in this file.', 422);
            throw $err;
        }

        // 6. Merge front and back
        $merged = $backData ? Normalizer::mergeSides($frontData, $backData) : Normalizer::normalize($frontData);

        // Preview image data URL
        if ($frontCandidatePage && !str_contains($frontCandidatePage['mimetype'] ?? '', 'pdf')) {
            $mime = $frontCandidatePage['mimetype'] ?? 'image/jpeg';
            $merged['previewImage'] = "data:{$mime};base64," . base64_encode($frontCandidatePage['buffer']);
        }

        if (!$hasBack && (!empty($merged['address']) || !empty($merged['fatherName']) || !empty($merged['motherName']) || !empty($merged['spouseName']) || !empty($merged['fileNumber']))) {
            $hasBack = true;
        }

        $merged['pagesFound'] = [
            'front' => $hasFront,
            'back'  => $hasBack,
        ];

        return $merged;
    }
}
