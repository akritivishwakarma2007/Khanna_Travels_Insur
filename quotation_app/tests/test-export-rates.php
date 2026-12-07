<?php
/**
 * quotation_app/tests/test-export-rates.php
 * Automated CLI verification script:
 * Exports a plan's rate matrices to PDF (Dompdf) and XLSX (PhpSpreadsheet),
 * writes real output files to temp storage, re-opens both files to verify
 * structure/content/security, and validates portrait vs landscape thresholds.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

$totalTests = 0;
$passedTests = 0;
$failedTests = 0;

function assertTest(string $description, bool $condition): void {
    global $totalTests, $passedTests, $failedTests;
    $totalTests++;
    if ($condition) {
        $passedTests++;
        echo "✅ PASS: {$description}\n";
    } else {
        $failedTests++;
        echo "❌ FAIL: {$description}\n";
    }
}

/**
 * Extracts readable ASCII text segments across raw/FlateDecode streams in a PDF buffer.
 */
function extractPdfReadableText(string $pdfBinary): string {
    $collected = str_replace("\x00", '', $pdfBinary);
    if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdfBinary, $matches)) {
        foreach ($matches[1] as $rawStream) {
            $inflated = @gzuncompress($rawStream);
            if ($inflated !== false) {
                $collected .= "\n" . str_replace("\x00", '', $inflated);
            }
        }
    }
    return $collected;
}

echo "========================================\n";
echo "RATES PDF & XLSX EXPORT CLI TEST SUITE\n";
echo "========================================\n\n";

$company = [
    'id'           => 1,
    'company_name' => 'Tata AIG General',
];

$plan = [
    'id'           => 10,
    'company_id'   => 1,
    'plan_name'    => 'Travel Guard <Plus>',
    'product_line' => 'International Leisure',
];

$profile = [
    'contactNumber' => '+91-98111-22233',
    'email'         => 'care@khannatravels.com',
    'address'       => 'Connaught Place, New Delhi',
];

// Build 2 sections (USD 50,000 Excluding + USD 100,000 Including) x 5 age bands x 9 day slabs
// (> 7 day-slab columns => triggers landscape orientation)
$ageBands = [
    [0, 40], [41, 60], [61, 70], [71, 80], [81, 85],
];
$nineDaySlabs = [
    [1, 4], [5, 7], [8, 10], [11, 15], [16, 21], [22, 28], [29, 35], [36, 45], [46, 60],
];

$wideRates = [];
$basePrem = 500;
foreach ([50000 => 'Excluding', 100000 => 'Including'] as $cov => $reg) {
    foreach ($ageBands as $aIdx => [$aFrom, $aTo]) {
        foreach ($nineDaySlabs as $dIdx => [$dFrom, $dTo]) {
            $wideRates[] = [
                'coverage'  => $cov,
                'region'    => $reg,
                'age_from'  => $aFrom,
                'age_to'    => $aTo,
                'days_from' => $dFrom,
                'days_to'   => $dTo,
                'premium'   => $basePrem + ($cov === 100000 ? 300 : 0) + ($aIdx * 120) + ($dIdx * 65),
                'currency'  => 'INR',
            ];
        }
    }
}

// Add one suspicious formula-prefixed region row in a copy to confirm XLSX neutralization
$injectionRates = $wideRates;
$injectionRates[] = [
    'coverage'  => 50000,
    'region'    => '=CMD("calc")',
    'age_from'  => 0,
    'age_to'    => 40,
    'days_from' => 61,
    'days_to'   => 90,
    'premium'   => 3150,
    'currency'  => 'INR',
];

// Portrait dataset (only 4 day slabs <= 7)
$narrowRates = array_values(array_filter($wideRates, fn($r) => (int)$r['days_to'] <= 15));

// 1. Filename sanitization & IST date
$pdfFilename = RateExportService::buildFilename($company['company_name'], $plan['plan_name'], 'pdf');
$xlsxFilename = RateExportService::buildFilename($company['company_name'], $plan['plan_name'], 'xlsx');
$istDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

assertTest("Sanitised PDF filename matches company-plan-YYYY-MM-DD.pdf ({$pdfFilename})", $pdfFilename === "tata-aig-general-travel-guard-plus-{$istDate}.pdf");
assertTest("Sanitised XLSX filename matches company-plan-YYYY-MM-DD.xlsx ({$xlsxFilename})", $xlsxFilename === "tata-aig-general-travel-guard-plus-{$istDate}.xlsx");

$tmpFiles = [];

