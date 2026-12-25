<?php

declare(strict_types=1);

namespace Somms\BV2Observation\Tests\DataOutput;

use PHPUnit\Framework\TestCase;
use Somms\BV2Observation\DataOutput\CSVDataOutput;

final class CSVDataOutputTest extends TestCase
{
    private string $tmpPath;

    protected function setUp(): void
    {
        $this->tmpPath = tempnam(sys_get_temp_dir(), 'csv_out_') . '.csv';
        if (is_file($this->tmpPath)) {
            unlink($this->tmpPath);
        }
    }

    protected function tearDown(): void
    {
        if (is_file($this->tmpPath)) {
            unlink($this->tmpPath);
        }
    }

    public function testWritesHeaderThenRowsAlignedToFirstRowKeys(): void
    {
        $out = new CSVDataOutput($this->tmpPath, 'a');
        $out->put([
            'scientific_name' => 'Homo sapiens',
            'author' => 'Linnaeus',
            'gbif_species_id' => '2436436',
            'output_species_name_author' => 'Homo sapiens Linnaeus',
        ]);
        $out->put([
            'scientific_name' => 'Panthera leo',
            'author' => 'Linnaeus',
            'gbif_species_id' => '5219404',
            // missing output_species_name_author → empty cell under locked header
        ]);

        $lines = file($this->tmpPath, FILE_IGNORE_NEW_LINES);
        self::assertNotFalse($lines);
        self::assertCount(3, $lines);
        self::assertSame(
            'scientific_name,author,gbif_species_id,output_species_name_author',
            $lines[0]
        );
        self::assertSame(
            '"Homo sapiens",Linnaeus,2436436,"Homo sapiens Linnaeus"',
            $lines[1]
        );
        self::assertSame(
            '"Panthera leo",Linnaeus,5219404,',
            $lines[2]
        );
    }

    public function testDoesNotRewriteHeaderWhenAppendingToNonEmptyFile(): void
    {
        file_put_contents(
            $this->tmpPath,
            "scientific_name,author,gbif_species_id\nHomo sapiens,Linnaeus,2436436\n"
        );

        $out = new CSVDataOutput($this->tmpPath, 'a');
        $out->put([
            'scientific_name' => 'Panthera leo',
            'author' => 'Linnaeus',
            'gbif_species_id' => '5219404',
        ]);

        $lines = file($this->tmpPath, FILE_IGNORE_NEW_LINES);
        self::assertNotFalse($lines);
        self::assertCount(3, $lines);
        self::assertSame('scientific_name,author,gbif_species_id', $lines[0]);
        self::assertSame('Homo sapiens,Linnaeus,2436436', $lines[1]);
        self::assertSame('"Panthera leo",Linnaeus,5219404', $lines[2]);
    }
}
