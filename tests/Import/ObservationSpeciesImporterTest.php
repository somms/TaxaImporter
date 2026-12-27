<?php

declare(strict_types=1);

namespace Somms\BV2Observation\Tests\Import;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Somms\BV2Observation\Import\ObservationSpeciesImporter;

final class ObservationSpeciesImporterTest extends TestCase
{
    private string $sourceSqlite = '';
    private string $csvPath = '';
    private PDO $dest;

    protected function setUp(): void
    {
        $this->sourceSqlite = tempnam(sys_get_temp_dir(), 'obs_src_') . '.sqlite';
        $this->csvPath = tempnam(sys_get_temp_dir(), 'obs_csv_') . '.csv';
        $this->buildSourceSqlite($this->sourceSqlite);

        $this->dest = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        // Mirror taxa-runner docker/obs-init.sql (minimal match schema).
        $this->dest->exec(<<<'SQL'
            CREATE TABLE obs_species (
                id INTEGER PRIMARY KEY,
                name_scientific TEXT NOT NULL,
                author TEXT,
                speciesgroup_id INTEGER,
                name_code TEXT,
                type_name TEXT DEFAULT 'species',
                refer_to INTEGER,
                synonym INTEGER DEFAULT 0
            )
            SQL);
    }

    protected function tearDown(): void
    {
        foreach ([$this->sourceSqlite, $this->csvPath] as $path) {
            if ($path !== '' && is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function testSqliteImportsAllGroupsWhenGroupIdOmitted(): void
    {
        $importer = new ObservationSpeciesImporter($this->dest, 'obs_species');
        $count = $importer->import($this->sourceSqlite, null);

        self::assertSame(3, $count);
        $byGroup = $this->dest->query(
            'SELECT speciesgroup_id, COUNT(*) AS n FROM obs_species GROUP BY speciesgroup_id ORDER BY speciesgroup_id'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertEquals([1 => 2, 11 => 1], $byGroup);

        $meta = $this->dest->query(
            'SELECT source_key, row_count FROM runner_checklist_refresh ORDER BY source_key'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertEquals(['obs:1' => 2, 'obs:11' => 1], $meta);
        self::assertSame(
            0,
            (int) $this->dest->query('SELECT synonym FROM obs_species WHERE id = 100')->fetchColumn()
        );
    }

    public function testSqliteStoresSynonymFlagAsZeroOrOne(): void
    {
        $sqlite = new PDO('sqlite:' . $this->sourceSqlite, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $sqlite->exec("INSERT INTO species_type (id, name) VALUES (2, 'synonym')");
        $sqlite->exec(
            "INSERT INTO species (id, name, scientific_name, type, parent, euring, authority, rank, \"group\")
             VALUES (102, 'Robin synonym', 'Erithacus rubecula synonym', 2, 100, 0, 'L.', 10, 1)"
        );

        $importer = new ObservationSpeciesImporter($this->dest, 'obs_species');
        $importer->import($this->sourceSqlite, 1);

        self::assertSame(0, (int) $this->dest->query('SELECT synonym FROM obs_species WHERE id = 100')->fetchColumn());
        self::assertSame(1, (int) $this->dest->query('SELECT synonym FROM obs_species WHERE id = 102')->fetchColumn());
    }

    public function testSqliteImportsOnlyRequestedGroupFromMultiGroupFile(): void
    {
        $importer = new ObservationSpeciesImporter($this->dest, 'obs_species');
        $count = $importer->import($this->sourceSqlite, 11);

        self::assertSame(1, $count);
        $ids = $this->dest->query('SELECT id FROM obs_species')->fetchAll(PDO::FETCH_COLUMN);
        self::assertEquals([200], $ids);
        self::assertSame(
            11,
            (int) $this->dest->query('SELECT speciesgroup_id FROM obs_species LIMIT 1')->fetchColumn()
        );
    }

    public function testSqliteMultiGroupClearsPrimaryKeyCollisionsOutsideTargetGroups(): void
    {
        // Seed row with Observation taxon id 100 but wrong species group (like obs-init samples).
        $this->dest->exec(
            "INSERT INTO obs_species (id, name_scientific, author, speciesgroup_id, type_name, synonym)
             VALUES (100, 'Seed collision', 'L.', 6, 'species', 0)"
        );

        $importer = new ObservationSpeciesImporter($this->dest, 'obs_species');
        $count = $importer->import($this->sourceSqlite, null);

        self::assertSame(3, $count);
        $seed = $this->dest->query(
            "SELECT name_scientific, speciesgroup_id FROM obs_species WHERE id = 100"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertSame('Erithacus rubecula', $seed['name_scientific']);
        self::assertEquals(1, $seed['speciesgroup_id']);
        self::assertSame(
            0,
            (int) $this->dest->query('SELECT COUNT(*) FROM obs_species WHERE speciesgroup_id = 6')->fetchColumn()
        );
    }

    public function testCsvImportsAllGroupsFromNumericGroupColumn(): void
    {
        file_put_contents(
            $this->csvPath,
            "id,name,scientific name,group,family\n" .
            "1,Common A,Alpha one,1,FamA\n" .
            "2,Common B,Beta two,11,FamB\n"
        );

        $importer = new ObservationSpeciesImporter($this->dest, 'obs_species');
        $count = $importer->import($this->csvPath, null);

        self::assertSame(2, $count);
        $byGroup = $this->dest->query(
            'SELECT speciesgroup_id, COUNT(*) AS n FROM obs_species GROUP BY speciesgroup_id ORDER BY speciesgroup_id'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertEquals([1 => 1, 11 => 1], $byGroup);
    }

    public function testCsvWithoutResolvableGroupFailsWhenGroupIdOmitted(): void
    {
        file_put_contents(
            $this->csvPath,
            "id,name,scientific name,family\n" .
            "1,Common A,Alpha one,FamA\n"
        );

        $importer = new ObservationSpeciesImporter($this->dest, 'obs_species');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/group|speciesgroup_id/i');
        $importer->import($this->csvPath, null);
    }

    private function buildSourceSqlite(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
        $sqlite = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $sqlite->exec(<<<'SQL'
            CREATE TABLE species_group (id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE species_type (id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE family (id INTEGER PRIMARY KEY, scientific_name TEXT);
            CREATE TABLE species (
                id INTEGER PRIMARY KEY,
                name TEXT,
                scientific_name TEXT,
                type INTEGER,
                parent INTEGER,
                euring INTEGER,
                authority TEXT,
                rank INTEGER,
                "group" INTEGER
            );
            INSERT INTO species_group (id, name) VALUES (1, 'Birds'), (11, 'Mushrooms');
            INSERT INTO species_type (id, name) VALUES (1, 'species');
            INSERT INTO family (id, scientific_name) VALUES (10, 'Turdidae'), (20, 'Agaricaceae');
            INSERT INTO species (id, name, scientific_name, type, parent, euring, authority, rank, "group")
            VALUES
                (100, 'Robin', 'Erithacus rubecula', 1, 0, 0, 'L.', 10, 1),
                (101, 'Blackbird', 'Turdus merula', 1, 0, 0, 'L.', 10, 1),
                (200, 'Fly agaric', 'Amanita muscaria', 1, 0, 0, '(L.) Lam.', 20, 11);
            SQL);
    }
}
