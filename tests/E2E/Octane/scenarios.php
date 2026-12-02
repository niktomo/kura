<?php

declare(strict_types=1);

/*
 * End-to-end scenarios of Kura under Laravel Octane, checked from outside over HTTP against the
 * server run.sh started on 127.0.0.1:8000 with several workers.
 *
 *   php scenarios.php rebuild-command   kura:rebuild, then a version requested from the warm endpoint
 *   php scenarios.php self-healing      a page on a table without cache
 *
 * RoadRunner starts every worker as its own process, so each worker has its own APCu:
 *
 *   php scenarios.php rebuild-command-per-worker
 *   php scenarios.php self-healing-per-worker
 *
 * Exits with 1 when a check fails.
 */

const BASE_URL = 'http://127.0.0.1:8000';
const TOKEN = 'e2e-token';
const CONCURRENT_REQUESTS = 32;

final class Checks
{
    public static int $failures = 0;

    public static function that(bool $passed, string $expectation): void
    {
        echo ($passed ? '  PASS ' : '  FAIL ').$expectation.PHP_EOL;
        self::$failures += $passed ? 0 : 1;
    }
}

/**
 * @return array<string, mixed>
 */
function decode(string $body): array
{
    $decoded = json_decode($body, true);

    return is_array($decoded) ? $decoded : ['unexpected body' => $body];
}

/**
 * @param  'GET'|'POST'  $method
 * @return array{status: int, body: array<string, mixed>}
 */
function request(string $method, string $path): array
{
    $handle = curl_init(BASE_URL.$path) ?: throw new RuntimeException('curl_init failed');
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer '.TOKEN],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    $body = curl_exec($handle);

    return ['status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => decode(is_string($body) ? $body : '')];
}

/**
 * Sends the same GET request many times at once, on separate connections, so that several
 * workers answer.
 *
 * @return list<array<string, mixed>>
 */
function getConcurrently(string $path): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach (range(1, CONCURRENT_REQUESTS) as $ignored) {
        $handle = curl_init(BASE_URL.$path) ?: throw new RuntimeException('curl_init failed');
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true, CURLOPT_TIMEOUT => 30]);
        curl_multi_add_handle($multi, $handle);
        $handles[] = $handle;
    }

    do {
        $status = curl_multi_exec($multi, $running);
        curl_multi_select($multi);
    } while ($running > 0 && $status === CURLM_OK);

    $responses = [];
    foreach ($handles as $handle) {
        $responses[] = decode((string) curl_multi_getcontent($handle));
        curl_multi_remove_handle($multi, $handle);
    }
    curl_multi_close($multi);

    return $responses;
}

/**
 * @param  list<array<string, mixed>>  $responses
 * @return list<mixed>
 */
function values(array $responses, string $key): array
{
    return array_values(array_unique(array_map(static fn (array $response): mixed => $response[$key] ?? null, $responses), SORT_REGULAR));
}

function rebuildCommand(): void
{
    echo 'kura:rebuild warms the server for every worker'.PHP_EOL;

    // Given: the server has no cache yet
    Checks::that(values(getConcurrently('/probe'), 'cached') === [false], 'before kura:rebuild, no worker sees the stations cache');

    // When: kura:rebuild runs on the command line of the same machine
    exec('php artisan kura:rebuild 2>&1', $output, $exitCode);

    // Then: the command succeeds, and every worker sees the cache it had the server build
    Checks::that($exitCode === 0 && str_contains(implode("\n", $output), 'All tables warmed.'), 'kura:rebuild succeeds: '.implode(' | ', $output));
    $probes = getConcurrently('/probe');
    Checks::that(count(values($probes, 'worker')) >= 2, sprintf('the requests reached several workers (%d)', count(values($probes, 'worker'))));
    Checks::that(values($probes, 'cached') === [true], 'every worker sees the cache: '.json_encode(values($probes, 'cached')));
}

function rebuildCommandPerWorker(): void
{
    echo 'kura:rebuild warms only the worker that answers it (each worker has its own APCu)'.PHP_EOL;

    // Given: the server has no cache yet
    Checks::that(values(getConcurrently('/probe'), 'cached') === [false], 'before kura:rebuild, no worker sees the stations cache');

    // When: kura:rebuild runs on the command line of the same machine
    exec('php artisan kura:rebuild 2>&1', $output, $exitCode);

    // Then: the command succeeds, and only the worker that answered it has the cache
    Checks::that($exitCode === 0 && str_contains(implode("\n", $output), 'All tables warmed.'), 'kura:rebuild succeeds: '.implode(' | ', $output));
    $probes = getConcurrently('/probe');
    Checks::that(count(values($probes, 'worker')) >= 2, sprintf('the requests reached several workers (%d)', count(values($probes, 'worker'))));
    Checks::that(values($probes, 'cached') === [false, true], 'one worker has the cache, the others do not: '.json_encode(values($probes, 'cached')));
}

