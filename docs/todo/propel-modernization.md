# Propel modernization roadmap

Updated 2026-12-20. Target PHP 8.5+, PostgreSQL 18+ and MySQL 8.0+. Keep SQLite as a fast test platform. The current consumer for verification is Rivalix. Chipstars verification is deferred until the shared core migration.

## Implementation status

The [implementation guide](propel-implementation-guide.md) uses the task numbers below. Propel `modernization` is at `c965b35ea` and pushed. Rivalix `feature/welcome-bonus` (`13751c2`, core `19bbbaa40`) carries the consumer side: its lock pins Propel `dev-modernization` at `af16d675e`, its models are regenerated with `339d4236f`, and both connection managers send PostgreSQL queries in one round trip. Rivalix production (`main`) still runs `dev-projection` at `721aac6b9`, so merging the branch is the first production rollout of tasks 02 to 08 and 11. Nothing is deployed yet and Chipstars is untouched.

Benefit estimates apply to the **remaining work** for Rivalix, including correctness, release safety and performance. See [performance measurements](../Performance.md) for timings on implemented paths.

| Task | State | Remaining work | Expected benefit for Rivalix |
| --- | --- | --- | --- |
| 01 Consumer upgrade | Done on Rivalix `feature/welcome-bonus`, not deployed | Move the Rivalix lock from `af16d675e` to `c965b35ea`, the revision its regenerated models were checked with, then soak on beta. Check Chipstars after its core migration | Very high — makes the latest fixes available to Rivalix and catches incompatibilities before deployment. |
| 02 Transaction loss | Implemented | Repeat worker and driver checks at rollout | High — checks that pooled workers discard failed transactions before processing another wallet operation. |
| 03 Statement isolation | Implemented | Measure MySQL separately and monitor production latency | High — verifies overlapping reads stay independent and detects latency regressions under load. |
| 04 Collection indexes | Implemented | Keep mutable-key and randomized tests | Low — the indexes are in place. Continued tests mainly guard against stale keys. |
| 05 Formatter state | Implemented | Preserve custom formatter contracts | Medium — protects custom formatters against stale results when workers reuse them. |
| 06 Relationship joins and diff | Implemented for eligible paths, Rivalix models regenerated and checked | Verify broader join shapes | High — verifies that generated transaction and log collections avoid repeated scans on large joins. |
| 07 Projection hydration | Implemented for eligible paths, Rivalix models regenerated and checked | Verify additional mixed selections | High — confirms narrow User and GraphQL reads can skip full hydration without losing model behavior. |
| 08 JSON integrity | Implemented in Propel and checked on Rivalix log models | Verify remaining consumers on regeneration | High — catches silent changes to stored JSON when other models are regenerated. |
| 09 Generated native types | **Next** | Start with INTEGER, VARCHAR and BOOLEAN | Very high — catches invalid values across generated models and makes getter and setter contracts reliable. |
| 09 Query parameter types | Open | Define binding shapes and verify custom executors | Medium — catches malformed bindings and parameter ordering mistakes in custom SQL executors. |
| 10 Schema safety and introspection | Open | Prove empty second diffs before batching catalog queries | Medium — reduces migration noise and catalog queries during schema work. |
| 11 PostgreSQL generated IDs | Implemented for eligible integer keys, 72 Rivalix models regenerated and checked | Run the PostgreSQL and MySQL driver suites | High — verifies generated IDs on partitioned inserts and protects MySQL compatibility. |
| 12 Cursor pagination | Open | Test stable ordering and compare indexed deep pages | Medium — speeds up deep transaction history and admin pages that adopt cursor navigation. |
| 13 Bulk writes | Open | Start with chunked inserts, then add explicit conflict handling | High — reduces database round trips in statistics, indexing and import jobs that can batch writes. |
| 14 CI and platform cleanup | Open | PHP 8.5 and target driver jobs can proceed independently | High — catches SQL dialect and generated code regressions before a release. |

### Callback profiling and lightweight reads

