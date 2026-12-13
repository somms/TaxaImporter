#!/usr/bin/env php
<?php

declare(strict_types=1);

use Somms\BV2Observation\Import\ChecklistRefreshMetadata;
use Somms\BV2Observation\Import\RunnerImportDatabase;

if (PHP_SAPI !== 'cli') {
    die("Este script debe ejecutarse desde la línea de comandos.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';

$baseDirectory = dirname(__DIR__);
$configFile = $baseDirectory . '/config/datasources/obs_species_database.yml';

try {
    $databaseConfig = RunnerImportDatabase::loadBlock($configFile, 'obs_species_database');
    $pdo = RunnerImportDatabase::connect($databaseConfig);
    $report = ChecklistRefreshMetadata::buildStatusReport($pdo);
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
    exit(1);
}