function versionOverride(): void
{
    echo 'a version requested from the warm endpoint does not stay with the worker'.PHP_EOL;

    // When: the warm endpoint rebuilds stations for v2.0.0, then pages read stations
    $warm = request('POST', '/kura/warm?tables=stations&version=v2.0.0');
    $pages = getConcurrently('/stations');

    // Then: every worker, also the one that served the warm request, reads the current version
    Checks::that($warm['status'] === 200, 'the warm endpoint rebuilds stations for v2.0.0: '.json_encode($warm));
    Checks::that(count(values($pages, 'worker')) >= 2, sprintf('the pages reached several workers (%d)', count(values($pages, 'worker'))));
    Checks::that(values($pages, 'version') === ['v1.0.0'], 'every page reads v1.0.0: '.json_encode(values($pages, 'version')));
    Checks::that(values($pages, 'count') === [3], 'every page reads the 3 stations: '.json_encode(values($pages, 'count')));
}

function selfHealing(): void
{
    echo 'a page on a table without cache has the cache built for every worker ('.getenv('KURA_REBUILD_STRATEGY').')'.PHP_EOL;

    // Given: the server has no cache yet
    Checks::that(values(getConcurrently('/probe'), 'cached') === [false], 'before the page, no worker sees the stations cache');

    // When: one page reads stations
    $page = request('GET', '/stations');
    sleep(1); // after_response rebuilds once the response is sent

    // Then: the page is answered, and every worker sees the cache it had built
    Checks::that($page['status'] === 200 && ($page['body']['count'] ?? null) === 3, 'the page reads the 3 stations: '.json_encode($page));
    $probes = getConcurrently('/probe');
    Checks::that(count(values($probes, 'worker')) >= 2, sprintf('the requests reached several workers (%d)', count(values($probes, 'worker'))));
    Checks::that(values($probes, 'cached') === [true], 'every worker sees the cache: '.json_encode(values($probes, 'cached')));
}

function selfHealingPerWorker(): void
{
    echo 'every worker answers correctly and builds its own cache ('.getenv('KURA_REBUILD_STRATEGY').', each worker has its own APCu)'.PHP_EOL;

    // Given: the server has no cache yet
    Checks::that(values(getConcurrently('/probe'), 'cached') === [false], 'before the pages, no worker sees the stations cache');

    // When: one page reads stations, then many pages at once
    $first = request('GET', '/stations');
    sleep(1); // after_response rebuilds once the response is sent
    $afterFirst = getConcurrently('/probe');
    $pages = getConcurrently('/stations');
    sleep(1);

    // Then: every page is answered correctly, and each worker built its own cache with its first page
    Checks::that($first['status'] === 200 && ($first['body']['count'] ?? null) === 3, 'the first page reads the 3 stations: '.json_encode($first));
    Checks::that(values($afterFirst, 'cached') === [false, true], 'after the first page, only its worker has the cache: '.json_encode(values($afterFirst, 'cached')));
    Checks::that(count(values($pages, 'worker')) >= 2, sprintf('the pages reached several workers (%d)', count(values($pages, 'worker'))));
    Checks::that(values($pages, 'count') === [3], 'every page reads the 3 stations: '.json_encode(values($pages, 'count')));
    Checks::that(values(getConcurrently('/probe'), 'cached') === [true], 'every worker that served a page has its own cache');
}

$scenario = match ($argv[1] ?? '') {
    'rebuild-command' => static function (): void {
        rebuildCommand();
        versionOverride();
    },
    'self-healing' => selfHealing(...),
    'rebuild-command-per-worker' => static function (): void {
        rebuildCommandPerWorker();
        versionOverride();
    },
    'self-healing-per-worker' => selfHealingPerWorker(...),
    default => throw new InvalidArgumentException('Usage: php scenarios.php rebuild-command|self-healing|rebuild-command-per-worker|self-healing-per-worker'),
};
$scenario();

exit(Checks::$failures > 0 ? 1 : 0);
