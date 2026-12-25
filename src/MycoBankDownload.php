#!/usr/bin/env php
<?php

declare(strict_types=1);

// 1) Descargar MBList.zip desde MycoBank
// 2) Descomprimir en un directorio temporal escribible
// 3) Localizar MBList.xlsx, convertir primera hoja a MBList.csv
// 4) Importar en PostgreSQL (mismo flujo que MycoBankImport.php)

// Requisitos: ext zip, pdo_pgsql, openspout/openspout

use Somms\BV2Observation\Import\ChecklistRefreshMetadata;
use Somms\BV2Observation\Import\DownloadWorkspace;
use Somms\BV2Observation\Import\MycoBankImporter;
use Somms\BV2Observation\Import\MycoBankXlsxConverter;
use Somms\BV2Observation\Import\RunnerImportDatabase;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este script debe ejecutarse desde la línea de comandos.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

// MBList.zip ~150MB; XLSX conversion needs headroom beyond the default 128M.
ini_set('memory_limit', '512M');

// OpenSpout unpacks XLSX under sys_get_temp_dir(); container /tmp is often a 256M tmpfs.
$phpTempDir = DownloadWorkspace::useSpaciousTempDir();

echo "=== Descarga e importación MycoBank ===\n";
echo "Temp PHP/OpenSpout: {$phpTempDir}\n";

$defaultUrl = 'https://www.mycobank.org/Images/MBList.zip';
$url = $argv[1] ?? $defaultUrl;
$workDir = null;
$zipFile = null;

$cleanup = static function () use (&$workDir, &$zipFile): void {
    if (is_string($zipFile) && is_file($zipFile)) {
        @unlink($zipFile);
        $zipFile = null;
    }
    if (is_string($workDir)) {
        DownloadWorkspace::removeDirectory($workDir);
        $workDir = null;
    }
};
register_shutdown_function($cleanup);

try {
    echo "Descargando MycoBank desde:\n  {$url}\n";

    $workDir = DownloadWorkspace::create('MycoBank');
    $zipFile = $workDir . DIRECTORY_SEPARATOR . 'MBList.zip';
    DownloadWorkspace::downloadToFile($url, $zipFile);

    echo "ZIP descargado en: {$zipFile} (" . filesize($zipFile) . " bytes)\n";
    echo "Extrayendo ZIP en: {$workDir}\n";
    DownloadWorkspace::extractZip($zipFile, $workDir);
    @unlink($zipFile);
    $zipFile = null;
    echo "Extracción completada.\n";

    $xlsxFiles = DownloadWorkspace::findFiles($workDir, 'MBList.xlsx');
    if ($xlsxFiles === []) {
        throw new RuntimeException('No se encontró MBList.xlsx tras descomprimir el ZIP.');
    }

    $xlsxPath = $xlsxFiles[0];
    echo "Usando XLSX: {$xlsxPath}\n";

    $csvPath = $workDir . DIRECTORY_SEPARATOR . 'MBList.csv';
    $openSpoutTemp = $workDir . DIRECTORY_SEPARATOR . 'openspout-tmp';
    echo "Convirtiendo primera hoja a CSV: {$csvPath}\n";

    $converter = new MycoBankXlsxConverter();
    $converter->convertFirstSheetToCsv($xlsxPath, $csvPath, $openSpoutTemp);
    @unlink($xlsxPath);
    DownloadWorkspace::removeDirectory($openSpoutTemp);
    echo "Conversión completada.\n";

    $baseDirectory = realpath(__DIR__ . '/..');
    if ($baseDirectory === false) {
        throw new RuntimeException('No se pudo resolver el directorio base del proyecto.');
    }

    $configFile = $baseDirectory . '/config/datasources/mycobank_database.yml';
    $databaseConfig = RunnerImportDatabase::loadBlock($configFile, 'mycobank_database');

    echo "=== Importación de MycoBank ===\n";
    $pdo = RunnerImportDatabase::connect($databaseConfig);

    $importer = new MycoBankImporter(
        $pdo,
        (string) $databaseConfig['table_name'],
        $workDir,
        (string) $databaseConfig['dsn'],
        (string) $databaseConfig['username'],
        (string) $databaseConfig['password'],
    );

    echo "Procesando CSV: {$csvPath}\n";
    $rowCount = $importer->import($csvPath);
    echo "Importación completada: {$rowCount} registros cargados.\n";

    ChecklistRefreshMetadata::record($pdo, 'mycobank', $rowCount, [
        'table' => (string) $databaseConfig['table_name'],
        'downloadUrl' => $url,
    ]);

    echo "=== Proceso MycoBank completado con éxito. ===\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Error importando MycoBank: {$exception->getMessage()}\n");
    exit(1);
} finally {
    $cleanup();
}
