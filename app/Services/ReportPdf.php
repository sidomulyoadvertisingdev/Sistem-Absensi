<?php

namespace App\Services;

use tFPDF;

class ReportPdf extends tFPDF
{
    private const LEFT = 12;
    private const WIDTH = 273;
    private const BOTTOM = 192;
    private const LINE_HEIGHT = 4.4;
    private const ROW_PADDING = 3.2;

    public function __construct(
        private readonly string $reportTitle,
        private readonly string $scope,
        private readonly string $printedAt,
    ) {
        parent::__construct('L', 'mm', 'A4');
        $this->SetMargins(self::LEFT, 12, self::LEFT);
        $this->SetAutoPageBreak(false);
        $this->SetTitle($reportTitle, true);
        $this->AliasNbPages();
        $this->AddFont('Report', '', 'DejaVuSansCondensed.ttf', true);
        $this->AddFont('Report', 'B', 'DejaVuSansCondensed-Bold.ttf', true);
    }

    public function Header()
    {
        $this->SetFillColor(13, 118, 110);
        $this->Rect(self::LEFT, 12, 2, 19, 'F');
        $this->SetXY(17, 12);
        $this->SetFont('Report', 'B', 8);
        $this->SetTextColor(13, 118, 110);
        $this->Cell(260, 5, 'SISTEM ABSENSI');
        $this->SetXY(17, 17);
        $this->SetFont('Report', 'B', 18);
        $this->SetTextColor(19, 37, 53);
        $this->Cell(260, 8, $this->reportTitle);
        $this->SetXY(17, 25);
        $this->SetFont('Report', '', 9);
        $this->SetTextColor(70, 86, 101);
        foreach ($this->wrap($this->scope, 260) as $line) {
            $this->SetX(17);
            $this->Cell(263, 4.5, $line, 0, 1);
        }
    }

    public function Footer()
    {
        $this->SetDrawColor(203, 215, 224);
        $this->Line(self::LEFT, 196, self::LEFT + self::WIDTH, 196);
        $this->SetXY(self::LEFT, 197);
        $this->SetFont('Report', '', 8);
        $this->SetTextColor(70, 86, 101);
        $this->Cell(160, 5, 'Dicetak '.$this->printedAt);
        $this->Cell(self::WIDTH - 160, 5, 'Halaman '.$this->PageNo().' / {nb}', 0, 0, 'R');
    }

    public function table(string $section, array $table): void
    {
        $headings = array_keys($table['columns']);
        $totalWidth = array_sum($table['columns']);
        $widths = array_map(fn ($width) => self::WIDTH * $width / $totalWidth, array_values($table['columns']));
        $note = $table['note'] ?? '';
        $this->tablePage($section, $headings, $widths, $note);
        $currencyIndex = array_search($table['currency'] ?? '', $headings, true);
        $rowNumber = 0;
        $pageHasRows = false;

        foreach ($table['rows'] as $row) {
            $lines = [];
            $align = [];
            foreach ($row as $index => $value) {
                $align[] = is_int($value) || is_float($value) ? 'R' : 'L';
                $text = match (true) {
                    $value === null || $value === '' => '–',
                    $index === $currencyIndex => 'Rp '.number_format($value, 0, ',', '.'),
                    is_float($value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ','),
                    default => (string) $value,
                };
                $lines[] = $this->wrap($text, $widths[$index] - 5);
            }

            $needed = max(array_map('count', $lines));
            if ($needed > $this->availableLines() && $pageHasRows) {
                $this->tablePage($section, $headings, $widths, $note);
            }

            $offset = 0;
            while ($offset < $needed) {
                $length = min($this->availableLines(), $needed - $offset);
                $visible = array_map(fn (array $cell) => array_slice($cell, $offset, $length), $lines);
                $this->drawRow($visible, $widths, $align, false, $rowNumber % 2 === 1);
                $offset += $length;
                if ($offset < $needed) {
                    $this->tablePage($section, $headings, $widths, $note);
                }
            }
            $rowNumber++;
            $pageHasRows = true;
        }

        if ($rowNumber === 0) {
            $this->drawRow([['Tidak ada catatan untuk periode ini.']], [self::WIDTH], ['L'], false, true);
        }
    }

    private function tablePage(string $section, array $headings, array $widths, string $note): void
    {
        $this->AddPage();
        $this->SetXY(self::LEFT, max(36, $this->GetY() + 4));
        $this->SetFont('Report', 'B', 11);
        $this->SetTextColor(19, 37, 53);
        $this->Cell(104, 7, $section);
        $this->SetFont('Report', '', 9);
        $this->SetTextColor(70, 86, 101);
        $this->Cell(self::WIDTH - 104, 7, $note, 0, 1, 'R');
        $this->SetFont('Report', 'B', 8.3);
        $lines = [];
        foreach ($headings as $index => $heading) {
            $lines[] = $this->wrap($heading, $widths[$index] - 5);
        }
        $this->drawRow($lines, $widths, array_fill(0, count($lines), 'L'), true, false);
        $this->SetFont('Report', '', 8.5);
    }

    private function availableLines(): int
    {
        return max(0, (int) floor((self::BOTTOM - $this->GetY() - self::ROW_PADDING) / self::LINE_HEIGHT));
    }

    private function drawRow(array $lines, array $widths, array $align, bool $heading, bool $alternate): void
    {
        $x = self::LEFT;
        $y = $this->GetY();
        $height = max(array_map('count', $lines)) * self::LINE_HEIGHT + self::ROW_PADDING;
        $fill = match (true) {
            $heading => [28, 53, 70],
            $alternate => [243, 247, 250],
            default => [255, 255, 255],
        };
        $this->SetFillColor(...$fill);
        $this->SetTextColor(...($heading ? [255, 255, 255] : [19, 37, 53]));
        $this->Rect(self::LEFT, $y, self::WIDTH, $height, 'F');
        foreach ($lines as $index => $cell) {
            foreach ($cell as $line => $text) {
                $this->SetXY($x + 1.5, $y + self::ROW_PADDING / 2 + $line * self::LINE_HEIGHT);
                $this->Cell($widths[$index] - 3, self::LINE_HEIGHT, $text, 0, 0, $align[$index]);
            }
            $x += $widths[$index];
        }
        $this->SetDrawColor(218, 226, 233);
        $this->Line(self::LEFT, $y + $height, self::LEFT + self::WIDTH, $y + $height);
        $this->SetXY(self::LEFT, $y + $height);
    }

    private function wrap(string $text, float $width): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', str_replace("\t", ' ', $text)) as $paragraph) {
            while ($this->GetStringWidth($paragraph) > $width) {
                $low = 1;
                $high = mb_strlen($paragraph);
                while ($low < $high) {
                    $middle = intdiv($low + $high + 1, 2);
                    if ($this->GetStringWidth(mb_substr($paragraph, 0, $middle)) <= $width) {
                        $low = $middle;
                    } else {
                        $high = $middle - 1;
                    }
                }
                $prefix = mb_substr($paragraph, 0, $low);
                $break = mb_strrpos($prefix, ' ') ?: $low;
                $lines[] = rtrim(mb_substr($paragraph, 0, $break));
                $paragraph = ltrim(mb_substr($paragraph, $break));
            }
            $lines[] = $paragraph;
        }

        return $lines;
    }
}
