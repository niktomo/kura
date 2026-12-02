<?php

declare(strict_types=1);

namespace Kura\Console;

use Illuminate\Console\Command;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use Kura\KuraConfig;

class TokenCommand extends Command
{
    protected $signature = 'kura:token
        {--show   : Display the current token without generating a new one}
        {--force  : Overwrite the existing token without confirmation}';

    protected $description = 'Generate a secure Bearer token for the Kura warm endpoint';

    public function handle(KuraConfig $config, Application $app): int
    {
        $current = $config->nullableString('kura.warm.token') ?? '';

        if ($this->option('show')) {
            if ($current === '') {
                $this->warn('KURA_WARM_TOKEN is not set.');
            } else {
                $this->line($current);
            }

            return self::SUCCESS;
        }

        if ($current !== '' && ! $this->option('force') && ! $this->confirm('KURA_WARM_TOKEN is already set. Overwrite?')) {
            $this->info('Aborted. Existing token kept.');

            return self::SUCCESS;
        }

        $token = Str::random(64);

        if ($this->writeToEnv($app->environmentFilePath(), $token)) {
            $this->info('Token written to .env');
        } else {
            $this->warn('.env not found. Set this manually:');
        }

        $this->line('');
        $this->line("KURA_WARM_TOKEN={$token}");
        $this->line('');

        return self::SUCCESS;
    }

    private function writeToEnv(string $envPath, string $token): bool
    {
        if (! file_exists($envPath)) {
            return false;
        }

        $contents = file_get_contents($envPath);

        if ($contents === false) {
            return false;
        }

        return file_put_contents($envPath, EnvFile::withToken($contents, $token)) !== false;
    }
}
