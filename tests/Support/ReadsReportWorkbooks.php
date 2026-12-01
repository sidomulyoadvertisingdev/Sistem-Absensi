<?php

namespace Tests\Support;

use OpenSpout\Reader\XLSX\Reader;

trait ReadsReportWorkbooks
{
    private function workbookSheets(string $content): array
    {
        $file = tempnam(sys_get_temp_dir(), 'test-report-');
        file_put_contents($file, $content);
        $reader = new Reader();
        $sheets = [];
        try {
            $reader->open($file);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $sheets[$sheet->getName()][] = $row->toArray();
                }
            }
        } finally {
            $reader->close();
            unlink($file);
        }

        return $sheets;
    }
}
