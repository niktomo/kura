# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed
- `benchmarks/benchmark.php` runs to the end again: since 0.11.0 it stopped at the paginate section with a `LogicException`, because it built the query builder without a paginator factory. CI now runs it on a small dataset (1,000 records, 5 iterations) so that it cannot break unnoticed. README (en/ja): index-accelerated queries are about 2–4× faster than a full scan, as the table shows (it said 3–5×).

### Changed
- The layer check runs on `deptrac/deptrac` 4 (`composer deptrac`, same rules in `deptrac.yaml`): `qossmic/deptrac`, which it ran on until now, was abandoned when the project moved there. The development dependency `phpmd/phpmd` and `phpmd.xml` are removed: no script or CI job ran them. Nothing changes for applications using Kura.

## [0.13.0] - 2026-12-02

### Added
- Laravel Octane is supported, and checked in CI on Swoole, FrankenPHP and RoadRunner by an end-to-end run of a Laravel application with Kura under `octane:start` (`tests/E2E/Octane`): a version set for one request does not carry over to the next, the workers read one shared cache, and `sync`, `after_response` and `kura:rebuild` build it. RoadRunner starts every worker as its own process, so each worker has its own APCu and its own cache: it works, but is not recommended (see the README). Swoole and RoadRunner need `apc.enable_cli=1`.

### Fixed
- `symfony/yaml` `^8.0` is allowed. Kura could not be installed in an application that already had symfony/yaml 8, such as one using Octane with RoadRunner (`spiral/roadrunner-cli`).

## [0.12.1] - 2026-12-02

