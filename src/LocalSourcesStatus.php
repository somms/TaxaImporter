#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Probe local checklist tables for Taxa Runner (read-only).
 * Prints JSON: { sources: [{ id, family, table, available, rowCount }] }
 *
 * Env (optional): OBS_DSN, OBS_DB_USER, OBS_DB_PASSWORD — same as runner jobs.
 * Roadkill is out of scope for the runner local-sources API.
 */

if (PHP_SAPI !== 'cli') {
    die("This script must be run from the command line.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

$baseDirectory = dirname(__DIR__);
$datasourcesDir = $baseDirectory . '/config/datasources';

$dsn = getenv('OBS_DSN') ?: 'pgsql:host=obs-db;port=5432;dbname=waarneming';
$user = getenv('OBS_DB_USER') ?: 'runner_ro';
$password = getenv('OBS_DB_PASSWORD') ?: 'runner_ro';

/** @var list<array{id: string, family: string}> */
$catalog = [
    ['id' => 'obs_species_database', 'family' => 'observation'],
    ['id' => 'obs_species_fungi_database', 'family' => 'observation'],
    ['id' => 'obs_species_mosses_lichens_database', 'family' => 'observation'],
    ['id' => 'obs_species_setas_database', 'family' => 'observation'],
    ['id' => 'obs_species_mammals_database', 'family' => 'observation'],
    ['id' => 'mycobank_database', 'family' => 'mycobank'],
    ['id' => 'mdd_species_database', 'family' => 'mdd'],
    ['id' => 'mdd_synonyms_database', 'family' => 'mdd'],
];

function quoteIdent(string $name): string
{
    return '"' . str_replace('"', '""', $name) . '"';
}

function tableNameFor(string $datasourcesDir, string $dsId): ?string
{
    $file = $datasourcesDir . '/' . $dsId . '.yml';
    if (!is_file($file)) {
        return null;
    }
    $parsed = Yaml::parseFile($file);
    if (!is_array($parsed) || !isset($parsed[$dsId]) || !is_array($parsed[$dsId])) {
        return null;
    }
    $table = $parsed[$dsId]['table_name'] ?? null;
    return is_string($table) && $table !== '' ? $table : null;
}

try {
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sources = [];

    foreach ($catalog as $entry) {
        $dsId = $entry['id'];
        $family = $entry['family'];
        $table = tableNameFor($datasourcesDir, $dsId);
        $available = false;
        $rowCount = null;

        if ($table !== null) {
            try {
                $existsStmt = $pdo->prepare(
                    "SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = :t LIMIT 1"
                );
                $existsStmt->execute(['t' => $table]);
                if ($existsStmt->fetchColumn()) {
                    $countStmt = $pdo->query('SELECT COUNT(*) FROM ' . quoteIdent($table));
                    $rowCount = (int) $countStmt->fetchColumn();
                    $available = $rowCount > 0;
                }
            } catch (Throwable) {
                $available = false;
                $rowCount = null;
            }
        }

        $sources[] = [
            'id' => $dsId,
            'family' => $family,
            'table' => $table,
            'available' => $available,
            'rowCount' => $rowCount,
        ];
    }

    echo json_encode(['sources' => $sources], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    echo json_encode(['error' => $exception->getMessage(), 'sources' => []], JSON_UNESCAPED_UNICODE);
    exit(1);
}
