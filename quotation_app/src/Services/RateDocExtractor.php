<?php
/**
 * quotation_app/src/Services/RateDocExtractor.php
 * Rate Document Extraction Service using Gemini Multimodal AI.
 * Exact parity with server/services/rateDocExtractor.js.
 */

declare(strict_types=1);

namespace Services;

use Exception;

class RateDocExtractor {
    public const STANDARD_COVERAGES = [50000, 75000, 100000, 150000, 200000, 250000, 300000, 500000, 600000, 750000, 1000000];

    public static function extract(
        string $buffer,
        string $mimeType = '',
        string $originalName = 'rates_document.pdf',
        array $existingCoverages = self::STANDARD_COVERAGES
    ): array {
        $apiKey = $GLOBALS['config']['ocr']['gemini_api_key']
            ?? $GLOBALS['config']['api_keys']['gemini_api_key']
            ?? '';
        if (!$apiKey) {
            throw new Exception('GEMINI_API_KEY is not configured in config.php');
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $normalizedMime = strtolower($mimeType);

        $promptInstruction = "You are an expert insurance rate table extraction AI.
Analyze the provided document (which may be an insurance rate chart, brochure, policy schedule, or rate sheet).

Your mission is to extract EVERY rate table and category with 100% precision:
1. \"planName\": The name of the insurance plan if indicated (e.g. \"Travel Elite\", \"Global Travel Shield\", etc.), or null if not explicitly named.
2. \"groups\": An array of rate table groups. Documents often contain multiple tables for different Sum Insured values and/or Regions.
For each rate table group, extract:
- \"sumInsured\": Numeric integer amount of coverage (e.g. 50000, 100000, 250000, 500000).
- \"coverage\": Region string, either \"Excluding\" or \"Including\" (referring to USA & Canada).
- \"daysSlabs\": Array of day duration slabs with \"from\" (int), \"to\" (int), and \"label\" (string, e.g. \"1–4\", \"5–10\").
- \"ageBands\": Array of age bands with \"from\" (int), \"to\" (int), and \"label\" (string, e.g. \"0–40\", \"41–60\").
- \"matrix\": 2D array of premium values: matrix[daysIndex][ageBandIndex].

Only return valid JSON without markdown wrapping.";

        // Prepare multimodal contents
        $contents = [];
        $isTextLike = in_array($ext, ['csv', 'txt', 'tsv'], true) || str_contains($normalizedMime, 'text');

        if ($isTextLike) {
            $contents[] = [
                'parts' => [
                    ['text' => $promptInstruction . "\n\n=== DOCUMENT CONTENT ===\n" . $buffer]
                ]
            ];
        } else {
            // PDF or image
            $sendMime = str_contains($normalizedMime, 'pdf') || $ext === 'pdf' ? 'application/pdf' : ($normalizedMime ?: 'image/jpeg');
            $contents[] = [
                'parts' => [
                    ['text' => $promptInstruction],
                    ['inlineData' => ['mimeType' => $sendMime, 'data' => base64_encode($buffer)]]
                ]
            ];
        }

        $candidateModels = ['gemini-3.5-flash-lite', 'gemini-3.8-flash', 'gemini-flash-latest'];
        $rawJsonText = null;

        foreach ($candidateModels as $model) {
            $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}");
            $payload = [
                'contents'         => $contents,
                'generationConfig' => ['responseMimeType' => 'application/json']
            ];

            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);

            $res = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && is_string($res)) {
                $resData = json_decode($res, true);
                $rawJsonText = $resData['candidates'][0]['content']['parts'][0]['text'] ?? null;
                if ($rawJsonText) {
                    break;
                }
            }
        }

        if (!$rawJsonText) {
            throw new Exception('Gemini AI returned empty content for the document.');
        }

        $extractedData = json_decode($rawJsonText, true);
        if (!is_array($extractedData)) {
            throw new Exception('Failed to parse Gemini AI response as JSON.');
        }

        $rawGroups = $extractedData['groups'] ?? [];
        $planName = $extractedData['planName'] ?? null;

        if (empty($rawGroups)) {
            throw new Exception('No insurance rate tables could be detected in the uploaded document.');
        }

        // Post-process and normalize groups
        $normalizedGroups = [];
        $totalRatesCount = 0;
        $knownCoverages = array_flip($existingCoverages);

        foreach ($rawGroups as $idx => $g) {
            $sumInsured = (int)($g['sumInsured'] ?? 50000);
            if ($sumInsured <= 0) $sumInsured = 50000;

            $coverage = (!empty($g['coverage']) && str_contains(strtolower((string)$g['coverage']), 'incl')) ? 'Including' : 'Excluding';
            $coverageLabel = $coverage === 'Including' ? 'Incl USA/Canada' : 'Excl USA/Canada';

            // Days slabs
            $daysSlabs = [];
            foreach ($g['daysSlabs'] ?? [] as $s) {
                $f = (int)($s['from'] ?? 1);
                $t = (int)($s['to'] ?? $f);
                if ($f > $t) { $temp = $f; $f = $t; $t = $temp; }
                $label = $s['label'] ?? ($t >= 9999 ? "{$f}+" : ($f === $t ? "{$f}" : "{$f}–{$t}"));
                $daysSlabs[] = ['from' => $f, 'to' => $t, 'min' => $f, 'max' => $t, 'label' => $label];
            }

            // Age bands
            $ageBands = [];
            foreach ($g['ageBands'] ?? [] as $a) {
                $f = (int)($a['from'] ?? 0);
                $t = (int)($a['to'] ?? $f);
                if ($f > $t) { $temp = $f; $f = $t; $t = $temp; }
                $label = $a['label'] ?? ($t >= 120 ? "{$f}+" : ($f === $t ? "{$f}" : "{$f}–{$t}"));
                $ageBands[] = ['from' => $f, 'to' => $t, 'min' => $f, 'max' => $t, 'label' => $label];
            }

            // Matrix
            $matrix = [];
            $matrixData = [];
            $ratesList = [];
            $rawMatrix = $g['matrix'] ?? [];

            for ($r = 0; $r < count($daysSlabs); $r++) {
                $row = [];
                $slab = $daysSlabs[$r];
                $rawRow = $rawMatrix[$r] ?? [];

                for ($c = 0; $c < count($ageBands); $c++) {
                    $band = $ageBands[$c];
                    $rawVal = $rawRow[$c] ?? null;

                    $numVal = null;
                    if ($rawVal !== null && $rawVal !== '' && is_numeric($rawVal)) {
                        $numVal = (int)round((float)$rawVal);
                        if ($numVal > 0) {
                            $matrixData["{$r}_{$c}"] = $numVal;
                            $ratesList[] = [
                                'daysFrom' => $slab['from'],
                                'daysTo'   => $slab['to'],
                                'ageFrom'  => $band['from'],
                                'ageTo'    => $band['to'],
                                'premium'  => $numVal,
                                'currency' => 'INR',
                            ];
                            $totalRatesCount++;
                        } else {
                            $numVal = null;
                        }
                    }
                    $row[] = $numVal;
                }
                $matrix[] = $row;
            }

            $normalizedGroups[] = [
                'id'            => "{$sumInsured}_{$coverage}_{$idx}",
                'sumInsured'    => $sumInsured,
                'coverage'      => $coverage,
                'coverageLabel' => $coverageLabel,
                'daysSlabs'     => $daysSlabs,
                'ageBands'      => $ageBands,
                'matrix'        => $matrix,
                'matrixData'    => (object)$matrixData,
                'rates'         => $ratesList,
                'ratesCount'    => count($ratesList),
            ];
        }

        return [
            'success'         => true,
            'planName'        => $planName,
            'groups'          => $normalizedGroups,
            'totalRatesCount' => $totalRatesCount,
            'groupsCount'     => count($normalizedGroups),
        ];
    }
}
