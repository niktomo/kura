<?php

declare(strict_types=1);

namespace Kura\Support;

/**
 * Joins the values of several columns into one lookup key, for composite indexes and
 * row-value IN conditions.
 *
 * Values are joined with '|'. A '\' or '|' inside a value is escaped with '\', so two
 * different value lists never share a key — ['x|y', 'z'] and ['x', 'y|z'] stay apart.
 * Values without either character give the same 'a|b' key as before the escaping.
 */
final class CompositeKey
{
    /**
     * @param  array<mixed>  $values
     */
    public static function of(array $values): string
    {
        return implode('|', array_map(
            static fn (mixed $value): string => strtr((string) $value, ['\\' => '\\\\', '|' => '\\|']),
            $values,
        ));
    }
}
