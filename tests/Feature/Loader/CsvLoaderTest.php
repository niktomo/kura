<?php

declare(strict_types=1);

namespace Kura\Tests\Feature\Loader;

use Kura\Contracts\VersionResolverInterface;
use Kura\Loader\CsvLoader;
use Kura\Loader\StaticVersionResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

// Note: writeVersionsCsv() is kept as a helper but no longer required for CsvLoader;
// CsvLoader uses VersionResolverInterface directly (StaticVersionResolver in tests).

/**
 * Unit tests (AAA format) for CsvLoader.
 *
 * Directory layout:
 *   {tableDir}/
 *     data.csv      — rows with a 'version' column
 *     table.yaml    — column types, index definitions, and primary key
 *
 * Loading rule:
 *   version IS NULL (empty)  → always loaded
 *   version <= activeVersion → loaded
 *   version > activeVersion  → skipped
 */
class CsvLoaderTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/kura_csvloader_test_'.uniqid();
        mkdir($this->tmpDir.'/products', recursive: true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeDirectory($this->tmpDir);
    }

    private function removeDirectory(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $item) {
            is_dir($item) ? $this->removeDirectory($item) : unlink($item);
        }
        rmdir($dir);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /** @param list<array{id: int, version: string, activated_at: string}> $rows */
    private function writeVersionsCsv(array $rows): void
    {
        $fp = fopen($this->tmpDir.'/versions.csv', 'w');
        $this->assertNotFalse($fp, 'テスト用の CSV ファイルを書き込み用に開けること');
        fputcsv($fp, ['id', 'version', 'activated_at'], escape: '');
        foreach ($rows as $row) {
            fputcsv($fp, [$row['id'], $row['version'], $row['activated_at']], escape: '');
        }
        fclose($fp);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     */
    private function writeCsv(string $path, array $headers, array $rows): void
    {
        $fp = fopen($path, 'w');
        $this->assertNotFalse($fp, 'テスト用の CSV ファイルを書き込み用に開けること');
        fputcsv($fp, $headers, escape: '');
        foreach ($rows as $row) {
            fputcsv($fp, $row, escape: '');
        }
        fclose($fp);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeYaml(string $path, array $data): void
    {
        file_put_contents($path, Yaml::dump($data, 4));
    }

    private function makeResolver(?string $version): VersionResolverInterface
    {
        if ($version === null) {
            return new class implements VersionResolverInterface
            {
                #[\Override]
                public function resolve(): ?string
                {
                    return null;
                }
            };
        }

        return new StaticVersionResolver($version);
    }

    // =========================================================================
    // Version filtering
    // =========================================================================

    public function test_loads_rows_matching_active_version(): void
    {
        // Arrange
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'name' => 'string', 'version' => 'string'],
        ]);
        $this->writeCsv($this->tmpDir.'/products/data.csv',
            ['id', 'name', 'version'],
            [
                [1, 'Alpha', 'v1.0.0'],   // past — loaded
                [2, 'Beta',  'v2.0.0'],   // current — loaded
                [3, 'Gamma', 'v3.0.0'],   // future — skipped
            ],
        );

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v2.0.0'),
        );

        // Act
        $records = iterator_to_array($loader->load(), false);

        // Assert — past + current loaded, future skipped
        $this->assertCount(2, $records);
        $names = array_column($records, 'name');
        $this->assertSame(['Alpha', 'Beta'], $names);
    }

    public function test_null_version_rows_are_always_loaded(): void
    {
        // Arrange
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'name' => 'string', 'version' => 'string'],
        ]);
        $this->writeCsv($this->tmpDir.'/products/data.csv',
            ['id', 'name', 'version'],
            [
                [1, 'Shared A', ''],         // null version — always loaded
                [2, 'Shared B', ''],         // null version — always loaded
                [3, 'Versioned', 'v1.0.0'],  // current — loaded
                [4, 'Future',    'v2.0.0'],  // future — skipped
            ],
        );

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act
        $records = iterator_to_array($loader->load(), false);

        // Assert — null rows + current loaded; future skipped
        $this->assertCount(3, $records);
        $names = array_column($records, 'name');
        $this->assertSame(['Shared A', 'Shared B', 'Versioned'], $names);
    }

    public function test_active_version_is_the_latest_activated_one(): void
    {
        // Arrange — v1.1.0 is the active version
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'name' => 'string', 'version' => 'string'],
        ]);
        $this->writeCsv($this->tmpDir.'/products/data.csv',
            ['id', 'name', 'version'],
            [
                [1, 'Old Widget', 'v1.0.0'],   // past — loaded
                [2, 'New Widget', 'v1.1.0'],   // current — loaded
                [3, 'Next',       'v2.0.0'],   // future — skipped
            ],
        );

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.1.0'),
        );

        // Act
        $records = iterator_to_array($loader->load(), false);

        // Assert — v1.0.0 (past) + v1.1.0 (current) loaded
        $this->assertCount(2, $records);
        $names = array_column($records, 'name');
        $this->assertSame(['Old Widget', 'New Widget'], $names);
    }

    // =========================================================================
    // Type casting
    // =========================================================================

    public function test_casts_types_according_to_defines(): void
    {
        // Arrange
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => [
                'id' => 'int',
                'price' => 'float',
                'active' => 'bool',
                'name' => 'string',
                'version' => 'string',
            ],
        ]);
        $this->writeCsv($this->tmpDir.'/products/data.csv',
            ['id', 'price', 'active', 'name', 'version'],
            [['1', '9.99', '1', 'Widget', 'v1.0.0']],
        );

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act
        $record = iterator_to_array($loader->load(), false)[0];

        // Assert
        $this->assertSame(1, $record['id']);
        $this->assertSame(9.99, $record['price']);
        $this->assertTrue($record['active']);
        $this->assertSame('Widget', $record['name']);
    }

    public function test_empty_field_becomes_null(): void
    {
        // Arrange
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'note' => 'string', 'version' => 'string'],
        ]);
        $this->writeCsv($this->tmpDir.'/products/data.csv',
            ['id', 'note', 'version'],
            [[1, '', 'v1.0.0']],
        );

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act
        $record = iterator_to_array($loader->load(), false)[0];

        // Assert
        $this->assertNull($record['note'], 'Empty CSV field should become null');
    }

    // =========================================================================
    // Edge cases
    // =========================================================================

    public function test_yields_nothing_when_no_version_is_active(): void
    {
        // Arrange — version starts in the future
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2025-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'version' => 'string'],
        ]);

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver(null),
        );

        // Act / Assert
        $this->assertCount(0, iterator_to_array($loader->load(), false));
    }

    public function test_yields_nothing_when_data_csv_is_missing(): void
    {
        // Arrange — version resolved but data.csv does not exist
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int'],
        ]);
        // data.csv intentionally not created

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act / Assert
        $this->assertCount(0, iterator_to_array($loader->load(), false));
    }

    public function test_yields_nothing_when_version_column_is_absent(): void
    {
        // Arrange — data.csv has no version column
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int'],
        ]);
        $this->writeCsv($this->tmpDir.'/products/data.csv',
            ['id', 'name'],   // no version column
            [[1, 'Widget']],
        );

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act / Assert — version column required
        $this->assertCount(0, iterator_to_array($loader->load(), false));
    }

    // =========================================================================
    // indexes()
    // =========================================================================

    public function test_indexes_loads_from_table_yaml(): void
    {
        // Arrange
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'name' => 'string', 'code' => 'string'],
            'indexes' => [
                ['columns' => ['name'], 'unique' => false],
                ['columns' => ['code'], 'unique' => false],
            ],
        ]);

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act
        $indexes = $loader->indexes();

        // Assert — both indexes loaded from table.yaml
        $this->assertCount(2, $indexes, 'indexes() should return 2 definitions from table.yaml');
        $this->assertSame(['name'], $indexes[0]['columns'], 'First index should be on name column');
        $this->assertFalse($indexes[0]['unique'], 'name index should not be unique');
        $this->assertSame(['code'], $indexes[1]['columns'], 'Second index should be on code column');
    }

    public function test_indexes_yaml_with_composite_columns(): void
    {
        // Arrange
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'country' => 'string', 'type' => 'string'],
            'indexes' => [
                ['columns' => ['country', 'type'], 'unique' => false],
            ],
        ]);

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act
        $indexes = $loader->indexes();

        // Assert — composite index columns are read as list
        $this->assertCount(1, $indexes, 'Should have one composite index');
        $this->assertSame(
            ['country', 'type'],
            $indexes[0]['columns'],
            'Composite index columns should be a list',
        );
        $this->assertFalse($indexes[0]['unique'], 'Composite index should not be unique');
    }

    public function test_indexes_yaml_with_unique_index(): void
    {
        // Arrange
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'email' => 'string'],
            'indexes' => [
                ['columns' => ['email'], 'unique' => true],
            ],
        ]);

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act
        $indexes = $loader->indexes();

        // Assert — unique=true is correctly parsed
        $this->assertCount(1, $indexes, 'Should have one unique index');
        $this->assertTrue($indexes[0]['unique'], 'unique: true in YAML should result in unique:true');
    }

    public function test_indexes_returns_empty_when_no_yaml(): void
    {
        // Arrange — no table.yaml in directory
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        // table.yaml intentionally not created

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act
        $indexes = $loader->indexes();

        // Assert
        $this->assertSame([], $indexes, 'indexes() should return empty array when table.yaml is absent');
    }

    public function test_indexes_yaml_is_read_only_once_per_instance(): void
    {
        // Arrange
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'name' => 'string'],
            'indexes' => [
                ['columns' => ['name'], 'unique' => false],
            ],
        ]);

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act — call twice, then overwrite the file to verify result is cached
        $first = $loader->indexes();
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'modified' => 'string'],
            'indexes' => [
                ['columns' => ['modified'], 'unique' => true],
            ],
        ]);
        $second = $loader->indexes();

        // Assert — second call returns cached result, not re-read from disk
        $this->assertSame(
            $first,
            $second,
            'indexes() should return cached result without re-reading the file',
        );
        $this->assertSame(['name'], $first[0]['columns'], 'Should reflect original YAML, not modified version');
    }

    // =========================================================================
    // primaryKey()
    // =========================================================================

    public function test_primary_key_defaults_to_id_when_not_specified(): void
    {
        // Arrange — table.yaml without primary_key field
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'name' => 'string'],
        ]);

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act / Assert
        $this->assertSame('id', $loader->primaryKey(), 'primaryKey() should default to "id" when not specified in table.yaml');
    }

    public function test_primary_key_reads_from_table_yaml(): void
    {
        // Arrange — table.yaml with explicit primary_key
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'primary_key' => 'code',
            'columns' => ['code' => 'string', 'name' => 'string'],
        ]);

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act / Assert
        $this->assertSame('code', $loader->primaryKey(), 'primaryKey() should return the value from primary_key in table.yaml');
    }

    public function test_primary_key_defaults_to_id_when_no_yaml(): void
    {
        // Arrange — no table.yaml
        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act / Assert
        $this->assertSame('id', $loader->primaryKey(), 'primaryKey() should default to "id" when table.yaml is absent');
    }

    // =========================================================================
    // General
    // =========================================================================

    public function test_load_is_a_generator(): void
    {
        // Arrange
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);
        $this->writeYaml($this->tmpDir.'/products/table.yaml', [
            'columns' => ['id' => 'int', 'version' => 'string'],
        ]);
        $this->writeCsv($this->tmpDir.'/products/data.csv',
            ['id', 'version'],
            [[1, 'v1.0.0']],
        );

        $loader = new CsvLoader(
            tableDirectory: $this->tmpDir.'/products',
            resolver: $this->makeResolver('v1.0.0'),
        );

        // Act / Assert
        $this->assertInstanceOf(\Generator::class, $loader->load());
    }
}
