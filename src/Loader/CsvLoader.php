<?php

declare(strict_types=1);

namespace Kura\Loader;

use Kura\Contracts\VersionResolverInterface;

/**
 * Loads records from a single data.csv file with version-based filtering.
 *
 * Directory layout:
 *   {tableDirectory}/
 *     data.csv      — all rows with a 'version' column
 *     table.yaml    — column types, index definitions, and primary key
 *
 * Loading rule:
 *   version IS NULL (empty)  → always loaded (shared across all versions)
 *   version <= activeVersion → loaded (current and past version rows)
 *   version > activeVersion  → skipped (future version rows not yet active)
 *
 * Supported column types: int, float, bool, string (default)
 */
final readonly class CsvLoader implements LoaderInterface
{
    private TableDefinitionReader $definitions;

    public function __construct(
        private string $tableDirectory,
        private VersionResolverInterface $resolver,
        private string $versionColumn = 'version',
    ) {
        $this->definitions = new TableDefinitionReader($tableDirectory);
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    #[\Override]
    public function load(): \Generator
    {
        $activeVersion = $this->resolver->resolve();
        if ($activeVersion === null) {
            return;
        }

        $dataFile = $this->tableDirectory.'/data.csv';
        if (! file_exists($dataFile)) {
            return;
        }

        $types = $this->definitions->columns();

        $fp = fopen($dataFile, 'r');
        if ($fp === false) {
            throw new \RuntimeException("Failed to open data file: {$dataFile}");
        }

        try {
            $headers = fgetcsv($fp, escape: '');
            if ($headers === false) {
                return;
            }

            $versionIndex = array_search($this->versionColumn, $headers, true);
            if ($versionIndex === false) {
                return;
            }

            $index = 0;
            while (($row = fgetcsv($fp, escape: '')) !== false) {
                $rowVersion = isset($row[$versionIndex]) && $row[$versionIndex] !== ''
                    ? $row[$versionIndex]
                    : null;

                // Skip rows whose version is set and greater than the active version
                if ($rowVersion !== null && version_compare($rowVersion, $activeVersion, '>')) {
                    continue;
                }

                $record = [];
                foreach ($headers as $i => $column) {
                    $value = isset($row[$i]) && $row[$i] !== '' ? $row[$i] : null;
                    $record[$column] = $this->cast($value, $types[$column] ?? 'string');
                }

                yield $index++ => $record;
            }
        } finally {
            fclose($fp);
        }
    }

    /** @return array<string, string> */
    #[\Override]
    public function columns(): array
    {
        return $this->definitions->columns();
    }

    /**
     * @return list<array{columns: list<string>, unique: bool}>
     */
    #[\Override]
    public function indexes(): array
    {
        return $this->definitions->indexes();
    }

    #[\Override]
    public function primaryKey(): string
    {
        return $this->definitions->primaryKey();
    }

    #[\Override]
    public function version(): string
    {
        return $this->resolver->resolve() ?? '';
    }

    private function cast(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => $value === '1' || $value === 'true',
            default => (string) $value,
        };
    }
}
