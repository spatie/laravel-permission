# Permission lookup benchmark

Run explicitly; this file is not part of the normal `*Test.php` suite:

```sh
CACHE_DRIVER=array vendor/bin/pest tests/Benchmarks/PermissionLookup.php
CACHE_DRIVER=array BENCH_COUNT=3000 vendor/bin/pest tests/Benchmarks/PermissionLookup.php
```

`BENCH_COUNT` is the number of additional permissions (at least 20); the test fixture
already contains five. Use the same PHP binary, Composer lock file, cache driver,
and benchmark file for both revisions. Disable coverage and Xdebug, run revisions
sequentially, and repeat the comparison to check for machine noise.

Warm timings are microseconds per public `findByName()` or `findById()` call:
the median of five batches of 500 calls, after 20 warm-up calls per batch.
Database seeding and cache hydration are outside those batches. Misses include
catching `PermissionDoesNotExist`. `mixed-20` cycles over the last 20 names.
`all-exposed` first calls `getPermissions()` to exercise the cost of tracking all
shared, mutable models, rather than benchmarking only a repeatedly queried name.

Hydration timings include one miss after clearing the in-memory collection, with
the persistent cache already warm, and report the median of five runs. They do
not measure a cold database load. Memory figures use `memory_get_usage(false)`:
loaded collection/index, peak allocation during hydration, all models returned,
and residual allocation after clearing. They exclude the pre-warmed persistent
cache and Laravel application. Peak and retained figures are from the last run.

The index trades hydration work and O(n) memory for faster repeated lookups.
Custom models, keyed collections, numeric comparisons and mutated models retain
the original filter. Checking previously returned models makes the general lookup
O(k), where k is the number of distinct returned models, not unconditionally O(1).
Early hits use the filter when that requires fewer model reads. This benchmark
does not substantiate application-level or Filament page latency claims.

# Permission cache build benchmark

```sh
CACHE_DRIVER=array vendor/bin/pest tests/Benchmarks/PermissionCacheBuild.php
CACHE_DRIVER=array BENCH_EAGER_LOADING=1 vendor/bin/pest tests/Benchmarks/PermissionCacheBuild.php
CACHE_DRIVER=array BENCH_ROLES=6621 vendor/bin/pest tests/Benchmarks/PermissionCacheBuild.php
```

Measures rebuilding the shared permission cache from the database with teams enabled:
the median time of three cold builds and the peak allocation of the last one.
`BENCH_ROLES` (default 2000) team roles each get `BENCH_LINKS_PER_ROLE` (default 33)
of `BENCH_PERMISSIONS` (default 77) permissions, on top of the five fixture
permissions. The larger run matches the scale reported in discussions #2911 and #2924.
Seeding is outside the measurement. Peak memory uses `memory_get_usage(false)`.

`BENCH_EAGER_LOADING=1` uses the original eager-loading implementation for comparison
with the same dependencies and fixture. The output includes cold-build query counts
and a SHA-256 hash of the serialized cache value. Compare hashes with the same fixture,
including across cache stores. Database cache queries count toward the query total.

The optimized path applies to the stock Permission and Role models without global
scopes or `retrieved` listeners, including wildcard event listeners. Custom registrars,
models, scopes and observers use Eloquent's original eager load to preserve their
hydration behavior, pivot data and cached attributes. They do not receive the memory
reduction.
