<?php

declare(strict_types=1);

namespace Somms\BV2Observation\Import;

use PDO;

/**
 * Fecha de última actualización de copias locales (Obs / MycoBank / MDD) para Taxa Runner Admin.
 */
final class ChecklistRefreshMetadata
{
    public const TABLE = 'runner_checklist_refresh';

    public static function ensureTable(PDO $pdo): void
    {
        // Avoid DDL inside an open transaction (PostgreSQL would implicitly commit).
        if (self::tableExists($pdo)) {
            return;
        }

        if (self::isSqlite($pdo)) {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS runner_checklist_refresh (
                    source_key TEXT PRIMARY KEY,
                    refreshed_at TEXT NOT NULL,
                    row_count INTEGER,
                    detail TEXT
                )
                SQL);
            return;
        }

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS runner_checklist_refresh (
                source_key TEXT PRIMARY KEY,
                refreshed_at TIMESTAMPTZ NOT NULL,
                row_count BIGINT,
                detail JSONB
            )
            SQL);
    }

    public static function obsKey(int $speciesGroupId): string
    {
        return 'obs:' . $speciesGroupId;
    }

    public static function record(PDO $pdo, string $sourceKey, int $rowCount, array $detail = []): void
    {
        self::ensureTable($pdo);
        $detailJson = json_encode($detail, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        if (self::isSqlite($pdo)) {
            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO runner_checklist_refresh (source_key, refreshed_at, row_count, detail)
                VALUES (:key, datetime('now'), :count, :detail)
                ON CONFLICT (source_key) DO UPDATE SET
                    refreshed_at = excluded.refreshed_at,
                    row_count = excluded.row_count,
                    detail = excluded.detail
                SQL);
            $stmt->execute([
                ':key' => $sourceKey,
                ':count' => $rowCount,
                ':detail' => $detailJson,
            ]);
            return;
        }

        $stmt = $pdo->prepare(<<<'SQL'
            INSERT INTO runner_checklist_refresh (source_key, refreshed_at, row_count, detail)
            VALUES (:key, NOW(), :count, CAST(:detail AS jsonb))
            ON CONFLICT (source_key) DO UPDATE SET
                refreshed_at = EXCLUDED.refreshed_at,
                row_count = EXCLUDED.row_count,
                detail = EXCLUDED.detail
            SQL);
        $stmt->execute([
            ':key' => $sourceKey,
            ':count' => $rowCount,
            ':detail' => $detailJson,
        ]);
        // GRANT is DDL; skip while a transaction is open.
        if (!$pdo->inTransaction()) {
            RunnerImportDatabase::grantRunnerReadOnly($pdo, self::TABLE);
        }
    }

    private static function isSqlite(PDO $pdo): bool
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private static function tableExists(PDO $pdo): bool
    {
        if (self::isSqlite($pdo)) {
            $value = $pdo->query(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'runner_checklist_refresh' LIMIT 1"
            )->fetchColumn();
            return $value !== false;
        }

        $statement = $pdo->prepare(
            'SELECT 1 FROM information_schema.tables
             WHERE table_schema = current_schema() AND table_name = :table LIMIT 1'
        );
        $statement->execute([':table' => self::TABLE]);
        return $statement->fetchColumn() !== false;
    }

    /**
     * @return array<string, array{refreshed_at: string, row_count: int|null, detail: array<string, mixed>}>
     */
    public static function loadByKey(PDO $pdo): array
    {
        self::ensureTable($pdo);
        $rows = $pdo->query('SELECT source_key, refreshed_at, row_count, detail FROM ' . self::TABLE)
            ->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $row) {
            $detail = $row['detail'] ?? null;
            if (is_string($detail)) {
                $decoded = json_decode($detail, true);
                $detail = is_array($decoded) ? $decoded : [];
            } elseif (!is_array($detail)) {
                $detail = [];
            }
            $map[(string) $row['source_key']] = [
                'refreshed_at' => (string) $row['refreshed_at'],
                'row_count' => $row['row_count'] !== null ? (int) $row['row_count'] : null,
                'detail' => $detail,
            ];
        }

        return $map;
    }

    public static function extractMddVersion(string $speciesCsvPath): ?string
    {
        $base = basename($speciesCsvPath);
        if (preg_match('/MDD_v([^_]+)_/i', $base, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * @return array{
     *   observation: array{groups: list<array<string, mixed>>},
     *   mycobank: array<string, mixed>,
     *   mdd: array<string, mixed>
     * }
     */
    public static function buildStatusReport(PDO $pdo): array
    {
        $byKey = self::loadByKey($pdo);

        $groups = [];
        foreach (ObservationSpeciesImporter::SPECIES_GROUPS as $id => $label) {
            $entry = $byKey[self::obsKey($id)] ?? null;
            $groups[] = [
                'speciesGroupId' => $id,
                'label' => $label,
                'refreshedAt' => $entry['refreshed_at'] ?? null,
                'rowCount' => $entry['row_count'] ?? null,
            ];
        }

        $myco = $byKey['mycobank'] ?? null;
        $mdd = $byKey['mdd'] ?? null;

        return [
            'observation' => ['groups' => $groups],
            'mycobank' => [
                'refreshedAt' => $myco['refreshed_at'] ?? null,
                'rowCount' => $myco['row_count'] ?? null,
                'detail' => $myco['detail'] ?? [],
            ],
            'mdd' => [
                'refreshedAt' => $mdd['refreshed_at'] ?? null,
                'version' => $mdd['detail']['version'] ?? null,
                'speciesRowCount' => $mdd['detail']['speciesRowCount'] ?? $mdd['row_count'] ?? null,
                'synonymRowCount' => $mdd['detail']['synonymRowCount'] ?? null,
                'detail' => $mdd['detail'] ?? [],
            ],
        ];
    }
}