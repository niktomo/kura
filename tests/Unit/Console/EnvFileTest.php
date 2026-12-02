<?php

declare(strict_types=1);

namespace Kura\Tests\Unit\Console;

use Kura\Console\EnvFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class EnvFileTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function contents(): iterable
    {
        yield '空のファイル' => ['', "KURA_WARM_TOKEN=new\n"];
        yield '末尾に改行あり' => ["APP_NAME=Kura\n", "APP_NAME=Kura\nKURA_WARM_TOKEN=new\n"];
        yield '末尾に改行なし' => ['APP_NAME=Kura', "APP_NAME=Kura\nKURA_WARM_TOKEN=new\n"];
        yield '既存のトークン行を置き換える' => ["A=1\nKURA_WARM_TOKEN=old\nB=2\n", "A=1\nKURA_WARM_TOKEN=new\nB=2\n"];
        yield '空のトークン行を置き換える' => ["KURA_WARM_TOKEN=\n", "KURA_WARM_TOKEN=new\n"];
        yield 'コメント行は有効な行とみなさない' => ["# KURA_WARM_TOKEN=old\n", "# KURA_WARM_TOKEN=old\nKURA_WARM_TOKEN=new\n"];
        yield '別のキーの一部は有効な行とみなさない' => ["OLD_KURA_WARM_TOKEN=old\n", "OLD_KURA_WARM_TOKEN=old\nKURA_WARM_TOKEN=new\n"];
    }

    #[Test]
    #[DataProvider('contents')]
    public function with_token_sets_exactly_one_active_token_line(string $content, string $expected): void
    {
        // Act
        $updated = EnvFile::withToken($content, 'new');

        // Assert
        $this->assertSame($expected, $updated, '有効な KURA_WARM_TOKEN 行だけを置き換え、無ければ 1 行追加し、ほかの行は変えないこと');
    }
}
