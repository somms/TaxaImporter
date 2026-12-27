<?php

declare(strict_types=1);

namespace Somms\BV2Observation\Import;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Importa listados de especies de Observation.org (CSV o SQLite)
 * a la tabla local obs_species.
 *
 * Con speciesgroup_id: reemplaza solo ese grupo.
 * Sin speciesgroup_id: importa todos los grupos presentes en el fichero
 * (el id de grupo viene por taxón: species."group" / columna group o speciesgroup_id).
 */
final class ObservationSpeciesImporter
{
    public const SPECIES_GROUPS = [
        1 => 'Aves',
        2 => 'Mamíferos',
        3 => 'Reptiles y Anfibios',
        4 => 'Mariposas',
        5 => 'Libélulas (Odonata)',
        6 => 'Insectos (otras familias)',
        7 => 'Moluscos (Mollusca)',
        8 => 'Polillas',
        9 => 'Peces',
        10 => 'Plantas',
        11 => 'Setas',
        12 => 'Musgos y Líquenes',
        13 => 'Artrópodos (otras familias)',
        14 => 'Ortópteros (Orthoptera)',
        15 => 'Hemípteros (Hemiptera)',
        16 => 'Escarabajos (Coleoptera)',
        17 => 'Himenópteros (Hymenoptera)',
        18 => 'Dípteros (Diptera)',
        19 => 'Algas',
        20 => 'Otros invertebrados',
        30 => 'Molestias',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $tableName,
    ) {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function import(string $sourceFile, ?int $speciesGroupId = null): int
    {
        if (!is_file($sourceFile) || !is_readable($sourceFile)) {
            throw new RuntimeException("No se puede leer el fichero: {$sourceFile}");
        }

        $extension = strtolower(pathinfo($sourceFile, PATHINFO_EXTENSION));
        return match ($extension) {
            'sqlite', 'db', 'sqlite3' => $this->importSqlite($sourceFile, $speciesGroupId),
            'csv' => $this->importCsv($sourceFile, $speciesGroupId),
            default => throw new RuntimeException(
                "Formato no soportado: .{$extension}. Use CSV o SQLite de Observation.org."
            ),
        };
    }

    public function importSqlite(string $sqliteFile, ?int $speciesGroupId = null): int
    {
        $sqlite = new PDO('sqlite:' . $sqliteFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $this->assertSqliteSchema($sqlite);

        $groupNameById = [];
        foreach ($sqlite->query('SELECT id, name FROM species_group') as $groupRow) {
            $gid = (int) $groupRow['id'];
            $groupNameById[$gid] = $this->nullableString($groupRow['name'] ?? null)
                ?? self::SPECIES_GROUPS[$gid]
                ?? (string) $gid;
        }

        if ($speciesGroupId !== null && !$this->sqliteHasGroup($sqlite, $speciesGroupId)) {
            throw new RuntimeException(
                "El SQLite no contiene el speciesgroup_id {$speciesGroupId}."
            );
        }

        $familyById = [];
        foreach ($sqlite->query('SELECT id, scientific_name FROM family') as $familyRow) {
            $familyById[(string) $familyRow['id']] = $this->nullableString($familyRow['scientific_name'] ?? null);
        }

        $groupIds = $speciesGroupId !== null
            ? [$speciesGroupId]
            : $this->listSqliteGroupIds($sqlite);
        if ($groupIds === []) {
            throw new RuntimeException('El SQLite no contiene grupos de especies para importar.');
        }

        ChecklistRefreshMetadata::ensureTable($this->pdo);

        $totalInserted = 0;
        foreach ($groupIds as $groupId) {
            $groupName = self::SPECIES_GROUPS[$groupId]
                ?? $groupNameById[$groupId]
                ?? (string) $groupId;

            $this->pdo->beginTransaction();
            try {
                $deleted = $this->deleteByGroupIds([$groupId]);
                echo "Grupo {$groupId} ({$groupName}): eliminadas {$deleted} filas previas.\n";

                $inserted = $this->importSqliteGroupStreaming(
                    $sqlite,
                    $groupId,
                    $groupNameById,
                    $familyById
                );
                if ($inserted === 0) {
                    if ($speciesGroupId !== null) {
                        throw new RuntimeException("No hay filas para importar en el grupo {$groupId}.");
                    }
                    $this->pdo->rollBack();
                    continue;
                }

                ChecklistRefreshMetadata::record(
                    $this->pdo,
                    ChecklistRefreshMetadata::obsKey($groupId),
                    $inserted,
                    ['speciesGroupId' => $groupId, 'label' => $groupName]
                );
                $this->pdo->commit();
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }

            $totalInserted += $inserted;
            echo "Grupo {$groupId} ({$groupName}): {$inserted} filas importadas.\n";
        }

        if ($totalInserted === 0) {
            throw new RuntimeException('No hay filas para importar.');
        }

        return $totalInserted;
    }

    public function importCsv(string $csvFile, ?int $speciesGroupId = null): int
    {
        $handle = fopen($csvFile, 'rb');
        if ($handle === false) {
            throw new RuntimeException("No se puede abrir el CSV: {$csvFile}");
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                throw new RuntimeException('El CSV está vacío.');
            }
            $firstLine = $this->stripBom($firstLine);
            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            $header = array_map(
                static fn($value) => trim((string) $value),
                str_getcsv($firstLine, $delimiter, '"', '\\')
            );

            $columnMap = [
                'id' => array_search('id', $header, true),
                'name' => array_search('name', $header, true),
                'name_common' => array_search('name_common', $header, true),
                'scientific_name' => $this->findHeaderIndex($header, ['scientific name', 'name_scientific']),
                'type' => array_search('type', $header, true),
                'type_name' => array_search('type_name', $header, true),
                'parent_species_id' => $this->findHeaderIndex($header, ['parent species id', 'refer_to']),
                'family' => array_search('family', $header, true),
                'group' => array_search('group', $header, true),
                'speciesgroup_id' => array_search('speciesgroup_id', $header, true),
                'SPECIESGROUP' => array_search('SPECIESGROUP', $header, true),
                'authority' => $this->findHeaderIndex($header, ['authority', 'AUTHOR']),
                'rarity' => $this->findHeaderIndex($header, ['rarity', 'freq']),
                'status' => array_search('status', $header, true),
                'euring' => array_search('euring', $header, true),
            ];

            if ($columnMap['id'] === false || $columnMap['scientific_name'] === false) {
                throw new RuntimeException('El CSV no tiene las columnas id / scientific name.');
            }

            $hasGroupColumn = $columnMap['speciesgroup_id'] !== false || $columnMap['group'] !== false;
            if ($speciesGroupId === null && !$hasGroupColumn) {
                throw new RuntimeException(
                    'Para CSV sin speciesgroup_id es obligatorio que el fichero tenga columna group o speciesgroup_id.'
                );
            }

            $rows = [];
            $lineNo = 1;
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                $lineNo++;
                if ($this->isEmptyRow($row)) {
                    continue;
                }

                $resolved = $this->resolveCsvGroup(
                    $row,
                    $columnMap,
                    $speciesGroupId,
                    $lineNo
                );
                if ($resolved === null) {
                    // Filtered out when importing a single explicit group.
                    continue;
                }
                [$rowGroupId, $rowGroupLabel] = $resolved;

                $nameCommonIdx = $columnMap['name'] !== false ? $columnMap['name'] : $columnMap['name_common'];
                $typeNameIdx = $columnMap['type_name'] !== false ? $columnMap['type_name'] : $columnMap['type'];

                $rows[] = [
                    'id' => (int) ($row[$columnMap['id']] ?? 0),
                    'name_common' => $nameCommonIdx !== false
                        ? $this->nullableString($row[$nameCommonIdx] ?? null)
                        : null,
                    'name_scientific' => $this->nullableString($row[$columnMap['scientific_name']] ?? null),
                    'freq' => ($columnMap['rarity'] !== false && ($row[$columnMap['rarity']] ?? '') !== '')
                        ? (int) $row[$columnMap['rarity']]
                        : null,
                    'speciesgroup_id' => $rowGroupId,
                    'SPECIESGROUP' => $rowGroupLabel,
                    'type_name' => $typeNameIdx !== false
                        ? $this->nullableString($row[$typeNameIdx] ?? null)
                        : null,
                    'euring' => ($columnMap['euring'] !== false && ($row[$columnMap['euring']] ?? '') !== '')
                        ? (int) $row[$columnMap['euring']]
                        : 0,
                    'family' => $columnMap['family'] !== false
                        ? $this->nullableString($row[$columnMap['family']] ?? null)
                        : null,
                    'AUTHOR' => $columnMap['authority'] !== false
                        ? $this->nullableString($row[$columnMap['authority']] ?? null)
                        : null,
                    'status' => $columnMap['status'] !== false
                        ? $this->nullableString($row[$columnMap['status']] ?? null)
                        : null,
                    'refer_to' => ($columnMap['parent_species_id'] !== false && ($row[$columnMap['parent_species_id']] ?? '') !== '')
                        ? (int) $row[$columnMap['parent_species_id']]
                        : 0,
                ];
            }
        } finally {
            fclose($handle);
        }

        return $this->replaceRowsByGroup($rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function replaceRowsByGroup(array $rows): int
    {
        if ($rows === []) {
            throw new RuntimeException('No hay filas para importar.');
        }

        /** @var array<int, list<array<string, mixed>>> $byGroup */
        $byGroup = [];
        foreach ($rows as $row) {
            $gid = (int) $row['speciesgroup_id'];
            $byGroup[$gid][] = $row;
        }
        ksort($byGroup);

        return $this->commitGroupedRows($byGroup);
    }

    /**
     * Observation taxon ids are global. Delete all groups being replaced up front, then upsert
     * so seed/demo rows (or taxa that changed group) cannot trip the primary key.
     *
     * @param array<int, list<array<string, mixed>>> $rowsByGroup
     */
    private function commitGroupedRows(array $rowsByGroup): int
    {
        ChecklistRefreshMetadata::ensureTable($this->pdo);

        $groupIds = array_map('intval', array_keys($rowsByGroup));
        sort($groupIds);

        $this->pdo->beginTransaction();
        try {
            $deletedGroups = $this->deleteByGroupIds($groupIds);
            echo "Eliminadas {$deletedGroups} filas previas de grupos [" . implode(', ', $groupIds) . "].\n";

            $totalInserted = 0;
            foreach ($rowsByGroup as $groupId => $groupRows) {
                $inserted = $this->insertRowsBatched($groupRows);
                $totalInserted += $inserted;

                $groupName = self::SPECIES_GROUPS[$groupId]
                    ?? $this->nullableString($groupRows[0]['SPECIESGROUP'] ?? null)
                    ?? (string) $groupId;
                ChecklistRefreshMetadata::record(
                    $this->pdo,
                    ChecklistRefreshMetadata::obsKey((int) $groupId),
                    $inserted,
                    ['speciesGroupId' => (int) $groupId, 'label' => $groupName]
                );
            }

            $this->pdo->commit();
            return $totalInserted;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param list<int> $groupIds
     */
    private function deleteByGroupIds(array $groupIds): int
    {
        if ($groupIds === []) {
            return 0;
        }
        $placeholders = [];
        $params = [];
        foreach (array_values($groupIds) as $i => $groupId) {
            $key = ':g' . $i;
            $placeholders[] = $key;
            $params[$key] = $groupId;
        }
        $sql = sprintf(
            'DELETE FROM %s WHERE speciesgroup_id IN (%s)',
            $this->tableName,
            implode(', ', $placeholders)
        );
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function insertRowsBatched(array $rows, int $batchSize = 500): int
    {
        $columns = $this->resolveInsertColumns();
        if ($columns === []) {
            throw new RuntimeException(
                "La tabla {$this->tableName} no tiene columnas reconocidas para importar Observation.org."
            );
        }

        $quotedColumns = array_map(fn(string $column): string => $this->quoteIdent($column), $columns);
        $columnSql = implode(', ', $quotedColumns);
        $inserted = 0;

        foreach (array_chunk($rows, $batchSize) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $i => $row) {
                $prefix = "p{$i}_";
                $placeholders[] = '(' . implode(', ', array_map(
                    static fn(string $column): string => ':' . $prefix . $column,
                    $columns
                )) . ')';
                foreach ($columns as $column) {
                    $params[$prefix . $column] = $this->valueForColumn($column, $row);
                }
            }

            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES %s%s',
                $this->tableName,
                $columnSql,
                implode(', ', $placeholders),
                $this->onConflictUpsertSql($columns)
            );
            $this->pdo->prepare($sql)->execute($params);
            $inserted += count($chunk);
            echo "  {$inserted} filas insertadas...\n";
        }

        return $inserted;
    }

    /**
     * @param list<string> $columns
     */
    private function onConflictUpsertSql(array $columns): string
    {
        $updateColumns = array_values(array_filter(
            $columns,
            static fn(string $column): bool => $column !== 'id'
        ));
        if ($updateColumns === []) {
            return ' ON CONFLICT ("id") DO NOTHING';
        }

        $assignments = array_map(
            fn(string $column): string => sprintf(
                '%s = EXCLUDED.%s',
                $this->quoteIdent($column),
                $this->quoteIdent($column)
            ),
            $updateColumns
        );

        return ' ON CONFLICT ("id") DO UPDATE SET ' . implode(', ', $assignments);
    }

    /**
     * Prefer the Taxa Runner / obs-init schema when present; otherwise the full BV legacy columns.
     *
     * @return list<string>
     */
    private function resolveInsertColumns(): array
    {
        $existing = $this->listTableColumns();
        if ($existing === []) {
            return [];
        }

        $runnerPreferred = [
            'id', 'name_scientific', 'author', 'speciesgroup_id', 'name_code',
            'type_name', 'refer_to', 'synonym',
        ];
        $legacyPreferred = [
            'id', 'name_common', 'name_scientific', 'protection_level', 'freq', 'speciesgroup_id', 'SPECIESGROUP',
            'type', 'type_name', 'euring', 'pons', 'SEARCHKEY', 'family', 'AUTHOR', 'checklist', 'status',
            'refer_to', 'plantlistid', 'name_order',
        ];

        $preferred = isset($existing['author']) && !isset($existing['AUTHOR']) && !isset($existing['name_common'])
            ? $runnerPreferred
            : $legacyPreferred;

        $columns = [];
        foreach ($preferred as $column) {
            if (isset($existing[$column])) {
                $columns[] = $column;
            }
        }

        return $columns;
    }

    /**
     * @return array<string, true> column name => true
     */
    private function listTableColumns(): array
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $columns = [];

        if ($driver === 'sqlite') {
            $statement = $this->pdo->query('PRAGMA table_info(' . $this->quoteIdent($this->tableName) . ')');
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $name = (string) ($row['name'] ?? '');
                if ($name !== '') {
                    $columns[$name] = true;
                }
            }
            return $columns;
        }

        $statement = $this->pdo->prepare(
            'SELECT column_name FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = :table'
        );
        $statement->execute([':table' => $this->tableName]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $columns[(string) $name] = true;
        }

        return $columns;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function valueForColumn(string $column, array $row): mixed
    {
        $typeName = $this->nullableString($row['type_name'] ?? null);
        $isSynonym = $typeName !== null && strcasecmp($typeName, 'synonym') === 0;

        return match ($column) {
            'id' => $row['id'],
            'name_common' => $row['name_common'] ?? null,
            'name_scientific' => $row['name_scientific'],
            'protection_level' => null,
            'freq' => $row['freq'] ?? null,
            'speciesgroup_id' => $row['speciesgroup_id'],
            'SPECIESGROUP' => $row['SPECIESGROUP'] ?? null,
            'type' => null,
            'type_name' => $typeName,
            'euring' => $row['euring'] ?? 0,
            'pons' => 0,
            'SEARCHKEY' => null,
            'family' => $row['family'] ?? null,
            'AUTHOR', 'author' => $row['AUTHOR'] ?? null,
            'checklist' => null,
            'status' => $row['status'] ?? null,
            'refer_to' => ($row['refer_to'] ?? 0) ?: null,
            'plantlistid' => null,
            'name_order' => null,
            'name_code' => null,
            // PDO pgsql binds PHP false as '', which PostgreSQL rejects for BOOLEAN.
            'synonym' => $isSynonym ? 1 : 0,
            default => null,
        };
    }

    private function quoteIdent(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }

    private function assertSqliteSchema(PDO $sqlite): void
    {
        $tables = $sqlite->query(
            "SELECT name FROM sqlite_master WHERE type='table'"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach (['species', 'species_group', 'species_type', 'family'] as $required) {
            if (!in_array($required, $tables, true)) {
                throw new RuntimeException("El SQLite no contiene la tabla requerida '{$required}'.");
            }
        }
    }

    private function sqliteHasGroup(PDO $sqlite, int $speciesGroupId): bool
    {
        $stmt = $sqlite->prepare('SELECT 1 FROM species_group WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $speciesGroupId]);
        if ($stmt->fetchColumn() !== false) {
            return true;
        }
        $stmt = $sqlite->prepare('SELECT 1 FROM species WHERE "group" = :id LIMIT 1');
        $stmt->execute([':id' => $speciesGroupId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return list<int>
     */
    private function listSqliteGroupIds(PDO $sqlite): array
    {
        $ids = [];
        foreach ($sqlite->query('SELECT DISTINCT "group" AS gid FROM species WHERE "group" IS NOT NULL ORDER BY "group"') as $row) {
            if ($row['gid'] === null || $row['gid'] === '') {
                continue;
            }
            $ids[] = (int) $row['gid'];
        }
        return $ids;
    }

    /**
     * Page through SQLite (PDO buffers full result sets) and upsert in small batches.
     *
     * @param array<int, string> $groupNameById
     * @param array<string, ?string> $familyById
     */
    private function importSqliteGroupStreaming(
        PDO $sqlite,
        int $groupId,
        array $groupNameById,
        array $familyById,
        int $pageSize = 500
    ): int {
        $groupName = self::SPECIES_GROUPS[$groupId]
            ?? $groupNameById[$groupId]
            ?? (string) $groupId;

        $statement = $sqlite->prepare(<<<'SQL'
            SELECT
                s.id,
                s.name,
                s.scientific_name,
                s.type,
                s.parent,
                s.euring,
                s.authority,
                s.rank,
                st.name AS type_name
            FROM species s
            LEFT JOIN species_type st ON st.id = s.type
            WHERE s."group" = :group_id
            ORDER BY s.id
            LIMIT :limit OFFSET :offset
            SQL);

        $inserted = 0;
        $offset = 0;
        while (true) {
            $statement->bindValue(':group_id', $groupId, PDO::PARAM_INT);
            $statement->bindValue(':limit', $pageSize, PDO::PARAM_INT);
            $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
            $statement->execute();

            $page = [];
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                $rankKey = isset($row['rank']) && $row['rank'] !== '' ? (string) $row['rank'] : null;
                $page[] = [
                    'id' => (int) $row['id'],
                    'name_common' => $this->nullableString($row['name'] ?? null),
                    'name_scientific' => $this->nullableString($row['scientific_name'] ?? null),
                    'freq' => null,
                    'speciesgroup_id' => $groupId,
                    'SPECIESGROUP' => $groupName,
                    'type_name' => $this->nullableString($row['type_name'] ?? null),
                    'euring' => (int) ($row['euring'] ?? 0),
                    'family' => $rankKey !== null ? ($familyById[$rankKey] ?? null) : null,
                    'AUTHOR' => $this->nullableString($row['authority'] ?? null),
                    'status' => null,
                    'refer_to' => (int) ($row['parent'] ?? 0),
                ];
            }
            $statement->closeCursor();

            if ($page === []) {
                break;
            }

            $startedHere = false;
            if (!$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
                $startedHere = true;
            }
            try {
                $inserted += $this->insertRowsBatched($page, $pageSize);
                if ($startedHere) {
                    $this->pdo->commit();
                }
            } catch (Throwable $exception) {
                if ($startedHere && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }

            if (count($page) < $pageSize) {
                break;
            }
            $offset += $pageSize;
        }

        return $inserted;
    }

    /**
     * @param list<string> $header
     * @param list<string> $candidates
     */
    private function findHeaderIndex(array $header, array $candidates): int|false
    {
        foreach ($candidates as $candidate) {
            $idx = array_search($candidate, $header, true);
            if ($idx !== false) {
                return $idx;
            }
        }
        return false;
    }

    /**
     * @param list<null|string> $row
     * @param array<string, int|false> $columnMap
     * @return array{0:int,1:string}|null Null when row is filtered out for a single-group import.
     */
    private function resolveCsvGroup(
        array $row,
        array $columnMap,
        ?int $requestedGroupId,
        int $lineNo
    ): ?array {
        $fromIdCol = null;
        if ($columnMap['speciesgroup_id'] !== false) {
            $raw = trim((string) ($row[$columnMap['speciesgroup_id']] ?? ''));
            if ($raw !== '' && ctype_digit($raw)) {
                $fromIdCol = (int) $raw;
            }
        }

        $groupRaw = null;
        if ($columnMap['group'] !== false) {
            $groupRaw = $this->nullableString($row[$columnMap['group']] ?? null);
        }

        $labelFromCol = null;
        if ($columnMap['SPECIESGROUP'] !== false) {
            $labelFromCol = $this->nullableString($row[$columnMap['SPECIESGROUP']] ?? null);
        }

        $resolvedId = $fromIdCol;
        $resolvedLabel = $labelFromCol;

        if ($resolvedId === null && $groupRaw !== null) {
            if (ctype_digit($groupRaw)) {
                $resolvedId = (int) $groupRaw;
            } else {
                $mapped = $this->mapGroupLabelToId($groupRaw);
                if ($mapped !== null) {
                    $resolvedId = $mapped;
                    $resolvedLabel = $resolvedLabel ?? $groupRaw;
                } elseif ($requestedGroupId !== null) {
                    // Mono-grupo legacy: columna group es solo etiqueta.
                    $resolvedId = $requestedGroupId;
                    $resolvedLabel = $resolvedLabel ?? $groupRaw;
                } else {
                    throw new RuntimeException(
                        "Línea {$lineNo}: no se pudo resolver speciesgroup_id desde group=\"{$groupRaw}\"."
                    );
                }
            }
        }

        if ($resolvedId === null) {
            if ($requestedGroupId !== null) {
                $resolvedId = $requestedGroupId;
            } else {
                throw new RuntimeException(
                    "Línea {$lineNo}: falta speciesgroup_id/group resoluble."
                );
            }
        }

        if ($requestedGroupId !== null && $resolvedId !== $requestedGroupId) {
            // Fichero multi-grupo: solo importar el solicitado.
            if ($fromIdCol !== null || ($groupRaw !== null && ctype_digit($groupRaw))) {
                return null;
            }
            // Sin id numérico en fila: forzar el solicitado (CSV mono-grupo con etiqueta).
            $resolvedId = $requestedGroupId;
        }

        $resolvedLabel = $resolvedLabel
            ?? self::SPECIES_GROUPS[$resolvedId]
            ?? ($groupRaw !== null && !ctype_digit($groupRaw) ? $groupRaw : null)
            ?? (string) $resolvedId;

        return [$resolvedId, $resolvedLabel];
    }

    private function mapGroupLabelToId(string $label): ?int
    {
        $needle = mb_strtolower(trim($label));
        foreach (self::SPECIES_GROUPS as $id => $name) {
            if (mb_strtolower($name) === $needle) {
                return $id;
            }
        }
        return null;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    /**
     * @param list<null|string> $row
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }
        return true;
    }

    private function stripBom(string $line): string
    {
        return str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line;
    }
}
