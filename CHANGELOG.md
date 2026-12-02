# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

[Unreleased]: https://github.com/niktomo/kura/compare/v0.9.2...0.9.x
[0.9.2]: https://github.com/niktomo/kura/compare/v0.9.1...v0.9.2
[0.9.1]: https://github.com/niktomo/kura/compare/v0.9.0...v0.9.1
[0.9.0]: https://github.com/niktomo/kura/releases/tag/v0.9.0