### Fixed
- `composer.json` requires `laravel/framework` `^13.0`, the requirement the README states, instead of four `illuminate/*` components. Kura already needed the framework — the warm route, the HTTP client of `kura:rebuild`, the middleware that runs `after_response` rebuilds, `app_path()` / `config_path()` — but Composer let it be installed without it, and it then failed at runtime. Laravel applications are not affected.
- Docs: the 0.12.0 docs used Laravel Octane in examples (the warm URL port, `after_response`), as if it were supported. Octane is not yet supported (see the README's Requirements); the examples no longer name it, and the `after_response` description says so.

## [0.12.0] - 2026-12-02

APCu memory belongs to each web server's PHP processes. A queue worker, an artisan command or another server has its own APCu, so a cache built there is never seen by the web server that reads it. The cache is now always built in the web process that reads it.

### Fixed
- `rebuild.strategy = 'queue'` never filled the web server's cache: `RebuildCacheJob` rebuilt the table in the queue worker, so queries on that table kept falling back to the Loader, and every one of them queued another job. The strategy is removed (see below); use `after_response`.
- `kura:rebuild` built the cache in its own CLI process, whose APCu is never read by the web server and is gone when the command exits. It now asks the web server on the same machine to rebuild, through the warm endpoint.
- The rebuild started by a query on a table without cache (`sync`) ignored the configured TTLs (`kura.ttl`, per-table `ttl`, `lock_ttl`) and used the built-in defaults. It now uses them, like `kura:rebuild` and the warm endpoint.
- Docs: `queue` was called the recommended strategy for production. Also corrected: `kura:rebuild` takes table names as arguments (not `--table=`), and the response of the warm endpoint.

### Added
- `rebuild.strategy = 'after_response'`: the request that finds no cache is answered from the Loader, and the same process rebuilds the table after the response is sent (Laravel's `defer()`). Once per table per request, skipped if the cache was built in the meantime, and also after error responses. Needs Laravel's `InvokeDeferredCallbacks` middleware, which is in the default middleware since Laravel 11.
- `Kura\Http\Warm\WarmClientInterface` — how `kura:rebuild` reaches the web server. The default `HttpWarmClient` posts to the warm endpoint with the Bearer token, and fails with the status and body when the endpoint does not answer with success. Bind another implementation to reach the web server another way (e.g. FastCGI to php-fpm).
- `kura.warm.url` (`KURA_WARM_URL`) — the base URL `kura:rebuild` calls; defaults to `http://127.0.0.1`, the web server on the same machine. `APP_URL` is not used: through a load balancer it may reach another server.

### Removed (BREAKING)
- `rebuild.strategy = 'queue'`, `kura.rebuild.queue`, `Kura\Jobs\RebuildCacheJob`. Setting `queue` now throws `InvalidArgumentException` when `KuraManager` is resolved, naming `after_response` as the replacement.
- The queue mode of the warm endpoint (`202` with a `batch_id`), the status endpoint `GET /kura/warm/status/{batchId}`, `kura.warm.status_controller`, `Kura\Http\Controllers\WarmStatusController` and `Kura\Http\Batch\*`. The warm endpoint always rebuilds in the request; the `job_batches` table is no longer needed by Kura.

### Changed (BREAKING)
- `kura:rebuild` needs the warm endpoint: `kura.warm.enabled = true` and a `kura.warm.token`; otherwise it reports the missing setting and exits with 1. It no longer checks which tables are registered; the warm endpoint does, and the command prints its message. With several web servers, run it on each server. If the web server does not answer at `http://127.0.0.1` (another port, such as `http://127.0.0.1:8000` for Octane, or routing by host name), set `KURA_WARM_URL`.
- An unknown `rebuild.strategy` throws `InvalidArgumentException` instead of behaving as `sync`.
- `WarmController::__invoke()` takes `(Request, KuraManager)`; the `KuraConfig` argument is gone.
- **If you published the controllers** (`vendor:publish --tag=kura-controllers`), delete `app/Http/Controllers/Kura/WarmStatusController.php`, then re-publish `WarmController` with `--force` and re-apply your changes. The new stub is a thin subclass of Kura's controller, so later fixes reach it.

## [0.11.0] - 2026-12-02

### Changed (BREAKING)
- `paginate()` and `simplePaginate()` (on `ReferenceQueryBuilder`, `ReferenceQueryBuilderInterface` and the `Kura` facade) now declare Laravel's pagination interfaces as their return types: `Illuminate\Contracts\Pagination\LengthAwarePaginator` and `Illuminate\Contracts\Pagination\Paginator`. Inside Laravel the returned objects are still `Illuminate\Pagination\LengthAwarePaginator` / `Paginator`, so runtime behaviour is unchanged; only static analysis sees the narrower type. Methods outside the interfaces, such as `links()` (use `render()`), `through()` and `toArray()`, are no longer visible to static analysis.
- `ReferenceQueryBuilder` built by hand (not through `KuraManager`) needs a `paginators:` argument before `paginate()` / `simplePaginate()` can be called; without one they throw `LogicException` naming `PaginatorFactoryInterface`.

### Added
- `Kura\Contracts\PaginatorFactoryInterface` builds the paginators and resolves the current page. The service provider binds `Kura\Pagination\LaravelPaginatorFactory` (Laravel's paginators, current page and path from the request); bind another implementation in the container to change it. `KuraManager` and `ReferenceQueryBuilder` take it as an optional `paginators:` argument.

### Changed
- CI checks the layer boundary with deptrac (`composer deptrac`, rules in `deptrac.yaml`): the engine must not use Laravel's concrete classes (`Illuminate\Contracts` interfaces are allowed) or the classes that integrate with Laravel. Pagination was the only part of the engine that used them. README (en/ja) describes the boundary and the new extension point.

## [0.10.0] - 2026-12-02

Includes the fixes released in 0.9.2.

### Changed (BREAKING)
- Minimum PHP version raised from 8.2 to **8.3**. Users on PHP 8.2 should stay on `0.9.*`.
- **Laravel 11 and 12 support dropped**; `illuminate/*` is now `^13.0` (Laravel 13's own minimum is PHP 8.3). Laravel 11 is past its security-fix window — every 11.x release carries a security advisory, so Composer refuses to install it with default audit settings — and Laravel 12 is out of bug-fix support. Users on Laravel 11 / 12 should stay on `0.9.*`.
- Configuration values are type-checked. A `kura.*` value of the wrong type now throws `InvalidArgumentException` naming the key (for example `Configuration value for key [kura.lock_ttl] must be an integer, string given.`) instead of being coerced. Integers still accept digit-only strings such as those returned by `env()`, and booleans accept `0` / `1` / `'true'` / `'false'`.
- `KuraAuthMiddleware` receives `KuraConfig` through its constructor, and `WarmController::__invoke()` / `TokenCommand::handle()` take it as an extra parameter. The container injects it; code that constructs these classes by hand must pass it. The publishable `WarmController` stub is updated the same way.
- `CsvLoader`, `EloquentLoader`, `QueryBuilderLoader`, `CsvVersionResolver`, `DatabaseVersionResolver`, `IndexBuilder` and `IndexResolver` are now `final readonly class`. Constructors, public methods and behaviour are unchanged; dynamic properties can no longer be attached to their instances.

### Added
- `Kura\KuraConfig` — typed, validated access to the `kura.*` configuration.

### Fixed
- With `KURA_WARM_TOKEN=null` in `.env`, an authenticated warm request returned 500; a null token now counts as not configured (403).
- `POST /kura/warm?tables[]=…` returned 500; `version` and `tables` given as arrays now get a 422.
- `kura:token` only treats an active `KURA_WARM_TOKEN=` line as existing. A commented-out line or a key such as `OLD_KURA_WARM_TOKEN` made it report "Token written to .env" without writing anything. It also no longer inserts a blank line when appending.
- `CachedVersionResolver` checks the version rows it reads from APCu and reloads them from the source when they have another shape (for example, written by an older kura during a deploy). Such data used to end in a `TypeError`.
- The APCu rebuild lock is released only by the process that holds it. `acquireLock()` stores a random token and `releaseLock()` deletes the lock only while that token is still in place. Before, a rebuild that outlived `lock_ttl` deleted, when it finished, the lock another process had taken in the meantime, so a third process could start yet another rebuild. `StoreInterface` documents this contract, and the README and `config/kura.php` explain what happens when a rebuild outlives `lock_ttl`.
- `whereRowValuesIn()` and composite indexes joined column values with `|` without escaping, so a value containing `|` could match another tuple: the record `('x|y', 'z')` was returned for the tuple `('x', 'y|z')`, and a composite index returned it as a candidate. Values are now joined by `Kura\Support\CompositeKey`, which escapes `\` and `|`. Keys of values without either character are unchanged; if a composite-indexed column holds `|` or `\`, rebuild the cache after upgrading.

### Changed
- Every PHP file — `src/`, `tests/`, `config/`, the publishable `stubs/` and `examples/` — declares `strict_types=1`. Values from configuration, requests, console input, YAML, the database and APCu, which could reach typed calls without being coerced any more, are now checked first (see Fixed and BREAKING above).
- Pint now enforces `declare_strict_types` (it was explicitly disabled), so a file without the declaration fails `pint --test` in CI and `pint` adds it.
- Methods that implement an interface or override a parent method carry `#[\Override]`. PHPStan's `checkMissingOverrideMethodAttribute` is enabled so a missing attribute fails CI.
- PHPStan no longer pins `phpVersion: 80400`; it now reads the minimum version from `composer.json`, so syntax newer than the lowest supported PHP is reported.
- Modernised idioms: `??=`, first-class callables (`strval(...)`), `static fn` arrow functions, and `CacheProcessor::$rebuildDispatcher` is now `readonly`.
- CI matrix is now PHP 8.3 / 8.4 / 8.5 / 8.6 on Laravel 13 (Laravel 11 / 12 jobs removed); `orchestra/testbench` `^11.0`, `phpunit/phpunit` `^12.5|^13.0` (PHPUnit 13 needs PHP 8.4.1+, so the PHP 8.3 job runs PHPUnit 12.5), `actions/checkout@v5`. The PHP 8.6 job builds APCu from its master branch, since APCu 5.1.28 does not build on 8.6, and does not block until a release supports it.
- README (en/ja): requirements and badge updated to PHP 8.3+ (tested on 8.3–8.6), with a note that APCu 5.1.28 does not build on PHP 8.6 yet. The Benchmarks section gives the `docker compose` command that reproduces its figures.
- Inline `@var` annotations that only asserted the type of configuration, request, console, YAML, database or APCu values are replaced by checks; those on local accumulators are removed. Inline `@var` remains only on the where-clause arrays.
- Tests are split into `tests/Unit` (no external dependency) and `tests/Feature` (Testbench, database, files, APCu), as in the other niktomo packages. Unit tests check behaviour rather than declared types or internal properties, and feature tests cover wiring only: `KuraIntegrationTest` went from 36 tests to 3 because its per-operator cases duplicated unit tests. Every assertion states what it checks, `assert()` and inline `@var` are gone from the tests, and a few tests that could not fail for a broken implementation were tightened (`implode()` default glue with one record, `whereAll()` with no match only). New: `ApcuStoreTest` and `CachedVersionResolverApcuTest` against real APCu (skipped when unavailable), unit tests for the auth middleware, `KuraConfig` and `.env` rewriting, and feature tests for `kura:token`. The callback rebuild-strategy test built a `CacheProcessor` by hand and never read the configuration; it now sets `kura.rebuild.strategy = callback` and checks that the configured callable receives the table. The CSV auto-discovery tests set their configuration before boot instead of calling `boot()` a second time, remove their temporary directories even when an assertion fails, and are two scenarios instead of four. The lazy-subquery test counts calls, so it fails if the subquery runs when the query is built. Unit tests use `// Arrange` / `// Act` / `// Assert` and feature tests `// Given` / `// When` / `// Then`, and test methods use the `#[Test]` attribute instead of the `test_` prefix.

## [0.9.2] - 2026-12-02

### Fixed
- `whereRowValuesIn()` and composite indexes joined column values with `|` without escaping, so a value containing `|` could match another tuple: the record `('x|y', 'z')` was returned for the tuple `('x', 'y|z')`, and a composite index returned it as a candidate. Values are now joined by `Kura\Support\CompositeKey`, which escapes `\` and `|`. Keys of values without either character are unchanged; if a composite-indexed column holds `|` or `\`, rebuild the cache after upgrading.
- The APCu rebuild lock is released only by the process that holds it. `acquireLock()` stores a random token and `releaseLock()` deletes the lock only while that token is still in place. Before, a rebuild that outlived `lock_ttl` deleted, when it finished, the lock another process had taken in the meantime, so a third process could start yet another rebuild. `StoreInterface` documents this contract, and the README and `config/kura.php` explain what happens when a rebuild outlives `lock_ttl`.
- `POST /kura/warm?tables[]=…` returned 500; `version` and `tables` given as arrays now get a 422.
- With `KURA_WARM_TOKEN=null` in `.env`, every authenticated warm request returned 500, because `hash_equals()` received null. A null token now counts as not configured (403), like an empty one.
- `kura:token` only treats an active `KURA_WARM_TOKEN=` line as existing. A commented-out line or a key such as `OLD_KURA_WARM_TOKEN` made it report "Token written to .env" without writing anything. It also no longer inserts a blank line when appending.

### Changed
- CI also runs on the `0.9.x` maintenance branch. Every Laravel 11 release now has a security advisory, which Composer refuses to install by default; the Laravel 11 job sets `COMPOSER_NO_SECURITY_BLOCKING` to keep checking compatibility.

## [0.9.1] - 2026-03-29

### Changed
- `.gitattributes` excludes more development-only files from the distributed archive.
- Docs: added the v1.0 roadmap (`docs/todo-v1.0.md`), covering Octane support and version-resolver fixes.

## [0.9.0] - 2026-03-24

### Changed (BREAKING)
- Package renamed from `tomonori/kura` to **`niktomo/kura`**.
- Table definitions: `defines.csv` + `indexes.csv` are replaced by a single **`table.yaml`** declaring `primary_key`, `columns` and `indexes` (adds `symfony/yaml` `^6.0|^7.0`). `LoaderInterface` gains `primaryKey(): string`, so custom loaders must implement it.
- "ids" renamed to "pks" everywhere: APCu key suffix `:ids` → `:pks`; `StoreInterface::getIds()/putIds()` → `getPks()/putPks()`; `CacheRepository::ids()` → `pks()`; config `ttl.ids` → `ttl.pks` and `ttl.ids_jitter` → `ttl.pks_jitter`.
- Version resolution redesigned: version loaders implement `VersionsLoaderInterface` and return every row; `CachedVersionResolver` caches all rows in APCu and picks the active version with a PSR-20 clock at query time, caching the result for the rest of the request.

### Added
- Laravel 13 support, and PHP 8.2 / Laravel 11 support: requirements are PHP `^8.2` and `illuminate/*` `^11.0|^12.0|^13.0`.
- `rebuild.strategy = 'callback'` (previously undocumented and silently ignored); resolving the dispatcher throws `InvalidArgumentException` when no callable is configured.
- `Psr\Clock\ClockInterface` support with `SystemClock`, which uses `LARAVEL_START` as the request time when it is defined.
- `KuraManager::register()` accepts an optional `$primaryKey`, falling back to `$loader->primaryKey()`.
- `KuraManager::resetForRequest()`; when Laravel Octane is installed, its `RequestReceived` event resets per-request state. Octane is not yet officially supported.

### Changed
- `where` conditions are compiled into one closure per query (`WhereCompiler`); at 100K records this is 14–25% faster than evaluating each condition per record.
- Nested `where(Closure)` groups are resolved through indexes when every inner condition is indexed (`whereNot(Closure)` still scans).
- Docs: data-lifecycle constraints for deletions and schema changes, JIT + igbinary benchmark results and setup.

## [0.1.0] - 2026-03-20

Initial release.

### Added

#### Core

- `ReferenceQueryBuilder` — Laravel QueryBuilder-compatible fluent API (`where`, `orWhere`, `whereBetween`, `whereIn`, `orderBy`, `paginate`, `find`, `count`, `sum`, `avg`, `min`, `max`, etc.)
- `CacheProcessor` — Processor pattern; handles index resolution, predicate compilation, and record retrieval
- `CacheRepository` — Per-table APCu cache management with Self-Healing
- `KuraManager` — Central registry for table registration, queries, and rebuild
- `KuraServiceProvider` — Laravel service provider with auto-discovery support
- `Kura` Facade

#### Store layer

- `StoreInterface` — APCu abstraction (ids, record, index, composite index, lock)
- `ApcuStore` — Production APCu implementation (`apcu_store` everywhere; TTL extension on write)
- `ArrayStore` — In-memory implementation for tests

#### Loader layer

- `LoaderInterface` — Data source abstraction (`load`, `columns`, `indexes`, `version`)
- `CsvLoader` — CSV-based loader (`data.csv` + `defines.csv` + `indexes.csv`); CSV auto-discovery via `kura.csv.auto_discover`
- `EloquentLoader` — Eloquent model-based loader
- `QueryBuilderLoader` — Query builder-based loader

#### Version management

- `VersionResolverInterface` — Common interface for version resolution
- `DatabaseVersionResolver` — Resolves from DB `reference_versions` table
- `CsvVersionResolver` — Resolves from `versions.csv`
- `CachedVersionResolver` — Decorator; caches version via APCu + PHP var (default 5 min)

#### Index layer

- `IndexBuilder` — Builds sorted single-column indexes and composite index hashmaps at rebuild time
- `IndexResolver` — Resolves candidate IDs from indexes; supports AND/OR, partial AND resolution, composite index acceleration, and Cartesian product for `whereIn + AND equality`
- `BinarySearch` — Binary search on sorted `[[value, [ids]], ...]` for `=`, `>`, `>=`, `<`, `<=`, `BETWEEN`

#### Query extensions (Kura-specific, not in Laravel QueryBuilder)

- `whereRowValuesIn` / `whereRowValuesNotIn` — ROW constructor `(col1, col2) IN ((v1, v2), ...)` with composite index acceleration
- `whereValueBetween` / `whereValueNotBetween` — Scalar-in-range: `low <= scalar <= high`
- `whereNone` / `whereAll` / `whereAny` and their `or`-prefixed variants

#### Infrastructure

- `RecordCursor` — Generator-based cursor; streaming, sorted (index walk), and random traversal
- `WhereEvaluator` — Stateless where-condition evaluator (pure static)
- `RebuildCommand` (`kura:rebuild`) — Artisan command; supports `--table` and `--reference-version`
- `RebuildCacheJob` — Async cache rebuild job (configurable tries via `kura.rebuild.tries`)
- `WarmController` (`POST /kura/warm`) — HTTP endpoint for cache warming; `strategy=sync` or `strategy=queue` (Bus batch)
- `WarmStatusController` (`GET /kura/warm/status/{batchId}`) — Batch progress endpoint
- `KuraAuthMiddleware` — Bearer token auth for warm routes
- `TokenCommand` (`kura:token`) — Generates a secure warm token

#### Self-Healing

- `ids` key missing → full rebuild from Loader (non-blocking; dispatches `RebuildCacheJob`)
- `record` missing while present in `ids` → `CacheInconsistencyException` → full rebuild
- `index` / composite index key missing → `IndexInconsistencyException` → full rebuild + Loader fallback

#### Performance

- Index walk for `orderBy` on indexed columns — eliminates PHP sort; uses pre-sorted APCu index directly
- Composite index for multi-column AND equality — O(1) hashmap lookup vs full scan
- `whereIn` on indexed column — single APCu fetch + binary search for all values in memory
- Partial AND index resolution — skips non-indexable AND conditions rather than abandoning index use entirely
- `orderBy` double-fetch eliminated — `idsMap` passed to cursor for inline consistency check

[Unreleased]: https://github.com/niktomo/kura/compare/v0.13.0...HEAD
[0.13.0]: https://github.com/niktomo/kura/compare/v0.12.1...v0.13.0
[0.12.1]: https://github.com/niktomo/kura/compare/v0.12.0...v0.12.1
[0.12.0]: https://github.com/niktomo/kura/compare/v0.11.0...v0.12.0
[0.11.0]: https://github.com/niktomo/kura/compare/v0.10.0...v0.11.0
[0.10.0]: https://github.com/niktomo/kura/compare/v0.9.1...v0.10.0
[0.9.2]: https://github.com/niktomo/kura/compare/v0.9.1...v0.9.2
[0.9.1]: https://github.com/niktomo/kura/compare/v0.9.0...v0.9.1
[0.9.0]: https://github.com/niktomo/kura/releases/tag/v0.9.0
