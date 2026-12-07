<?php
/**
 * quotation_app/src/Services/RateExportService.php
 * Builds Excel (.xlsx via PhpSpreadsheet) and matrix PDF (via Dompdf) exports
 * for insurance plan rates, enforcing strict escaping, formula neutralization,
 * security hardening, and memory/time limits.
 */

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class RateExportService {
    public const MAX_PDF_CELLS = 12000;
    public const MAX_DAYS_COLS_PER_TABLE = 14;

    /**
     * Ensures export runs have sufficient memory/execution headroom within host caps.
     */
    public static function prepareRuntimeLimits(): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit(90);
        }
        $currentBytes = self::parseMemoryBytes((string)ini_get('memory_limit'));
        $targetBytes = 512 * 1024 * 1024;
        if ($currentBytes > 0 && $currentBytes < $targetBytes) {
            @ini_set('memory_limit', '512M');
        }
    }

    private static function parseMemoryBytes(string $val): int {
        $val = trim($val);
        if ($val === '' || $val === '-1') return -1;
        $unit = strtolower(substr($val, -1));
        $num = (int)$val;
        return match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };
    }

    public static function esc(mixed $value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Generates a clean, filesystem/HTTP-safe filename: company-plan-YYYY-MM-DD.ext
     */
    public static function buildFilename(string $companyName, string $planName, string $ext): string {
        $slug = static function (string $text, string $fallback): string {
            $clean = preg_replace('/[^a-zA-Z0-9]+/', '-', strtolower(trim($text)));
            $clean = trim((string)$clean, '-');
            if ($clean === '') {
                return $fallback;
            }
            return substr($clean, 0, 60);
        };

        $istDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $safeExt = preg_replace('/[^a-zA-Z0-9]/', '', strtolower($ext)) ?: 'bin';

        return $slug($companyName, 'company') . '-' . $slug($planName, 'plan') . '-' . $istDate . '.' . $safeExt;
    }

    /**
     * Fetches agency contact details if the `agency_profile` table exists.
     */
    public static function fetchAgencyProfile(?PDO $pdo): ?array {
        if (!$pdo) {
            return null;
        }
        try {
            $check = $pdo->query("SHOW TABLES LIKE 'agency_profile'");
            if (!$check || !$check->fetch()) {
                return null;
            }
            $stmt = $pdo->query("SELECT contact_number, email, address FROM agency_profile WHERE id = 1 LIMIT 1");
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            if (!$row) {
                return null;
            }
            $contact = trim((string)($row['contact_number'] ?? ''));
            $email = trim((string)($row['email'] ?? ''));
            $address = trim((string)($row['address'] ?? ''));
            if ($contact === '' && $email === '' && $address === '') {
                return null;
            }
            return [
                'contactNumber' => $contact,
                'email'         => $email,
                'address'       => $address,
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Strips leading formula trigger characters before writing string cells.
     */
    private static function safeCellString(string $val): string {
        $clean = str_replace(["\r", "\n", "\0"], ' ', trim($val));
        while ($clean !== '' && in_array($clean[0], ['=', '+', '-', '@', "\t"], true)) {
            $clean = ltrim(substr($clean, 1));
        }
        return $clean;
    }

    /**
     * Builds an Excel (.xlsx) binary matching the import template columns cleanly.
     */
    public static function generateXlsx(array $company, array $plan, array $rates): string {
        if (!class_exists(Spreadsheet::class)) {
            throw new RuntimeException('PhpSpreadsheet is not installed. Run composer install in quotation_app.');
        }

        self::prepareRuntimeLimits();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheetTitle = preg_replace('/[:\\\\\/?*\\[\\]]+/', '-', trim((string)($plan['plan_name'] ?? 'Rates')));
        $sheet->setTitle(substr($sheetTitle ?: 'Rates', 0, 31));

        $headers = ['coverage', 'region', 'ageFrom', 'ageTo', 'daysFrom', 'daysTo', 'premium', 'currency'];
        foreach ($headers as $idx => $heading) {
            $sheet->setCellValueExplicit([$idx + 1, 1], $heading, DataType::TYPE_STRING);
        }

        $sheet->getStyle('A1:H1')->applyFromArray([
            'font' => [
                'bold'  => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size'  => 11,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '17325F'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->freezePane('A2');

        $widths = [
            'A' => 14,
            'B' => 18,
            'C' => 12,
            'D' => 12,
            'E' => 12,
            'F' => 12,
            'G' => 14,
            'H' => 12,
        ];
        foreach ($widths as $colLetter => $width) {
            $sheet->getColumnDimension($colLetter)->setWidth($width);
        }

        $rowNum = 2;
        foreach ($rates as $r) {
            $coverage = (int)($r['coverage'] ?? 0);
            $region = self::safeCellString((string)($r['region'] ?? ''));
            $ageFrom = (int)($r['age_from'] ?? ($r['ageFrom'] ?? 0));
            $ageTo = (int)($r['age_to'] ?? ($r['ageTo'] ?? 0));
            $daysFrom = (int)($r['days_from'] ?? ($r['daysFrom'] ?? 0));
            $daysTo = (int)($r['days_to'] ?? ($r['daysTo'] ?? 0));
            $premRaw = (float)($r['premium'] ?? 0);
            $premium = ($premRaw == (int)$premRaw) ? (int)$premRaw : $premRaw;
            $currency = self::safeCellString((string)($r['currency'] ?? 'INR')) ?: 'INR';

            $sheet->setCellValueExplicit([1, $rowNum], $coverage, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([2, $rowNum], $region, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $rowNum], $ageFrom, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([4, $rowNum], $ageTo, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([5, $rowNum], $daysFrom, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([6, $rowNum], $daysTo, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([7, $rowNum], $premium, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([8, $rowNum], $currency, DataType::TYPE_STRING);
            $rowNum++;
        }

        $stream = fopen('php://temp', 'r+b');
        if (!$stream) {
            throw new RuntimeException('Failed to open temporary stream for Excel export.');
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($stream);
        rewind($stream);
        $binary = (string)stream_get_contents($stream);
        fclose($stream);

        $spreadsheet->disconnectWorksheets();
        unset($writer, $spreadsheet);

        return $binary;
    }

    /**
     * Groups flat rate rows into ordered coverage+region matrix sections.
     */
    public static function groupRatesIntoMatrices(array $rates): array {
        $sections = [];
        $maxDayCols = 0;

        foreach ($rates as $r) {
            $cov = (int)($r['coverage'] ?? 0);
            $regionRaw = trim((string)($r['region'] ?? ''));
            $sectionKey = $cov . '|' . strtolower($regionRaw);

            if (!isset($sections[$sectionKey])) {
                $sections[$sectionKey] = [
                    'coverage' => $cov,
                    'region'   => $regionRaw ?: 'Standard',
                    'ageBands' => [],
                    'daySlabs' => [],
                    'cells'    => [],
                ];
            }

            $aFrom = (int)($r['age_from'] ?? ($r['ageFrom'] ?? 0));
            $aTo = (int)($r['age_to'] ?? ($r['ageTo'] ?? 0));
            $dFrom = (int)($r['days_from'] ?? ($r['daysFrom'] ?? 0));
            $dTo = (int)($r['days_to'] ?? ($r['daysTo'] ?? 0));
            $prem = (float)($r['premium'] ?? 0);
            $curr = trim((string)($r['currency'] ?? 'INR')) ?: 'INR';

            $ageKey = "{$aFrom}-{$aTo}";
            $dayKey = "{$dFrom}-{$dTo}";

            $sections[$sectionKey]['ageBands'][$ageKey] = ['from' => $aFrom, 'to' => $aTo, 'key' => $ageKey];
            $sections[$sectionKey]['daySlabs'][$dayKey] = ['from' => $dFrom, 'to' => $dTo, 'key' => $dayKey];
            $sections[$sectionKey]['cells'][$ageKey][$dayKey] = [
                'premium'  => $prem,
                'currency' => $curr,
            ];
        }

        uasort($sections, static function (array $a, array $b): int {
            if ($a['coverage'] !== $b['coverage']) {
                return $a['coverage'] <=> $b['coverage'];
            }
            return strcasecmp($a['region'], $b['region']);
        });

        foreach ($sections as &$sec) {
            $ages = array_values($sec['ageBands']);
            usort($ages, static function (array $x, array $y): int {
                return ($x['from'] !== $y['from']) ? ($x['from'] <=> $y['from']) : ($x['to'] <=> $y['to']);
            });
            $sec['ageBands'] = $ages;

            $days = array_values($sec['daySlabs']);
            usort($days, static function (array $x, array $y): int {
                return ($x['from'] !== $y['from']) ? ($x['from'] <=> $y['from']) : ($x['to'] <=> $y['to']);
            });
            $sec['daySlabs'] = $days;

            if (count($days) > $maxDayCols) {
                $maxDayCols = count($days);
            }
        }
        unset($sec);

        return [
            'sections'   => array_values($sections),
            'maxDayCols' => $maxDayCols,
        ];
    }

    private static function formatCellAmount(float $prem, string $currency): string {
        $isWhole = abs($prem - round($prem)) < 0.0001;
        $formatted = number_format($prem, $isWhole ? 0 : 2);
        $currUpper = strtoupper(trim($currency));
        if ($currUpper === '' || $currUpper === 'INR') {
            return 'Rs. ' . $formatted;
        }
        return self::esc($currUpper) . ' ' . $formatted;
    }

    /**
     * Generates an A4 matrix PDF via Dompdf using streamed HTML construction.
     *
     * @return array{binary: string, orientation: string, truncated: bool, sections: int}
     */
    public static function generatePdf(
        array $company,
        array $plan,
        array $rates,
        ?array $profile = null,
        array $filters = []
    ): array {
        if (!class_exists(Dompdf::class)) {
            throw new RuntimeException('Dompdf library is not installed. Run composer install in quotation_app.');
        }

        self::prepareRuntimeLimits();

        $grouped = self::groupRatesIntoMatrices($rates);
        $sections = $grouped['sections'];
        $maxDayCols = $grouped['maxDayCols'];
        $orientation = ($maxDayCols > 7) ? 'landscape' : 'portrait';
        $totalRateCount = count($rates);

        // Stream HTML build into php://temp to avoid large string reallocations
        $htmlStream = fopen('php://temp', 'r+b');
        if (!$htmlStream) {
            throw new RuntimeException('Failed to open temporary HTML stream for PDF generation.');
        }

        $companyName = self::esc($company['company_name'] ?? ($company['companyName'] ?? ''));
        $planName = self::esc($plan['plan_name'] ?? ($plan['planName'] ?? ''));
        $productLine = self::esc($plan['product_line'] ?? ($plan['productLine'] ?? 'Standard'));

        $profileParts = [];
        if ($profile) {
            if (!empty($profile['contactNumber'])) {
                $profileParts[] = 'Tel: ' . self::esc($profile['contactNumber']);
            }
            if (!empty($profile['email'])) {
                $profileParts[] = 'Email: ' . self::esc($profile['email']);
            }
            if (!empty($profile['address'])) {
                $profileParts[] = self::esc($profile['address']);
            }
        }
        $profileLine = !empty($profileParts) ? implode(' | ', $profileParts) : '';

        $filterNotes = [];
        if (!empty($filters['coverage'])) {
            $filterNotes[] = 'Coverage: USD ' . number_format((int)$filters['coverage']);
        }
        if (!empty($filters['region'])) {
            $filterNotes[] = 'Region: ' . self::esc($filters['region']);
        }
        $filterBadge = !empty($filterNotes) ? implode(' &middot; ', $filterNotes) : 'All Coverages &amp; Regions';

        fwrite($htmlStream, '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            @page { margin: 26px 26px 40px 26px; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: 9px; color: #14233f; margin: 0; padding: 0; }
            .doc-header { border-bottom: 2px solid #17325f; padding-bottom: 8px; margin-bottom: 12px; }
            .brand-row { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
            .brand-title { font-size: 16px; font-weight: bold; color: #17325f; letter-spacing: 0.2px; }
            .brand-sub { font-size: 8.5px; color: #475569; text-align: right; }
            .profile-line { font-size: 8px; color: #475569; margin-bottom: 5px; }
            .meta-box { background: #f3f6fb; border: 1px solid #dbe3ee; border-radius: 4px; padding: 6px 8px; font-size: 8.5px; }
            .meta-label { color: #566883; font-weight: bold; }
            .meta-val { color: #14233f; font-weight: bold; margin-right: 14px; }
            table.matrix { width: 100%; border-collapse: collapse; margin-bottom: 14px; page-break-inside: auto; }
            table.matrix thead { display: table-header-group; }
            table.matrix tr { page-break-inside: avoid; page-break-after: auto; }
            tr.sec-banner th { background: #17325f; color: #ffffff; text-align: left; font-size: 9.5px; font-weight: bold; padding: 5px 7px; border: 1px solid #17325f; }
            tr.col-head th { background: #e8eef7; color: #17325f; font-size: 8px; font-weight: bold; padding: 4px 5px; border: 1px solid #cbd5e1; text-align: center; }
            tr.col-head th.age-col { text-align: left; width: 74px; }
            td.age-cell { background: #f8fafc; font-weight: bold; color: #17325f; font-size: 8px; padding: 4px 6px; border: 1px solid #cbd5e1; white-space: nowrap; }
            td.rate-cell { text-align: right; padding: 4px 5px; border: 1px solid #cbd5e1; font-size: 8px; white-space: nowrap; color: #0f172a; }
            td.rate-empty { text-align: center; color: #94a3b8; }
            tr.zebra td.rate-cell { background: #fbfcfe; }
            .truncated-note { padding: 8px 10px; background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; font-size: 8.5px; margin-top: 8px; }
        </style></head><body>');

        fwrite($htmlStream, '<div class="doc-header">');
        fwrite($htmlStream, '<table class="brand-row"><tr><td class="brand-title">Khanna Travels</td><td class="brand-sub">Rate Schedule Matrix</td></tr></table>');
        if ($profileLine !== '') {
            fwrite($htmlStream, '<div class="profile-line">' . $profileLine . '</div>');
        }
        fwrite($htmlStream, '<div class="meta-box">');
        fwrite($htmlStream, '<span class="meta-label">Company:</span> <span class="meta-val">' . $companyName . '</span>');
        fwrite($htmlStream, '<span class="meta-label">Plan:</span> <span class="meta-val">' . $planName . '</span>');
        fwrite($htmlStream, '<span class="meta-label">Product Line:</span> <span class="meta-val">' . $productLine . '</span>');
        fwrite($htmlStream, '<span class="meta-label">Filter:</span> <span class="meta-val">' . $filterBadge . ' (' . $totalRateCount . ' ' . ($totalRateCount === 1 ? 'rate' : 'rates') . ')</span>');
        fwrite($htmlStream, '</div></div>');

        $renderedCells = 0;
        $truncated = false;

        foreach ($sections as $sec) {
            if ($renderedCells >= self::MAX_PDF_CELLS) {
                $truncated = true;
                break;
            }

            $daySlabs = $sec['daySlabs'];
            $dayChunks = array_chunk($daySlabs, self::MAX_DAYS_COLS_PER_TABLE);
            $chunkCount = count($dayChunks);

            foreach ($dayChunks as $chunkIdx => $dayChunk) {
                if ($renderedCells >= self::MAX_PDF_CELLS) {
                    $truncated = true;
                    break;
                }

                $colSpan = count($dayChunk) + 1;
                $partLabel = $chunkCount > 1 ? ' (Columns ' . ($chunkIdx + 1) . ' of ' . $chunkCount . ')' : '';
                $secTitle = 'USD ' . number_format($sec['coverage']) . ' &middot; ' . self::esc($sec['region']) . self::esc($partLabel);

                fwrite($htmlStream, '<table class="matrix"><thead>');
                fwrite($htmlStream, '<tr class="sec-banner"><th colspan="' . $colSpan . '">' . $secTitle . '</th></tr>');
                fwrite($htmlStream, '<tr class="col-head"><th class="age-col">Age Band</th>');
                foreach ($dayChunk as $d) {
                    $dayLabel = ($d['from'] === $d['to']) ? ($d['from'] . ' d') : ($d['from'] . '&ndash;' . $d['to'] . ' d');
                    fwrite($htmlStream, '<th>' . $dayLabel . '</th>');
                }
                fwrite($htmlStream, '</tr></thead><tbody>');

                foreach ($sec['ageBands'] as $rowIdx => $a) {
                    if ($renderedCells >= self::MAX_PDF_CELLS) {
                        $truncated = true;
                        break;
                    }

                    $zebraClass = ($rowIdx % 2 === 1) ? ' class="zebra"' : '';
                    $ageLabel = $a['from'] . '&ndash;' . $a['to'] . ' yrs';
                    fwrite($htmlStream, '<tr' . $zebraClass . '><td class="age-cell">' . $ageLabel . '</td>');

                    foreach ($dayChunk as $d) {
                        $cell = $sec['cells'][$a['key']][$d['key']] ?? null;
                        if ($cell) {
                            $txt = self::formatCellAmount((float)$cell['premium'], (string)$cell['currency']);
                            fwrite($htmlStream, '<td class="rate-cell">' . $txt . '</td>');
                        } else {
                            fwrite($htmlStream, '<td class="rate-cell rate-empty">-</td>');
                        }
                        $renderedCells++;
                    }
                    fwrite($htmlStream, '</tr>');
                }

                fwrite($htmlStream, '</tbody></table>');
            }
        }

        if ($truncated) {
            fwrite(
                $htmlStream,
                '<div class="truncated-note">Notice: PDF preview capped at ' . number_format(self::MAX_PDF_CELLS)
                . ' matrix cells to stay within server limits. Export to Excel (.xlsx) for the complete rate sheet.</div>'
            );
        }

        fwrite($htmlStream, '</body></html>');

        rewind($htmlStream);
        $html = (string)stream_get_contents($htmlStream);
        fclose($htmlStream);
        unset($sections, $rates);

        $appDir = realpath(dirname(__DIR__, 2)) ?: dirname(__DIR__, 2);
        $dompdfDir = $appDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'dompdf';
        if (!is_dir($dompdfDir)) {
            @mkdir($dompdfDir, 0750, true);
        }

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('chroot', [$appDir]);
        $options->set('fontDir', $dompdfDir);
        $options->set('fontCache', $dompdfDir);
        $options->set('tempDir', $dompdfDir);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        unset($html);

        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $generatedIst = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A \I\S\T');
        $footerText = "Generated {$generatedIst} \u{00B7} Page {PAGE_NUM} of {PAGE_COUNT}";
        $canvas->page_text(26, $canvas->get_height() - 22, $footerText, $font, 8, [0.35, 0.41, 0.51]);

        $pdfBinary = (string)$dompdf->output();
        unset($dompdf, $canvas);

        return [
            'binary'      => $pdfBinary,
            'orientation' => $orientation,
            'truncated'   => $truncated,
            'sections'    => count($grouped['sections']),
        ];
    }
}
