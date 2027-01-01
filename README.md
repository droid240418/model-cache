# ModelCache with request-scoped entity snapshots

This is the `droid240418/model-cache` fork of `hyperf/model-cache`, based on upstream commit `712a83a0f23d8d06e6b8f5c3cd1b594559f90f3a` (3.2 development line). It retains the Composer package name and `Hyperf\ModelCache` namespace. Do not install another copy under a different name with the same classes. The upstream MIT license is preserved.

The optional enhanced read path is **request scope → Redis → database**. It caches complete raw attribute snapshots, not mutable Model instances, arbitrary SELECT results, relationships or DTOs. Context caching is independent of the Model Schema library, which is not a dependency.

Explicit query caching supports request scope, PSR-16 and atomic Redis storage (disabled by default). See [the design and validation report (中文)](docs/query-result-cache-sdd.md).

New in 3.4.0: [release notes (中文)](docs/release-3.4.0.md) and [explicit callback result caching (中文)](docs/callback-query-cache-sdd.md). `model_cache.callback_query.enabled` defaults to `false`. The `cacheQuery`, `clearQueryCache` and `forgetQueryCache` instance methods support scalars, null, arrays, `stdClass`, eligible persisted models, standard Hyperf and ORM collections, and simple and length-aware paginators. Test representative workloads before enabling this in production.

The callback feature uses `model_cache.query.store` and `model_cache.query.mode` independently of `query.enabled`. With a null store, reuse is limited to the active request. PSR-16 (`basic`) supports exact keys only: tags are rejected and concurrent loaders can repopulate deleted keys. For tags and conditional publication use `atomic` with `RedisQueryCacheStore` or an adapter implementing `CallbackQueryStore`. Only an empty scope string permits cross-request reuse. A nonempty scope limits reuse to the request; a null scope bypasses reads and rejects maintenance.

Inside an active `RequestScope`, with Context and callback caching enabled, return the collection directly:

```php
$rows = $model->cacheQuery(
    static fn (\Hyperf\Database\Model\Builder $query) => $query->where('active', 1)->get(),
    key: 'active:v1',
    ttl: 60,
    tags: ['active'],
);
```

Include every varying filter and permission scope in the key. Hits rebuild independent objects without rerunning the callback. `force: true` permits empty collections and empty pages. Unsafe members, including dirty models, loaded relations, runtime visibility changes and custom collection subclasses, skip caching for the entire result. Additional model classes require a local `callback_query.model_types` mapping from stable short names to classes.