try {
    // 2. Generate & Re-open XLSX
    $xlsxBinary = RateExportService::generateXlsx($company, $plan, $injectionRates);
    $xlsxPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kt_export_test_' . uniqid() . '.xlsx';
    file_put_contents($xlsxPath, $xlsxBinary);
    $tmpFiles[] = $xlsxPath;

    assertTest("XLSX file created and non-empty (" . strlen($xlsxBinary) . " bytes)", file_exists($xlsxPath) && filesize($xlsxPath) > 1000);

    $reader = IOFactory::createReader('Xlsx');
    $loadedBook = $reader->load($xlsxPath);
    $sheet = $loadedBook->getActiveSheet();

    $headerCols = [];
    for ($c = 1; $c <= 8; $c++) {
        $headerCols[] = $sheet->getCell([$c, 1])->getValue();
    }
    assertTest("XLSX header columns match import template order", $headerCols === ['coverage', 'region', 'ageFrom', 'ageTo', 'daysFrom', 'daysTo', 'premium', 'currency']);
    assertTest("XLSX total rows match exported records (" . count($injectionRates) . " data rows)", $sheet->getHighestDataRow() === count($injectionRates) + 1);

    $hasFormula = false;
    $highestRow = $sheet->getHighestDataRow();
    for ($r = 2; $r <= $highestRow; $r++) {
        for ($c = 1; $c <= 8; $c++) {
            $cell = $sheet->getCell([$c, $r]);
            if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                $hasFormula = true;
            }
            $valStr = (string)$cell->getValue();
            if ($valStr !== '' && str_starts_with($valStr, '=')) {
                $hasFormula = true;
            }
        }
    }
    assertTest("XLSX writes strings/numbers only with zero formula cells", !$hasFormula);
    assertTest("XLSX numeric cells keep numeric types (coverage & premium)", $sheet->getCell([1, 2])->getDataType() === DataType::TYPE_NUMERIC && (int)$sheet->getCell([1, 2])->getValue() === 50000);
    $loadedBook->disconnectWorksheets();

    // 3. Generate & Inspect Landscape PDF (> 7 day slabs)
    $pdfRes = RateExportService::generatePdf($company, $plan, $wideRates, $profile, []);
    $pdfBinary = $pdfRes['binary'];
    $pdfPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kt_export_test_' . uniqid() . '.pdf';
    file_put_contents($pdfPath, $pdfBinary);
    $tmpFiles[] = $pdfPath;

    assertTest("Landscape PDF selects landscape orientation when > 7 day-slab columns", $pdfRes['orientation'] === 'landscape');
    assertTest("PDF file opens with valid %PDF- header and %%EOF trailer (" . strlen($pdfBinary) . " bytes)", str_starts_with($pdfBinary, '%PDF-') && str_contains(substr($pdfBinary, -64), '%%EOF'));
    assertTest("quotation_app/storage/dompdf directory created for fontDir/tempDir", is_dir(dirname(__DIR__) . '/storage/dompdf'));

    $pdfStreamText = extractPdfReadableText($pdfBinary);
    assertTest("PDF contains header 'Khanna Travels'", str_contains($pdfStreamText, 'Khanna Travels'));
    assertTest("PDF contains company name and product line", str_contains($pdfStreamText, 'Tata AIG General') && str_contains($pdfStreamText, 'International Leisure'));
    assertTest("PDF contains agency profile contact details when supplied", str_contains($pdfStreamText, 'care@khannatravels.com'));
    assertTest("PDF uses 'Rs.' currency label rather than broken rupee symbol", str_contains($pdfStreamText, 'Rs.') && !str_contains($pdfStreamText, "\u{20B9}"));
    assertTest("PDF renders footer 'Generated ... IST' and 'Page x of y'", str_contains($pdfStreamText, 'Generated ') && str_contains($pdfStreamText, 'IST') && (bool)preg_match('/Page\s+1\s+of\s+\d+/', $pdfStreamText));

    // 4. Portrait PDF check (<= 7 day slabs, null profile skipped cleanly)
    $portraitRes = RateExportService::generatePdf($company, $plan, $narrowRates, null, []);
    $portraitText = extractPdfReadableText($portraitRes['binary']);
    assertTest("Portrait PDF selects portrait orientation when <= 7 day-slab columns", $portraitRes['orientation'] === 'portrait');
    assertTest("PDF omits profile details gracefully when agency_profile is null", !str_contains($portraitText, 'care@khannatravels.com') && str_contains($portraitText, 'Khanna Travels'));

    // 5. Larger plan benchmark check (2,400 rates: 6 coverages x 2 regions x 10 age bands x 20 day slabs)
    $largeRates = [];
    for ($c = 1; $c <= 6; $c++) {
        foreach (['Excluding', 'Including'] as $reg) {
            for ($a = 0; $a < 10; $a++) {
                for ($d = 0; $d < 20; $d++) {
                    $largeRates[] = [
                        'coverage'  => $c * 50000,
                        'region'    => $reg,
                        'age_from'  => $a * 8,
                        'age_to'    => ($a * 8) + 7,
                        'days_from' => ($d * 5) + 1,
                        'days_to'   => ($d * 5) + 5,
                        'premium'   => 500 + ($c * 100) + ($a * 50) + ($d * 20),
                        'currency'  => 'INR',
                    ];
                }
            }
        }
    }

    $t0 = microtime(true);
    $largeXlsx = RateExportService::generateXlsx($company, $plan, $largeRates);
    $largePdf = RateExportService::generatePdf($company, $plan, $largeRates, null, []);
    $elapsed = microtime(true) - $t0;
    $peakMb = memory_get_peak_usage(true) / (1024 * 1024);

    assertTest("Large plan (2,400 rates) XLSX + PDF completed well within 90s ({$elapsed}s) & 512MB ({$peakMb}MB peak)", $elapsed < 90.0 && $peakMb < 512.0 && str_starts_with($largePdf['binary'], '%PDF-') && strlen($largeXlsx) > 5000);
} finally {
    foreach ($tmpFiles as $f) {
        if (file_exists($f)) {
            @unlink($f);
        }
    }
}

echo "\n========================================\n";
echo "Tests Completed: {$passedTests} passed, {$failedTests} failed (Total: {$totalTests})\n";
echo "========================================\n";

exit($failedTests > 0 ? 1 : 0);
