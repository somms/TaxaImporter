<?php

declare(strict_types=1);

namespace Somms\BV2Observation\Tests\Import;

use PHPUnit\Framework\TestCase;
use Somms\BV2Observation\Import\DownloadWorkspace;
use ZipArchive;

final class DownloadWorkspaceTest extends TestCase
{
    public function testExtractZipSkipsMacosJunkAndFindsNestedCsv(): void
    {
        $workDir = DownloadWorkspace::create('test_mdd');
        $zipPath = $workDir . DIRECTORY_SEPARATOR . 'fixture.zip';

        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE) === true);
        $zip->addFromString('MDD/MDD_v9.9_1species.csv', "id,sciName\n1,Test species\n");
        $zip->addFromString('MDD/Species_Syn_Current_v9.9.csv', "id,name\n1,syn\n");
        $zip->addFromString('__MACOSX/._MDD', "junk");
        $zip->addFromString('__MACOSX/MDD/._MDD_v9.9_1species.csv', "junk");
        $zip->close();

        $extractDir = $workDir . DIRECTORY_SEPARATOR . 'out';
        mkdir($extractDir);
        DownloadWorkspace::extractZip($zipPath, $extractDir);

        self::assertFileExists($extractDir . '/MDD/MDD_v9.9_1species.csv');
        self::assertFileDoesNotExist($extractDir . '/__MACOSX/._MDD');
        self::assertSame(
            [$extractDir . DIRECTORY_SEPARATOR . 'MDD' . DIRECTORY_SEPARATOR . 'MDD_v9.9_1species.csv'],
            DownloadWorkspace::findFiles($extractDir, 'MDD_v*species.csv')
        );
        self::assertSame(
            [$extractDir . DIRECTORY_SEPARATOR . 'MDD' . DIRECTORY_SEPARATOR . 'Species_Syn_Current_v9.9.csv'],
            DownloadWorkspace::findFiles($extractDir, 'Species_Syn_Current_v*.csv')
        );

        DownloadWorkspace::removeDirectory($workDir);
        self::assertDirectoryDoesNotExist($workDir);
    }
}
