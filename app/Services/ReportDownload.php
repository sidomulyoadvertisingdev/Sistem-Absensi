<?php

namespace App\Services;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportDownload
{
    public function make(string $format, string $filename, string $title, string $scope, array $tables): StreamedResponse
    {
        $printedAt = now()->format('d-m-Y H:i');

        return response()->streamDownload(function () use ($format, $title, $scope, $tables, $printedAt) {
            if ($format === 'xlsx') {
                $this->workbook($title, $scope, $tables, $printedAt);
                return;
            }

            $pdf = new ReportPdf($title, $scope, $printedAt);
            foreach ($tables as $section => $table) {
                $pdf->table($section, $table);
            }
            echo $pdf->Output('S');
        }, $filename.'.'.$format, [
            'Content-Type' => $format === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function workbook(string $title, string $scope, array $tables, string $printedAt): void
    {
        $file = tempnam(sys_get_temp_dir(), 'absensi-report-');
        if ($file === false) {
            throw new RuntimeException('Gagal menyiapkan file Excel.');
        }

        $options = new Options();
        $writer = new Writer($options);
        $titleStyle = (new Style())->setFontBold()->setFontSize(16)
            ->setFontColor('FFFFFF')->setBackgroundColor('1C3546');
        $metaStyle = (new Style())->setFontColor('285567')->setBackgroundColor('E7F3F3')->setShouldWrapText();
        $headerStyle = (new Style())->setFontBold()->setFontColor('FFFFFF')
            ->setBackgroundColor('0D766E')->setShouldWrapText();
        $body = (new Style())->setFontColor('132535')->setBackgroundColor('FFFFFF')
            ->setShouldWrapText()->setCellVerticalAlignment(CellVerticalAlignment::TOP);
        $bodyStyles = [$body, (clone $body)->setBackgroundColor('F3F7FA')];
        $currencyStyles = array_map(fn (Style $style) => (clone $style)->setFormat('"Rp "#,##0'), $bodyStyles);

        try {
            $writer->openToFile($file);
            try {
                foreach ($tables as $section => $table) {
                    $sheet = $writer->getCurrentSheet()->getWrittenRowCount() === 0
                        ? $writer->getCurrentSheet()
                        : $writer->addNewSheetAndMakeItCurrent();
                    $headings = array_keys($table['columns']);
                    $widths = array_values($table['columns']);
                    $lastColumn = count($headings) - 1;
                    $currencyIndex = array_search($table['currency'] ?? '', $headings, true);

                    $sheet->setName($section);
                    foreach ($widths as $index => $width) {
                        $sheet->setColumnWidth($width, $index + 1);
                    }
                    for ($row = 1; $row <= 3; $row++) {
                        $options->mergeCells(0, $row, $lastColumn, $row, $sheet->getIndex());
                    }

                    $sectionTitle = count($tables) === 1 ? $title : $title.' | '.$section;
                    $note = 'Dicetak '.$printedAt;
                    if (isset($table['note'])) {
                        $note = $table['note'].' | '.$note;
                    }
                    $writer->addRow((new Row([new StringCell($sectionTitle, null)], $titleStyle))->setHeight(29));
                    $scopeLines = max(1, ceil(mb_strwidth($scope) / (array_sum($widths) - 8)));
                    $writer->addRow((new Row([new StringCell($scope, null)], $metaStyle))->setHeight($scopeLines * 16 + 5));
                    $writer->addRow((new Row([new StringCell($note, null)], $metaStyle))->setHeight(21));
                    $writer->addRow(Row::fromValues($headings, $headerStyle)->setHeight(28));

                    $rowNumber = 4;
                    foreach ($table['rows'] as $row) {
                        $shade = $rowNumber % 2;
                        $cells = [];
                        $lineCount = 1;
                        foreach ($row as $index => $value) {
                            // Simpan nilai teks apa adanya, termasuk teks yang diawali tanda sama dengan.
                            if (is_string($value)) {
                                $value = mb_substr($value, 0, 32767);
                                $cells[] = new StringCell($value, null);
                                $lines = preg_split('/\R/u', $value);
                                $estimated = array_sum(array_map(fn ($line) => max(1, ceil(mb_strwidth($line) / ($widths[$index] - 2))), $lines));
                                $lineCount = max($lineCount, $estimated);
                            } else {
                                $cells[] = Cell::fromValue($value, $index === $currencyIndex ? $currencyStyles[$shade] : null);
                            }
                        }
                        $writer->addRow((new Row($cells, $bodyStyles[$shade]))->setHeight(min(409, $lineCount * 15 + 5)));
                        $rowNumber++;
                    }

                    if ($rowNumber === 4) {
                        $options->mergeCells(0, 5, $lastColumn, 5, $sheet->getIndex());
                        $writer->addRow(new Row([new StringCell('Tidak ada catatan untuk periode ini.', null)], $body));
                    }
                    $sheet->setAutoFilter(new AutoFilter(0, 4, $lastColumn, $rowNumber));
                }
            } finally {
                $writer->close();
            }
            readfile($file);
        } finally {
            unlink($file);
        }
    }
}
