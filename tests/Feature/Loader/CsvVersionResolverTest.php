<?php

declare(strict_types=1);

namespace Kura\Tests\Feature\Loader;

use Kura\Loader\CsvVersionResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests (AAA format) for CsvVersionResolver.
 *
 * versions.csv format:  id,version,activated_at
 * loadAll() returns all rows without filtering — filtering is done by CachedVersionResolver.
 */
class CsvVersionResolverTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/kura_version_test_'.uniqid();
        mkdir($this->tmpDir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->tmpDir.'/*') ?: []);
        rmdir($this->tmpDir);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /** @param list<array{id: int, version: string, activated_at: string}> $rows */
    private function writeVersionsCsv(array $rows): void
    {
        $path = $this->tmpDir.'/versions.csv';
        $fp = fopen($path, 'w');
        $this->assertNotFalse($fp, 'テスト用の CSV ファイルを書き込み用に開けること');
        fputcsv($fp, ['id', 'version', 'activated_at'], escape: '');
        foreach ($rows as $row) {
            fputcsv($fp, [$row['id'], $row['version'], $row['activated_at']], escape: '');
        }
        fclose($fp);
    }

    private function resolver(): CsvVersionResolver
    {
        return new CsvVersionResolver($this->tmpDir.'/versions.csv');
    }

    // =========================================================================
    // loadAll
    // =========================================================================

    #[Test]
    public function returns_all_rows(): void
    {
        // Given
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
            ['id' => 2, 'version' => 'v1.1.0', 'activated_at' => '2024-03-01 00:00:00'],
            ['id' => 3, 'version' => 'v2.0.0', 'activated_at' => '2024-07-01 00:00:00'],
        ]);

        // When
        $rows = $this->resolver()->loadAll();

        // Then — all rows returned regardless of activated_at
        $this->assertCount(3, $rows, 'Should return all 3 rows without filtering');
        $this->assertSame('v1.0.0', $rows[0]['version'], 'First row version should match');
        $this->assertSame('v2.0.0', $rows[2]['version'], 'Third row version should match');
    }

    #[Test]
    public function rows_contain_version_and_activated_at_keys(): void
    {
        // Given
        $this->writeVersionsCsv([
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
        ]);

        // When
        $rows = $this->resolver()->loadAll();

        // Then
        $this->assertArrayHasKey('version', $rows[0], 'Each row should have a version key');
        $this->assertArrayHasKey('activated_at', $rows[0], 'Each row should have an activated_at key');
        $this->assertSame('v1.0.0', $rows[0]['version'], 'version value should match');
        $this->assertSame('2024-01-01 00:00:00', $rows[0]['activated_at'], 'activated_at value should match');
    }

    #[Test]
    public function returns_empty_array_for_header_only_csv(): void
    {
        // Given — header only, no data rows
        $this->writeVersionsCsv([]);

        // When
        $rows = $this->resolver()->loadAll();

        // Then
        $this->assertSame([], $rows, 'Should return empty array when CSV has no data rows');
    }

    #[Test]
    public function returns_empty_array_when_file_does_not_exist(): void
    {
        // Given — resolver pointing at non-existent file
        $resolver = new CsvVersionResolver($this->tmpDir.'/nonexistent.csv');

        // When
        $rows = $resolver->loadAll();

        // Then
        $this->assertSame([], $rows, 'Should return empty array when file is missing');
    }

    #[Test]
    public function rows_preserve_file_order(): void
    {
        // Given — rows stored in reverse id order
        $this->writeVersionsCsv([
            ['id' => 3, 'version' => 'v2.0.0', 'activated_at' => '2024-09-01 00:00:00'],
            ['id' => 1, 'version' => 'v1.0.0', 'activated_at' => '2024-01-01 00:00:00'],
            ['id' => 2, 'version' => 'v1.1.0', 'activated_at' => '2024-04-01 00:00:00'],
        ]);

        // When
        $rows = $this->resolver()->loadAll();

        // Then — file order preserved, no sorting
        $this->assertSame('v2.0.0', $rows[0]['version'], 'First row in file order');
        $this->assertSame('v1.0.0', $rows[1]['version'], 'Second row in file order');
        $this->assertSame('v1.1.0', $rows[2]['version'], 'Third row in file order');
    }
}
