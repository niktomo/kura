> Japanese version: [troubleshooting-ja.md](troubleshooting-ja.md)

# Troubleshooting

## APCu is not working

### Symptoms

- Cache is never built (always falls back to Loader)
- `apcu_store` / `apcu_fetch` return `false`
- Queries are slow (always hitting the DB/CSV)

### Causes and fixes

**1. APCu extension not installed**

```bash
php -m | grep apcu
```

If not listed:

```bash
pecl install apcu
```

Add to `php.ini`:

```ini
extension=apcu.so
```

**2. APCu disabled in CLI (`apc.enable_cli=0`)**

APCu is disabled in CLI by default. This affects code that uses APCu from the CLI, such as tests. `kura:rebuild` does not need it: it asks the web server to rebuild.

```ini
; php.ini or a dedicated ini file (e.g. /etc/php/8.x/cli/conf.d/20-apcu.ini)
apc.enable_cli=1
```

Verify:

```bash
php -r "var_dump(apcu_store('test', 1)); var_dump(apcu_fetch('test'));"
# bool(true) bool(true) — working
# bool(false) bool(false) — APCu disabled
```

**3. APCu not enabled for php-fpm / web server**

APCu is process-local. PHP-FPM workers each have their own APCu pool. `apc.enable_cli=1` only affects CLI; the web process uses a separate ini.

Check your FPM pool ini:

```bash
php-fpm -m | grep apcu
```

**4. Shared memory too small (`apc.shm_size`)**

Default is `32M`. Large datasets can exhaust it silently (new entries are not cached).

```ini
apc.shm_size=256M
```

Check current usage:

```bash
php -r "print_r(apcu_sma_info());"
# avail_mem close to 0 → increase shm_size
```

---

## Cache is not updated after data changes

Kura does not auto-detect data changes. Trigger a rebuild on each web server:

```bash
# Rebuild all tables
php artisan kura:rebuild

# Rebuild a specific table
php artisan kura:rebuild products
```

The command asks the web server to rebuild through the warm endpoint, so the endpoint must be enabled (see [Cache Warming](../README.md#cache-warming)). You can also call the endpoint directly:

```bash
curl -X POST http://127.0.0.1/kura/warm \
  -H "Authorization: Bearer YOUR_TOKEN"
```

---

## Cache disappears after server restart

APCu is stored in shared memory and **does not persist across restarts**. This is expected.

Kura's Self-Healing handles this automatically: the first query after restart detects the missing `ids` key and rebuilds from the Loader. No manual intervention is needed.

To pre-warm after a restart or a deploy, run `kura:rebuild` on the server from your deploy script; it asks the web server to rebuild through the warm endpoint.

---

## `IndexInconsistencyException` is thrown

**Cause:** An index APCu key (`idx:*` or `cidx:*`) is missing while the `ids` key is still present. This can happen if a specific APCu entry was evicted under memory pressure before the `ids` key expired.

**What Kura does:** Automatically catches the exception, dispatches a rebuild job, and falls back to the Loader for the current request. No user-visible error.

**If it recurs frequently:** Increase `apc.shm_size` or lower per-table TTL so all keys expire together.

---

## `CacheInconsistencyException` is thrown

**Cause:** A `record:{id}` key is missing while that ID is still in the `ids` list — meaning the `ids` and `record` keys went out of sync (partial eviction).

**What Kura does:** Same as above — auto-rebuild + Loader fallback.

---

## Queries are slow unexpectedly

**Check 1: Is the index being used?**

Only columns declared in `LoaderInterface::indexes()` are indexed. Queries on non-indexed columns always full-scan.

```php
public function indexes(): array
{
    return [
        ['columns' => ['country'], 'unique' => false],
    ];
}
```

**Check 2: OR with a non-indexed branch forces full scan**

```php
// Full scan — 'active' is not indexed, so the OR branch cannot use an index
->where('country', 'JP')->orWhere('active', true)
```

**Check 3: Large result sets are always slow**

Index acceleration helps narrow candidates. Once candidates are identified, every matched record requires an APCu fetch. At 100K records with 20% selectivity, you are fetching 20K records — no index can avoid that.

**Check 4: `orderBy` on a non-indexed column triggers PHP sort**

```php
->orderBy('name')  // PHP sort over all matched records
->orderBy('price') // index walk — much faster if 'price' is indexed
```

---

## Multi-server deployments — cache is inconsistent across servers

APCu is per-process and per-server. Each server has its own APCu pool. There is no cross-server synchronization.

**Recommended approach:**

- Run `kura:rebuild` on **every server** after data changes. It calls the web server on its own machine (`http://127.0.0.1`, or `KURA_WARM_URL`). Do not point `KURA_WARM_URL` at the load balancer: a request through it warms only the server it reaches.
- A rebuild started by a query (`sync`, `after_response`) fills the APCu of the server that found no cache, so each server heals itself.

---

## Laravel Octane: the cache is empty, or each worker builds its own

- **Swoole and RoadRunner** run their workers on PHP's CLI, where APCu is off unless `apc.enable_cli=1`. Without it Kura answers every query from the Loader.
- **RoadRunner** starts every worker as its own process, so each worker has its own APCu: each one builds its own cache on its first query, and `kura:rebuild` warms only the worker that answers it. This is how RoadRunner works, not a fault; use Swoole or FrankenPHP to share one cache.
- **`kura:rebuild` fails to connect**: Octane listens on port 8000 by default. Set `KURA_WARM_URL=http://127.0.0.1:8000`.

---

## Docker / php-fpm: APCu is empty despite `apc.enable_cli=1`

CLI and php-fpm are **separate processes**. `apc.enable_cli=1` only affects CLI (artisan, tests). The web worker uses a different ini.

Their APCu memory is separate too: a cache an artisan command or a queue worker builds lives in that process's own APCu and is never seen by php-fpm. That is why `kura:rebuild` asks the web server to rebuild through the warm endpoint.

Ensure your FPM config also loads APCu:

```dockerfile
RUN echo "extension=apcu.so" >> /usr/local/etc/php/conf.d/apcu.ini
RUN echo "apc.enable_cli=1" >> /usr/local/etc/php/conf.d/apcu.ini
RUN echo "apc.shm_size=128M" >> /usr/local/etc/php/conf.d/apcu.ini
```