Benchmark the whole callback before enabling shared storage. In the [local measurements](docs/callback-query-cache-sdd.md#817-p4-闭包性能矩阵), rebuilding a 320-model collection cost more than fetching one indexed row and cloning it 320 times. Prefer small projections of expensive reads. Compare SQL, assembly, snapshot restoration and network costs on representative data.

## Requirements and installation

PHP 8.2–8.5, Hyperf 3.2, and a compatible Swoole/Engine are the supported matrix. Redis integration needs `hyperf/redis` and ext-redis in the consuming application; Context-only mode can run without them. The default metadata provider supports MySQL. Other backends require an explicit `CompleteRowMetadataProvider`; Manticore query models are not implicitly supported by the MySQL loader.

To install the fork from its Git tag, configure the consuming project's `composer.json`:

```json
{
  "repositories": [
    {"type": "vcs", "url": "https://github.com/droid240418/model-cache.git", "only": ["hyperf/model-cache"]}
  ],
  "require": {"hyperf/model-cache": "3.4.0"}
}
```

For local development use this path repository instead, with the checkout beside the application:

```json
{
  "repositories": [
    {"type": "path", "url": "../model-cache", "options": {"symlink": true, "versions": {"hyperf/model-cache": "3.2.x-dev"}}}
  ],
  "require": {"hyperf/model-cache": "~3.2.0@dev"}
}
```

Run `composer update hyperf/model-cache --no-scripts --no-plugins`. The version above is a local development override, not a published stable release. For remote use, select a reviewed Fork commit/branch through a Composer VCS repository restricted to this package. Do not use the upstream Packagist release and expect Fork features to be present. Upgrade/downgrade while affected requests are drained and clear that application's affected cache keys; snapshot Hash encoding is not intended to be read simultaneously by an old upstream Hash Handler.

## Application configuration

Publish/copy `publish/model_cache.php` to `config/autoload/model_cache.php`:

```php
return [
    'context' => ['enabled' => true, 'max_entries' => 1000, 'wait_timeout' => 5.0],
    'redis' => ['enabled' => true],
    'models' => [Movie::class, Asset::class],
    'metadata_provider' => Hyperf\ModelCache\Metadata\MySqlMetadataProvider::class,
    'scope_provider' => Hyperf\ModelCache\Metadata\SafeScopeProvider::class,
];
```

Flags must be PHP booleans. Parse environment strings explicitly; `'false'` is not a boolean. Model classes opt in individually. Other models retain the upstream path. Add `Hyperf\ModelCache\Middleware\RequestCacheMiddleware::class` to HTTP middleware **after authentication/tenant context initialization**. The configured model classes use `Cacheable` and `CacheableInterface` as before.

In `databases.<connection>.cache`, use `SnapshotRedisHandler` (Hash with atomic whole-snapshot replacement) or `RedisStringHandler`. Enhanced reads reject upstream `RedisHandler`, unverified custom Handlers, and `use_default_value=true`; a partial/default-synthesized record is not a complete database snapshot. Keep your project's prefix, key template, Redis pool/database and TTL explicit. `SnapshotRedisHandler` treats old upstream hashes as misses and preserves scalar/null/binary attributes without turning NULL into empty text.

The metadata provider reads effective `information_schema.columns` once per model target per process, including INVISIBLE and retained columns. It requires metadata SELECT permission. `MySqlMetadataProvider::clear()` allows an explicit refresh after a controlled structural change; restart old workers after migrations. This metadata cache is separate from entity data and is not a Context identity map.

## Reading entities

```php
$first = Movie::findFromCache(123);
$second = Movie::findFromCache(123); // one lower-layer load within the same scope
$movies = Movie::findManyFromCache([123, 456, 404]); // only unresolved IDs load
```

Each call hydrates an independent Model. Editing `$first` without saving does not alter `$second`. Missing IDs are cached explicitly. Single/batch reads share request entries. Batch results retain first ID order, remove duplicates and omit missing records. Redis hits avoid data SELECTs across requests; Context hits avoid both Redis and DB operations. Ordinary `query()`, `select`, joins, aggregate and partial-row queries remain unchanged. `query(true)` is still the upstream batch-write invalidation Builder, **not SELECT result caching**.

Use the application's common get-by-ID entry point to call `findFromCache`; wrapping only the Manager does not intercept `query()->find()`. Netflix's `Entity::getEntityById()` is integrated for its configured MySQL models; search models retain their read-only query path.

`SafeScopeProvider` bypasses **both caches** for models with global scopes. An explicit custom provider can return a stable nonempty tenant/auth scope for request caching. Such reads deliberately bypass unscoped shared Redis because scope-changing writes cannot safely invalidate every authorization variant using upstream keys. Return `null` to bypass both caches. Never return an empty scope for tenant-filtered or authorization-filtered queries. Owner/View class identities are separate in Context; unscoped full raw Redis records can share the original table namespace. If your application needs scoped shared Redis, supply a separately reviewed complete invalidation design rather than merely adding a tenant string to the key.

## Jobs, CLI and parallel requests

```php
use Hyperf\ModelCache\Context\RequestScope;

RequestScope::run(function () {
    $a = RequestScope::spawn(fn () => Movie::findFromCache(123));
    $b = RequestScope::spawn(fn () => Movie::findFromCache(123));
    $one = $a->await();
    $two = $b->await();
});
```

For queues, wrap **each message**, not the worker loop, in `RequestScope::run()`. For CLI, wrap each task. `finally` releases the state, including non-coroutine static Context storage. There is no worker-wide singleton Model map. Without an explicit scope, Context caching is bypassed. Nesting a scope creates an independent bag and restores its parent.

`spawn()` requires a coroutine scope and shares only the request cache state, not every Context value. Propagate the required tenant/auth context explicitly in the callback. Direct `Coroutine::create()` children do not automatically share a request bag. Structured children are joined before scope completion; exceptions/timeouts release waiters, and remaining children are cancelled on scope failure. Same-key parallel loads are coalesced; different keys can load in parallel. Recursive same-key loads fail explicitly. The entry cap bounds memory and bypasses memoization on overflow. `RequestScope::current()->stats()` exposes hit/load/wait/invalidation/overflow counts without IDs or business data.

## Explicit query snapshots

For request-only caching, enable both `model_cache.context.enabled` and `model_cache.query.enabled` in [the configuration](publish/model_cache.php). Use a `Cacheable` model with the standard Builder inside the middleware or `RequestScope::run()`. This feature is independent of the primary-key `models` list. Leave `query.store` null for the following example.

```php
$read = fn () => Movie::query()->where('category_id', 7)->orderBy('id');
$rows = $read()->withCache('featured', ttl: 60, tags: ['catalog'])->get(['title']);
$again = $read()->withCache()->get(['title']); // same projection, fresh models, zero SQL
$fresh = $read()->clearCache()->get(['title']); // evict, reload and inherit tags
$read()->forgetCache('get', [['title']]); // exact deletion without reloading
Movie::forgetCache(tags: ['catalog', 'home']); // union of both groups
```

`withCache()` and `clearCache()` apply to the next terminal operation. `clearCache()` reloads only that query or page, even when other queries share its tags. Empty refresh tags inherit the existing tags; explicit refresh tags replace them. A `withCache()` hit adds tags. Use `Movie::forgetCache('featured', tags: ['catalog'])` to delete the named result only when it belongs to the group. Deleting a result also invalidates its other names.

Supported reads: `first`, `firstOrFail`, `find`, `findMany`, `findOrFail`, `get`, `paginate` and `simplePaginate`. Install `hyperf/paginator` for pagination. A name aliases a single query, including its projection and page. Reusing a live name for a different query raises `QueryCacheKeyConflictException`. Passing both a name and tags to `forgetCache` removes only that named entry if any tag matches. The default TTL is 3600 seconds. `force: true` stores empty results. Hits never extend TTL.

Use deterministic single-table MySQL queries. Transactions, locks, write reads, sticky routing, global scopes, eager loads, raw expressions and complex queries bypass caching. Supply a scope provider for tenant or session differences invisible in SQL. A nonempty scope allows request caching only; `null` bypasses all layers. **Writes never invalidate query snapshots automatically.** Refresh or delete affected queries after commit. Without an active scope or eligible store, reads go to the database and deletion returns `false`.

Snapshot v2 preserves arrays and `stdClass` rows for custom `hydrate()` methods. Other row classes and non-scalar field values (except `null`) skip caching for the entire result. Keep the fetch mode stable within a cache scope. Version 2 uses a separate scope from v1, including names and tags. Drain v1 workers before relying on v2 invalidation; existing v1 entries expire independently.

### Optional shared query storage

Register `Hyperf\ModelCache\Query\Store\Psr16QueryCacheStore` in the application container with a dedicated `Psr\SimpleCache\CacheInterface` instance. Use the registered service ID as `store`. For example, when registered under its class name, set the following `model_cache.query` options:

```php
'query' => [
    'enabled' => true,
    'store' => Hyperf\ModelCache\Query\Store\Psr16QueryCacheStore::class,
    'mode' => 'basic',
    'namespace' => 'example-production-v1',
],
```

`basic` supports anonymous `withCache()`, `clearCache()` and exact Builder `forgetCache()` only. Names and tags raise `QueryCacheConfigurationException`, even on a request hit. Keep host clocks synchronized. Change namespace when changing environments, storage modes or data semantics. A concurrent older load can repopulate a basic store after deletion. Anonymous read failures fall back to one database load; unconfirmed refreshes and deletions raise cache exceptions. `context.enabled` may be disabled when a shared store is configured.

The default `atomic` mode requires a service implementing [AtomicQueryCacheStore](src/Query/Store/AtomicQueryCacheStore.php). For [RedisQueryCacheStore](src/Query/Store/RedisQueryCacheStore.php), keep `model_cache.redis.enabled=true`, set `query.store` to the registered service ID and choose a unique application/environment `query.namespace`. Existing primary-key settings never select a query store implicitly.

Construct the service with a callback that lends an exclusive native `Redis` or `RedisCluster` connection for each call. Adapt the pool methods below to your application. The pool must always target the same deployment and database. Do not share a socket between concurrent coroutines.

```php
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;

return new RedisQueryCacheStore(static function (Closure $operation) use ($pool) {
    $client = $pool->borrow();
    try {
        return $operation($client);
    } finally {
        $pool->release($client);
    }
});
```

Use Redis 8+ with `noeviction`, no client key prefix, compression or serialization. Boot checks `INFO server` and `CONFIG GET maxmemory-policy` on every primary. Allow `EVAL` and the commands in [query.lua](src/Query/Store/query.lua). Recheck after topology or policy changes. Each scope uses one hash with independently expiring fields. A hot model can saturate a single shard. Test with representative traffic before rollout. A failover that loses acknowledged writes requires a new namespace.

Stable Redis hits use one `EVAL`. Adding a name or tag to a hit requires two calls without contention: read the candidate, validate its encoding and query identity in PHP, then recheck its generation and merge the associations atomically. A rejected candidate gains no associations. A concurrent refresh can require a retry. Neither step extends the original expiry.

### Query diagnostics

`Hyperf\ModelCache\Query\QueryCacheManager::counters()` returns cumulative counts for the current worker. Compare deltas over the same interval. `request_hit` and `shared_hit` count snapshot reuse. `miss` counts ordinary cache misses, excluding explicit `refresh` attempts. `load` counts top-level database loads through a cache plan, including refreshes and fallbacks. One paginated load can execute two SQL statements. `request_wait` counts waits and `shared_wait` counts backoff steps. `expired` counts observed local expirations; shared stores may report an expired entry as missing. `empty_skipped`, `CapacityExceeded`, `bypass_*` and `no_active_scope` help explain skipped caching. These events can overlap.

Callback reads and refreshes each increment one of `callback_hit_context`, `callback_hit_shared`, `callback_loaded`, `callback_bypassed` or `callback_failed`. `callback_invoked` counts actual executions, including uncached calls. A successful publication counts as loaded even if the request cannot retain a copy. Deletion uses `callback_deleted` (including idempotent success), `callback_unmatched`, `callback_unavailable` or the same `callback_failed` counter. Reason counters can overlap these outcomes. See [callback diagnostics](docs/callback-query-cache-sdd.md#73-观测与诊断).

### Rollout and rollback

1. Deploy the package with both query switches disabled. Check custom builders, macros and model methods for conflicts with `withCache`, `clearCache`, `forgetCache`, `cacheQuery`, `clearQueryCache` and `forgetQueryCache`. Deploy callback callers only after all workers support these methods. Remove those calls and drain workers before downgrading the package. With Hyperf's default `newModelBuilder()` factory, `Cacheable` returns a `QueryCacheBuilder` subclass even when disabled. A custom parent factory keeps its original instance and callbacks, even when it returns the standard Builder class. Check that it supports the query methods before using them.
2. Choose a fresh namespace for each incompatible schema, cast, model, backend or snapshot format change. Drain old workers. Enable caching for explicit reads where stale data is acceptable. Measure the actual workload: a Redis hit can cost more than an indexed database read.
3. To roll back, disable query caching, remove all calls to the new methods and drain workers before downgrading the package. Use a fresh namespace on restart. Old fields expire automatically. Primary-key cleanup does not remove query snapshots.

Run `MODEL_CACHE_INTEGRATION=1 php bin/check-query-cost.php` only against idle, isolated test services. The benchmark seeds test rows, compares the results to native ORM reads and uses Redis `INFO commandstats` deltas. See the [local measurements and remaining release checks](docs/query-result-cache-sdd.md#208-p4-本地验收).

## Primary-key writes and consistency

Keep ConfigProvider's event listeners registered. Saves, deletes, batch `query(true)->update/delete`, increment/decrement, explicit `deleteCache()` and refresh/fresh invalidate request entries. A load started before invalidation cannot publish into the new request state or Redis. Raw SQL and writes from another process require explicit invalidation and are not observed automatically.

Inside a database transaction, enhanced reads bypass Context and Redis and use the current transaction connection. Begin/commit/rollback clear request entries. Writes defer Redis invalidation until the outer transaction commits; rollback does not publish uncommitted snapshots. Nested rollback conservatively retains relevant deferred invalidations until the outer outcome. Transaction listeners are essential; disabling events also disables these guarantees. Shared Redis cache-aside behavior does not provide cross-process serializable consistency.

`refresh()` and `fresh()` retain ORM database-read behavior and invalidate old snapshots; they do not silently turn `SELECT *` into an INVISIBLE-column projection. A subsequent cache-specific read obtains the complete row through its own loader.

## Table cache cleanup for migrations

```php
$manifest = ['version' => 1, 'tables' => [[
    'pool' => 'default', 'template' => '{mc:%s:m:%s}:%s:%s',
    'prefix' => 'my_project', 'table' => 'movies', 'primary_key' => 'id',
]]];
$deleted = (new Hyperf\ModelCache\Invalidation\RedisTableCacheInvalidator())
    ->invalidate($manifest, ['default' => $nativeRedisClient], quiescent: true);
```

Provide native `Redis` or `RedisCluster` clients already connected to the intended pool/database. Targets are validated before deletion. Supported templates have exactly four `%s` arguments in prefix/table/primary-key/ID order and no wildcard in their literal part. Prefix/table/key names must be nonempty safe identifiers. A template must uniquely identify that project's table; ambiguous shared namespaces require an explicit deployment mapping. SCAN visits every Cluster master and UNLINK/DEL deletes each matched key safely across slots, including negative cache entries. No KEYS or FLUSH commands are used. Network failures propagate; repeated cleanup is idempotent.

**Drain affected HTTP requests, consumers and scheduled writers first.** Otherwise old workers can repopulate keys while SCAN is running. The boolean is an explicit caller assertion, not an automatic traffic controller. Schema/deployment tooling owns the fixed manifest, persistent pending/completed publication state, DDL, retries and traffic recovery. This package only clears cache; it never executes SQL or automatically drops a table. Redis deletion cannot erase existing objects in another process's Context. No Redis generation/epoch mechanism is required.

## Tests and development

`composer install`, `composer analyse`, and `composer test -- --testsuite Unit` work without application code. Upstream integration tests were made standalone and redirected to the isolated `model_cache_test` database and dedicated Redis ports. The upstream String Handler's DefaultValueInterface test remains intentionally inapplicable.

For full tests use disposable MySQL and Redis services, **not your application's services**:

```sh
MODEL_CACHE_INTEGRATION=1 \
MC_TEST_MYSQL_PORT=13306 MC_TEST_MYSQL_PASSWORD=your_isolated_test_password \
MC_TEST_REDIS_PORT=16379 \
MC_TEST_CLUSTER_SEEDS=127.0.0.1:16380,127.0.0.1:16381,127.0.0.1:16382 \
composer test
```

Create `model_cache_test` before running; tests create and modify only its fixture tables. For local credentials in a private env file, `MODEL_CACHE_TEST_CONFIG=/absolute/private/file.env` reads only `MYSQL_ROOT_PASSWORD` without printing it. `bin/start-cluster.sh` creates a dedicated three-master Cluster container. `python3 bin/check-server.py` runs real two-worker HTTP checks in SWOOLE_BASE and SWOOLE_PROCESS; it inherits the same isolated test environment and shuts down its temporary servers. Do not run this test setup on production.

With the same isolated services, `MC_CALLBACK_REQUESTS=10000 python3 bin/check-server.py` runs a separate callback check. Each mode starts with one cold request followed by 10,000 serial HTTP requests. The runner verifies both worker PIDs, SQL and Redis calls, request cleanup and collection isolation, and reports PHP memory by PID every 1,000 requests.

After the integration suite has initialized the fixture tables, keep the isolated environment and set `MC_TEST_MYSQL_HOST=127.0.0.1`. Run `XDEBUG_MODE=off php -d opcache.enable_cli=0 bin/check-callback-matrix.php array` for the backend comparison. Other shapes are `scalar`, `models`, `page` and `oversize`. Run `XDEBUG_MODE=off php -d opcache.enable_cli=0 bin/check-callback-coordination.php` for contention and tag registration. Each invocation reports one round; use five independent processes per case. Both scripts insert and remove a temporary row and leave randomly scoped keys to expire.

CI resolves development tools separately for PHP 8.2/8.3/8.4/8.5 × MySQL 8.4/9.7 and runs unit, upstream, real MySQL/Redis/Cluster tests, static analysis and both Swoole modes. The checked-in lock records the local PHP 8.5 development resolution; lower-PHP CI uses `composer update` to choose compatible PHPUnit rather than ignoring platform requirements. Version-matrix claims should be based on completed CI, not just this workflow definition.

Before dependency resolution, the PHP 8.5 / MySQL 9.7 job validates and audits the checked-in lock and compares `git archive HEAD` with the checkout for `src`, `publish`, `composer.json`, `LICENSE` and `README.md`. Run `composer audit --locked` against the consuming application's own lock as well. Composer resolves library dependencies using the application's constraints.

No release or Packagist publication is automatic. The inherited upstream auto-close-PR workflow was removed. Fork tags only validate metadata; package distribution uses reviewed Composer VCS commits/tags. Runtime cache switches and class registration can be disabled independently of Schema integration.
