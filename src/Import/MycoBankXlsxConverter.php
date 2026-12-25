<?php

declare(strict_types=1);

namespace Somms\BV2Observation\Import;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer;
use RuntimeException;

/**
 * Convierte la primera hoja de MBList.xlsx a CSV (UTF-8, separador coma).
 */
final class MycoBankXlsxConverter
{
    public function convertFirstSheetToCsv(string $xlsxPath, string $csvPath, ?string $tempFolder = null): void
    {
        if (!is_file($xlsxPath)) {
            throw new RuntimeException("No existe el XLSX de MycoBank: {$xlsxPath}");
        }

        $parent = dirname($csvPath);
        if (!is_dir($parent) && !mkdir($parent, 0777, true) && !is_dir($parent)) {
            throw new RuntimeException("No se pudo crear el directorio: {$parent}");
        }

        $xlsxOptions = new XlsxOptions();
        if ($tempFolder !== null && $tempFolder !== '') {
            if (!is_dir($tempFolder) && !mkdir($tempFolder, 0777, true) && !is_dir($tempFolder)) {
                throw new RuntimeException("No se pudo crear el temp de OpenSpout: {$tempFolder}");
            }
            $xlsxOptions->setTempFolder($tempFolder);
        }

        $reader = new Reader($xlsxOptions);
        $reader->open($xlsxPath);

        $csvOptions = new CsvOptions();
        $csvOptions->FIELD_DELIMITER = ',';
        $csvOptions->FIELD_ENCLOSURE = '"';
        $writer = new Writer($csvOptions);
        $writer->openToFile($csvPath);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $values = [];
                    foreach ($row->getCells() as $cell) {
                        $values[] = $cell->getValue();
                    }
                    $writer->addRow(Row::fromValues($values));
                }
                break;
            }
        } finally {
            $reader->close();
            $writer->close();
        }

        if (!is_file($csvPath) || filesize($csvPath) === 0) {
            throw new RuntimeException('La conversión XLSX → CSV no produjo un fichero válido.');
        }
    }
}