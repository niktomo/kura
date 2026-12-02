<?php

declare(strict_types=1);

namespace Kura;

use Illuminate\Contracts\Config\Repository;

/**
 * Typed access to the kura.* configuration.
 *
 * Every value is checked before use, so a value of the wrong type fails with
 * the key in the message instead of being coerced or raising a TypeError
 * further down. Integers also accept digit-only strings, because env()
 * always returns strings.
 */
final readonly class KuraConfig
{
    public function __construct(
        private Repository $config,
    ) {}

    public function string(string $key, string $default): string
    {
        return self::toString($this->config->get($key, $default), $key);
    }

    public function nullableString(string $key): ?string
    {
        $value = $this->config->get($key);
        if ($value === null || is_string($value)) {
            return $value;
        }

        throw self::invalid($key, 'a string or null', $value);
    }

    public function integer(string $key, int $default): int
    {
        return self::toInt($this->config->get($key, $default), $key);
    }

    public function boolean(string $key, bool $default): bool
    {
        $value = $this->config->get($key, $default);
        $bool = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return $bool ?? throw self::invalid($key, 'a boolean', $value);
    }

    /**
     * @return array{pks?: int, record?: int, index?: int, pks_jitter?: int}
     */
    public function ttl(string $key): array
    {
        return self::toTtl($this->config->get($key, []), $key);
    }

    /**
     * @return array<string, array{ttl?: array{pks?: int, record?: int, index?: int, pks_jitter?: int}}>
     */
    public function tableTtls(): array
    {
        $ttls = [];
        foreach ($this->tables() as $table => $settings) {
            $ttls[$table] = isset($settings['ttl'])
                ? ['ttl' => self::toTtl($settings['ttl'], "kura.tables.{$table}.ttl")]
                : [];
        }

        return $ttls;
    }

    /**
     * @return array<string, string>
     */
    public function primaryKeyOverrides(): array
    {
        $primaryKeys = [];
        foreach ($this->tables() as $table => $settings) {
            if (isset($settings['primary_key'])) {
                $primaryKeys[$table] = self::toString($settings['primary_key'], "kura.tables.{$table}.primary_key");
            }
        }

        return $primaryKeys;
    }

    /**
     * @return (\Closure(CacheRepository): void)|null
     */
    public function rebuildCallback(): ?\Closure
    {
        $callback = $this->config->get('kura.rebuild.callback');
        if ($callback === null) {
            return null;
        }
        if (! is_callable($callback)) {
            throw self::invalid('kura.rebuild.callback', 'a callable or null', $callback);
        }

        return static function (CacheRepository $repository) use ($callback): void {
            $callback($repository);
        };
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function tables(): array
    {
        $tables = $this->config->get('kura.tables', []);
        if (! is_array($tables)) {
            throw self::invalid('kura.tables', 'an array', $tables);
        }

        $result = [];
        foreach ($tables as $table => $settings) {
            if (! is_array($settings)) {
                throw self::invalid("kura.tables.{$table}", 'an array', $settings);
            }
            $result[(string) $table] = $settings;
        }

        return $result;
    }

    /**
     * @return array{pks?: int, record?: int, index?: int, pks_jitter?: int}
     */
    private static function toTtl(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw self::invalid($key, 'an array', $value);
        }

        $ttl = [];
        if (isset($value['pks'])) {
            $ttl['pks'] = self::toInt($value['pks'], "{$key}.pks");
        }
        if (isset($value['record'])) {
            $ttl['record'] = self::toInt($value['record'], "{$key}.record");
        }
        if (isset($value['index'])) {
            $ttl['index'] = self::toInt($value['index'], "{$key}.index");
        }
        if (isset($value['pks_jitter'])) {
            $ttl['pks_jitter'] = self::toInt($value['pks_jitter'], "{$key}.pks_jitter");
        }

        return $ttl;
    }

    private static function toString(mixed $value, string $key): string
    {
        return is_string($value) ? $value : throw self::invalid($key, 'a string', $value);
    }

    private static function toInt(mixed $value, string $key): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?\d+\z/', $value) === 1) {
            return (int) $value;
        }

        throw self::invalid($key, 'an integer', $value);
    }

    private static function invalid(string $key, string $expected, mixed $value): \InvalidArgumentException
    {
        return new \InvalidArgumentException(
            sprintf('Configuration value for key [%s] must be %s, %s given.', $key, $expected, get_debug_type($value)),
        );
    }
}