- [x] Add opt-in execution counts and timings with bounded fingerprints, nested scopes and isolation between fibers and Swoole coroutines. [Usage and callback fixture results](../Performance.md#profile-a-callback)
- [ ] Sample representative Rivalix callbacks with real balance and wagering work. Check player lock wait time separately. Review the IsomatSoft duplicate checks, locked callback lookups and repeated game reads before changing the ORM.
- [x] Add [single-row and typed scalar reads](../Projection.md#fetch-one-value-or-row) with strict conversion, existing query hooks and guaranteed cursor cleanup.
- [ ] Adopt the new reads selectively in Rivalix after measuring the full callback path. Preserve transaction connections and locks. Defer conflict-aware writes until duplicate and rollback semantics are proven under concurrency.

### Profiling and typed read verification against `339d4236f` (committed as `c965b35ea`)

- Both isolated builds had the same failing test names. Agnostic grew from 2,867 to 2,888 tests with 14 errors and 39 failures. SQLite stayed at 1,315 tests with 16 errors and 98 failures. Five profiling tests and 16 typed fetch tests passed with 96 assertions. PHPStan and Psalm passed without baseline changes.
- PostgreSQL 18.6 checks against temporary tables in casino_test used Rivalix UserQuery, CasinoPromotionQuery and CustomConnectionWrapper. Seven executions verified integers, strings, false, a high-precision decimal, ordered fields, SQL NULL and absent rows. No consumer query was migrated. MySQL driver coverage remains open.
- Rivalix ran 16 callback tests with 521 assertions and eight PHPUnit notices on both the clean and modified Propel sources. The wider selection passed 139 tests with 501 assertions and three warnings on the modified sources. Profiling was exercised separately on temporary copies of five callback scenarios. No production sampling or dependency changes were made.

### Previous performance batch verification

- Compared isolated fixtures against `af16d675e`. Agnostic grew from 2,861 to 2,866 tests with 14 errors and 39 failures. SQLite stayed at 1,315 tests with 16 errors and 98 failures. Failing test names matched in both suites. Generated fixture lint, PHPStan and Psalm passed. Only obsolete ObjectFormatter baseline entries were removed.
- Rivalix ran 139 selected tests against each of the installed and working runtimes with the updated core. Both passed with 501 assertions and three warnings. A separate selection including QueryModifierTest still has two pre-existing quoting failures. A temporary User model with the generated helper passed static analysis and both formatter tests.
- Local PostgreSQL 18.6 checks on casino_test exercised the generated insert with the Rivalix wrapper and both runtimes. Temporary tables covered partitioned identity, defaults, explicit and repeated IDs, large bigserial values and trigger-suppressed inserts. The portable regression test runs against SQLite. The standalone PostgreSQL and MySQL suites, full consumer regeneration, full Rivalix tests and production worker measurements remain open.
- [Benchmark commands, measurements, eligibility and rollback](../Performance.md)

## 0. Deferred Chipstars release checklist

The following is historical evidence from 2026-12-19. Recheck all revisions and wrapper settings when the brand migrates. The old comparison used Propel `baad6509d` as its candidate.

| Component | Reviewed revision |
| --- | --- |
| Propel2 projection | `baad6509d` |
| casino-chipstars | `29627bb` |
| Chipstars core submodule | `de20b01fa` |
| Propel installed and locked in Chipstars | `721aac6b9` on dev-projection |

Chipstars paths below are relative to its brand root. Database extension paths are relative to `core/src/shared/Infrastructure/Database/`. At that revision both `ConnectionManager.php` and `ConnectionManagerSwoole.php` enabled prepared statement caching and configured `Extensions/CustomConnectionWrapper.php`. The internal generator configuration is `core/src/internal/Infrastructure/Db/propel.php`.

### Evidence from the upgrade comparison

- PHP 8.5.12 with Xdebug off. Ran the Chipstars tests from the brand root with the installed package, then remapped Composer's Propel namespace in a separate PHP process to this checkout. Verified the wrapper source through reflection. This tests source compatibility only. The lockfile and vendor tree were unchanged.
- `Extensions/CustomConnectionWrapperTest` and `SavepointTransactionTest` passed on both versions, 20 tests and 73 assertions. Both produced the same PHPUnit notice for an expectation-free mock in `testCloseCursorClearsBoundValuesAndUpdatesDiagnostics`.
- Adding `ConnectionFailureDetectorTest`, `Types/JsonObjectTest` and `Queries/QueryModifierTest` gave 30 tests, 98 assertions and two failures on each version. The failing tests `testEscapeAllAsColumns` and `testEscapeAllColumnNames` expect backticks and received double quotes. Record these as existing failures. Exercise explicit MySQL and PostgreSQL quoting separately.
- The three custom builders, `CallbackLoggingSchemaParser`, `CustomSelectExecutor` and `UnpooledObjectFormatter` loaded against the candidate. Full generation, application integration and live database behavior remain unverified.

### Release checklist

- [ ] Record the exact candidate SHA when updating. Review changes since this snapshot and resolve Composer in an isolated Chipstars checkout. Check the lockfile diff and PHP platform requirements. Run Chipstars tooling from the brand root.
- [ ] Exercise committed models first. Compare the unit selection below, Chipstars PHPStan, savepoint integration, pooled connection health and GraphQL join, count and projection tests against the pin. Use the pinned test database only. Include worker reuse and separate coroutine connections.
- [ ] Verify the changed [statement contract](../../src/Propel/Runtime/Connection/StatementWrapper.php). `CustomStatementWrapper` inherits `fetchColumn()`. Exhaustion returned an empty string on the pin in the SQLite probe and returns false on the candidate. Check strict comparisons, nullable string returns, SQL NULL, boolean false, empty string, zero and invalid indexes. Distinguish statement calls from DataFetcher calls. Include partition existence checks, connection health and notification row lookup.
- [ ] Repeat transaction-loss and overlapping-statement tests on target drivers. Verify that the consumer override never shares driver handles and discards callbacks after transaction loss.
- [ ] Generate representative models in a disposable checkout, lint them and compare signatures and SQL. Run old models on the candidate and new models on the oldest runtime still deployed by a consumer. Keep the prior lockfile and generated model revision available for rollback.
- [ ] Confirm no unexpected migration diff on disposable schemas, including partitions and timezone-aware timestamps. A runtime upgrade should require no application schema change. Roll out to a worker cohort and compare transaction failures, cursor errors, memory and latency before expanding.

Repeat this selection from the Chipstars root for each resolved package version.

```sh
php -dxdebug.mode=off vendor/bin/phpunit --do-not-record-test-run-history \
  core/tests/shared/Infrastructure/Database/{Extensions/CustomConnectionWrapperTest,SavepointTransactionTest,ConnectionFailureDetectorTest,Types/JsonObjectTest,Queries/QueryModifierTest}.php
```

## 1. Correctness

- [x] ConnectionWrapper tracks transaction ownership, detects lost scopes, resets stale state and quarantines inconclusive connections. Cleanup logging preserves the original exception. Application callback policy stays in core.
- [x] Each prepare call owns a driver statement. The Propel cache setting remains available for compatibility. Rivalix removed the shared wrapper cache and enabled native PostgreSQL single-call execution for normal read, write and Swoole connections.
- [x] ObjectCollection repairs sparse and duplicate indexes and preserves mutable-key lookup behavior.
- [x] Generated JSON accessors reject invalid input and preserve raw numeric tokens. copyInto preserves scalar JSON and distinguishes SQL NULL from JSON null. Rivalix log models have targeted regression coverage.
- [ ] Repeat consumer-specific callback, JSON override, pooling and dialect verification when Chipstars adopts the shared branch.

## 2. Hydration and collection performance

### Baseline

[Reproduce the before and after measurements](../Performance.md). At 2,000 children the indexed join took 15.0 ms against 734.5 ms on the baseline. For 2,000 projected rows the scalar model path took 8.1 ms against 31.1 ms. These are local SQLite fixtures.

- [x] Scope joined identity state to one result, close cursors on exceptional exits and skip plain-read identity serialization when the map is empty.
- [x] Add an in-memory benchmark with pooling on and off, identity counts, SQL counts, time and memory. Check growth by operation count.
- [x] Use indexed membership during eligible fresh one-to-many hydration. Keep the public adder for older models, custom behavior and existing collections. Optimize ordinary object collection differences using current instance and record identities.
- [x] Compile selected column mappings per result. Generate optional scalar hydration for eligible numeric rows. Preserve the full hydration fallback and existing projection guards.
- [x] Measure Rivalix User projections, unpooled Transaction joins, SQL generation and repeated parameter binding. Support typed collections with standard membership and preserve custom fetch timestamps.
- [x] Skip unnecessary SQL scanning and reuse consecutive column metadata within one binding call.
- [ ] Measure composite and sibling joins and many parents. Include production-shaped result sizes and payload bytes before extrapolating these gains.
- [x] Regenerate the Rivalix models with `339d4236f`: 72 insert with RETURNING, 106 get `hydrateProjectedSubset()` and three `hydrateProjectedScalars()`. The full suite fails the same 570 tests as before and PHPStan reports nothing new.
- [ ] Regenerate the Chipstars models in isolation and compare its custom builders and SQL at its migration. Existing models continue to use compatible fallbacks.

## 3. Type safety and generator compatibility

- [ ] **P1** Centralize column storage, accepted input, getter result, hydration conversion, default and PDO type rules in the generator. An existing Book fixture accepts `setId('abc')` and returns that string through a getter documented as int. Test invalid values and legitimate numeric strings from drivers. Preserve exact decimals and unsigned ranges.
- [ ] **P1** Introduce native properties and signatures by column family. Check unsaved IDs, nullable defaults, fluent return values and downstream overrides before enabling each family. Preserve Chipstars' enum resolvers, custom defaults, equality, filters, table-map pool template, model collections and helpers in `Generators/Custom{Object,Query,TableMap}Builder.php`.
- [ ] **P1** Keep ActiveRecordInterface stable. Check generated capabilities at runtime and retain legacy paths. Never emit a dependency on a newer runtime API. Test subclass signatures, protected extension points and generated behavior patches.
- [ ] **P2** Specify exact binding shapes for [PreparedStatementDto](../../src/Propel/Runtime/ActiveQuery/SqlBuilder/PreparedStatementDto.php) and adapter consumers. Benchmark readonly value objects before adopting them per binding. Chipstars' `Extensions/CustomSelectExecutor.php` rewrites SQL and parameters and reconstructs the DTO. Cover table replacement, parameter order and quoting.
- [ ] **P2** Add representative generated models to static analysis. Remove iterable and initialization exemptions in measured batches, strengthen collection generics and advance PHPStan from level 7 incrementally. Only shrink baselines. Do not mask errors with casts, inline type overrides or suppressions.

## 4. Modern database work

- [x] Use RETURNING for [generated inserts](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php) with a single native PostgreSQL auto-increment integer key. Preserve MySQL lastInsertId and other key paths.
- [ ] Automate the real PostgreSQL partition and trigger checks in the driver suite and run MySQL regression tests.
- [ ] **P2** Add optional cursor pagination alongside [the pager](../../src/Propel/Runtime/Util/PropelModelPager.php). Fetch one extra row, require deterministic ordering with a unique tie-breaker, and cover mixed directions and null ordering. Compare deep pages and indexed query plans on both engines.
- [ ] **P2** Design typed, chunked bulk inserts and upserts with explicit conflict targets or supported unique-key semantics. Specify hooks, validation, pool invalidation, transaction ownership and per-driver limits. Require explicit conflict behavior for financial records.
- [ ] **P2** Batch [PostgreSQL index lookups](../../src/Propel/Generator/Reverse/PgsqlSchemaParser.php) and [MySQL column comments](../../src/Propel/Generator/Reverse/MysqlSchemaParser.php). Combine MySQL primary and secondary index discovery. Measure catalog query counts. Round-trip expression, partial, included and ordered indexes where supported.
- [ ] **P1 for migration safety** Chipstars' `Generators/CallbackLoggingSchemaParser.php` restores timestamptz on selected tables and delegates MySQL parsing. Verify an empty second diff for timezone-aware columns, defaults, partitions, local unique indexes and partitionPkMode none. Retain the override until equivalent behavior is proven.
- [ ] **P3** Inventory Oracle, SQL Server and legacy configuration dependencies before retiring unused platforms. Keep shared dialect abstractions and SQLite test coverage.

## 5. Verification for each implementation PR

- [ ] Update [CI](../../.github/workflows/ci.yml) and the README for PHP 8.5 and projection branch pushes. Run agnostic, SQLite, PostgreSQL 18 and MySQL 8.0/8.4 jobs with compatible Symfony versions. Establish baseline results on the parent revision.
- [ ] Rebuild fixtures after generator changes with the corresponding tests/bin/setup script. Lint every generated PHP file with error_reporting=-1. Run composer test:agnostic and XDEBUG_MODE=off composer test:sqlite, plus the relevant server suites on isolated databases.
- [ ] Run composer stan, composer psalm, PHPCS and PHP-CS-Fixer dry-run on touched files per AGENTS.md. Require no new failures or diagnostics. Record before and after performance data separately from correctness results.
- [ ] Repeat Rivalix checks for each change and run the deferred Chipstars comparison at migration. Keep changes to the fork and consumer in independently deployable commits.
