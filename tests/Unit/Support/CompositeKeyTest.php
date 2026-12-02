<?php

declare(strict_types=1);

namespace Kura\Tests\Unit\Support;

use Kura\Support\CompositeKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CompositeKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{list<mixed>, list<mixed>}>
     */
    public static function differentValueLists(): iterable
    {
        yield 'separator moved between values' => [['x|y', 'z'], ['x', 'y|z']];
        yield 'separator versus two values' => [['a|b'], ['a', 'b']];
        yield 'backslash before the separator' => [['a\\', 'b'], ['a\\|b']];
        yield 'escaped-looking text' => [['a\\|b'], ['a|b']];
        yield 'empty values' => [['', ''], ['|']];
    }

    /**
     * @param  list<mixed>  $first
     * @param  list<mixed>  $second
     */
    #[Test]
    #[DataProvider('differentValueLists')]
    public function different_value_lists_never_share_a_key(array $first, array $second): void
    {
        // Act
        $firstKey = CompositeKey::of($first);
        $secondKey = CompositeKey::of($second);

        // Assert
        $this->assertNotSame($firstKey, $secondKey, 'Different value lists must give different keys');
    }

    #[Test]
    public function values_without_separator_or_backslash_keep_the_joined_form(): void
    {
        // Act
        $key = CompositeKey::of(['JP', 1, 2.5]);

        // Assert
        $this->assertSame('JP|1|2.5', $key, 'Plain values must give the same key as before, so existing caches stay valid');
    }
}
