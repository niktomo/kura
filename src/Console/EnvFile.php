<?php

declare(strict_types=1);

namespace Kura\Console;

/**
 * Rewrites the KURA_WARM_TOKEN line of a .env file's contents.
 */
final class EnvFile
{
    private const string LINE_PATTERN = '/^KURA_WARM_TOKEN=.*$/m';

    /**
     * Returns $content with KURA_WARM_TOKEN set to $token: an active line is
     * replaced, otherwise one line is appended. Commented-out lines and other
     * keys that merely contain the name are left untouched.
     */
    public static function withToken(string $content, string $token): string
    {
        $line = 'KURA_WARM_TOKEN='.$token;

        if (preg_match(self::LINE_PATTERN, $content) === 1) {
            return preg_replace_callback(self::LINE_PATTERN, static fn (): string => $line, $content)
                ?? throw new \RuntimeException('Failed to update KURA_WARM_TOKEN.');
        }

        $separator = ($content === '' || str_ends_with($content, "\n")) ? '' : "\n";

        return $content.$separator.$line."\n";
    }
}
