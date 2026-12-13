#!/usr/bin/env php
<?php

declare(strict_types=1);

// 1) Descargar MBList.zip desde MycoBank
// 2) Descomprimir en ./data/downloaded/MycoBank
// 3) Localizar MBList.xlsx, convertir primera hoja a MBList.csv
// 4) Importar en PostgreSQL (mismo flujo que MycoBankImport.php)

// Requisitos: ext zip, pdo_pgsql, openspout/openspout

use Somms\BV2Observation\Import\ChecklistRefreshMetadata;
use Somms\BV2Observation\Import\MycoBankImporter;
use Somms\BV2Observation\Import\MycoBankXlsxConverter;
use Somms\BV2Observation\Import\RunnerImportDatabase;

if (PHP_SAPI !== 'cli') {
    die("Este script debe ejecutarse desde la línea de comandos.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';

echo "=== Descarga e importación MycoBank ===\n";

$defaultUrl = 'https://www.mycobank.org/Images/MBList.zip';
$url = $argv[1] ?? $defaultUrl;

echo "Descargando MycoBank desde:\n  {$url}\n";

$zipContent = @file_get_contents($url);
if ($zipContent === false) {
    die("Error descargando el archivo ZIP de MycoBank.\n");
}

$zipFile = tempnam(sys_get_temp_dir(), 'MBList_') . '.zip';
if (file_put_contents($zipFile, $zipContent) === false) {
    die("Error guardando el archivo ZIP temporal.\n");
}

echo "ZIP descargado en: {$zipFile}\n";

$baseDirectory = realpath(__DIR__ . '/..');
if ($baseDirectory === false) {
    die("No se pudo resolver el directorio base del proyecto.\n");
}

$targetDir = $baseDirectory . '/data/downloaded/MycoBank';
if (!is_dir($targetDir) && !mkdir($targetDir, 0777, true) && !is_dir($targetDir)) {
    die("No se pudo crear el directorio destino: {$targetDir}\n");
}

echo "Extrayendo ZIP en: {$targetDir}\n";

$zip = new ZipArchive();
if ($zip->open($zipFile) !== true) {
    @unlink($zipFile);
    die("No se pudo abrir el ZIP con ZipArchive.\n");
}

if (!$zip->extractTo($targetDir)) {
    $zip->close();
    @unlink($zipFile);
    die("Error extrayendo el ZIP en {$targetDir}\n");
}
$zip->close();
@unlink($zipFile);

echo "Extracción completada.\n";

$xlsxFiles = glob($targetDir . '/MBList.xlsx');
if ($xlsxFiles === false || $xlsxFiles === []) {
    $xlsxFiles = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($targetDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && strcasecmp($file->getFilename(), 'MBList.xlsx') === 0) {
            $xlsxFiles[] = $file->getPathname();
        }
    }
}

if ($xlsxFiles === []) {
    die("No se encontró MBList.xlsx tras descomprimir el ZIP.\n");
}

sort($xlsxFiles, SORT_STRING);
$xlsxPath = $xlsxFiles[0];
echo "Usando XLSX: {$xlsxPath}\n";

$csvPath = $targetDir . '/MBList.csv';
echo "Convirtiendo primera hoja a CSV: {$csvPath}\n";

$converter = new MycoBankXlsxConverter();
$converter->convertFirstSheetToCsv($xlsxPath, $csvPath);

echo "Conversión completada.\n";

$configFile = $baseDirectory . '/config/datasources/mycobank_database.yml';

try {
    $databaseConfig = RunnerImportDatabase::loadBlock($configFile, 'mycobank_database');

    echo "=== Importación de MycoBank ===\n";
    $pdo = RunnerImportDatabase::connect($databaseConfig);

    $importer = new MycoBankImporter(
        $pdo,
        (string) $databaseConfig['table_name'],
        $targetDir,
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
}