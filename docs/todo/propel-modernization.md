# Propel modernization and Chipstars upgrade plan

Use the [implementation guide](propel-implementation-guide.md) to assign individual changes. Start with task 01 for the Chipstars dependency update. Each task includes implementation steps and tests.

Reviewed 2026-12-19. Target PHP 8.5+, PostgreSQL 18+ and MySQL 8.0+. Retain SQLite for fast tests. Chipstars will consume this fork on its next dependency update. Validate the runtime update independently of model regeneration so each change can be rolled back separately.

## 0. Next Chipstars update

| Component | Reviewed revision |
| --- | --- |
| Propel2 projection | `baad6509d` |
| casino-chipstars | `29627bb` |
| Chipstars core submodule | `de20b01fa` |
| Propel installed and locked in Chipstars | `721aac6b9` on dev-projection |

Chipstars paths below are relative to its brand root. Database extension paths are relative to `core/src/shared/Infrastructure/Database/`. Both `ConnectionManager.php` and `ConnectionManagerSwoole.php` enable prepared statement caching and configure `Extensions/CustomConnectionWrapper.php`. The internal generator configuration is `core/src/internal/Infrastructure/Db/propel.php`.

### Evidence from the upgrade comparison

- PHP 8.5.12 with Xdebug off. Ran the Chipstars tests from the brand root with the installed package, then remapped Composer's Propel namespace in a separate PHP process to this checkout. Verified the wrapper source through reflection. This tests source compatibility only. The lockfile and vendor tree were unchanged.
- `Extensions/CustomConnectionWrapperTest` and `SavepointTransactionTest` passed on both versions, 20 tests and 73 assertions. Both produced the same PHPUnit notice for an expectation-free mock in `testCloseCursorClearsBoundValuesAndUpdatesDiagnostics`.
- Adding `ConnectionFailureDetectorTest`, `Types/JsonObjectTest` and `Queries/QueryModifierTest` gave 30 tests, 98 assertions and two failures on each version. The failing tests `testEscapeAllAsColumns` and `testEscapeAllColumnNames` expect backticks and received double quotes. Record these as existing failures. Exercise explicit MySQL and PostgreSQL quoting separately.
- The three custom builders, `CallbackLoggingSchemaParser`, `CustomSelectExecutor` and `UnpooledObjectFormatter` loaded against the candidate. Full generation, application integration and live database behavior remain unverified.

### Release checklist

- [ ] Record the exact candidate SHA when updating. Review changes since this snapshot and resolve Composer in an isolated Chipstars checkout. Check the lockfile diff and PHP platform requirements. Run Chipstars tooling from the brand root.
- [ ] Exercise committed models first. Compare the unit selection below, Chipstars PHPStan, savepoint integration, pooled connection health and GraphQL join, count and projection tests against the pin. Use the pinned test database only. Include worker reuse and separate coroutine connections.
- [ ] Verify the changed [statement contract](../../src/Propel/Runtime/Connection/StatementWrapper.php#L287). `CustomStatementWrapper` inherits `fetchColumn()`. Exhaustion returned an empty string on the pin in the SQLite probe and returns false on the candidate. Check strict comparisons, nullable string returns, SQL NULL, boolean false, empty string, zero and invalid indexes. Distinguish statement calls from DataFetcher calls. Include partition existence checks, connection health and notification row lookup.
- [ ] Reproduce the two shared wrapper risks below on target drivers. Record exposure and mitigation before rollout. Both existed on the pin. Track them independently from regressions introduced by the upgrade.
- [ ] Generate representative models in a disposable checkout, lint them and compare signatures and SQL. Run old models on the candidate and new models on the oldest runtime still deployed by a consumer. Keep the prior lockfile and generated model revision available for rollback.
- [ ] Confirm no unexpected migration diff on disposable schemas, including partitions and timezone-aware timestamps. A runtime upgrade should require no application schema change. Roll out to a worker cohort and compare transaction failures, cursor errors, memory and latency before expanding.

Repeat this selection from the Chipstars root for each resolved package version.

```sh
php -dxdebug.mode=off vendor/bin/phpunit --do-not-record-test-run-history \
  core/tests/shared/Infrastructure/Database/{Extensions/CustomConnectionWrapperTest,SavepointTransactionTest,ConnectionFailureDetectorTest,Types/JsonObjectTest,Queries/QueryModifierTest}.php
```

## 1. Correctness first

### P0. Transaction state and after-commit callbacks

[ConnectionWrapper](../../src/Propel/Runtime/Connection/ConnectionWrapper.php#L233) tracks logical nesting separately from physical transaction state. In SQLite, begin through the wrapper, roll back directly on the underlying connection, then roll back through the wrapper. Depth remained one. A subsequent transaction inserted a row and threw, yet the row survived. This deliberately simulates loss of the physical transaction. Production incidence is unknown.

With Chipstars' custom wrapper on both revisions the same loss left depth one and one pending callback. Explicit `forceResetTransactionState()` cleared the callback. `SavepointTransaction.php` already detects a missing physical transaction in commit and rollback and resets state. Its commit path returns silently in that case.

- [ ] **Propel** Update depth only after successful transitions. Detect lost physical transactions before accepting another nested scope or reporting commit success. Reset stale state, surface the failure and preserve the original exception if cleanup fails. Never automatically retry a write with an unknown commit outcome.
- [ ] **Chipstars** Coordinate reset with callback disposal and diagnostics. A reset to depth zero followed by a successful return could flush stale callbacks. Verify only confirmed outer commits flush once. Failed commits, force reset, rollback and disposal must never publish abandoned work. Retire connections whose physical state cannot be established.
- [ ] **Both** Test failed begin, lost transaction, failed commit, subsequent reuse and nested rollback. Preserve rollback-only semantics. Verify savepoint callback marks, optional discard, prior rollback-only state and missing savepoints. Keep application savepoint policy in Chipstars.

### P0. Prepared statement isolation

[Propel prepare()](../../src/Propel/Runtime/Connection/ConnectionWrapper.php#L415) returns the cached wrapper. Chipstars overrides prepare(), warms up after two uses by default, bounds the cache at 128 by default and clones cached wrappers. The clone shares the PDO statement. Both caches use SQL alone as the key.

Reproduced with Chipstars on both revisions using SQLite. Warm the cache for `SELECT 1 UNION ALL SELECT 2`. Execute A and fetch 1. Prepare and execute B with the same SQL and fetch 1. A reads 2, then B is exhausted. Independent cursors should each return 2.

- [ ] **Both** Reuse only idle handles. Give overlapping callers independent statements, including the interval between binding and execution. Bypass caching for nondefault options until cache keys include all relevant driver options. Test interleaved bindings, cursor closure, early iteration exit, exceptions and re-execution.
- [ ] **Chipstars** Preserve cache warmup, eviction, internal query bypass, failure reporting, redacted SQL diagnostics and disposal. Test `ManagesPreparedStatementCacheTrait` and `CustomStatementWrapper`. A parent-only prepare change cannot fix the override. Benchmark cache enabled and disabled.

### P0. Collection invariants and JSON integrity

- [ ] [ObjectCollection](../../src/Propel/Runtime/Collection/ObjectCollection.php#L632) accepts offset 5 followed by append at 6 but reports position 1. Appending the same instance twice and popping once makes containsInstance() false. Define sparse key and duplicate behavior, repair all mutations and compare randomized operations against a linear reference. Cover primary key mutation and unsaved records.
- [ ] [JSON generation](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php#L2369) silently converted malformed input to JSON null, an oversized integer to a rounded float and an unencodable value to false. Throw on invalid encoding and decoding before modifying state. Preserve numeric tokens in raw JSON and define SQL NULL versus JSON null, scalar and equality semantics.
- [ ] **Chipstars** `Generators/CustomObjectBuilder.php` patches the parent's encoding line by string replacement and overrides the getter. Committed TransactionLog and CallbackRequestLog setters already throw on encoding failure but decode strings unchecked. Once Propel owns strict encoding, remove the redundant patch in a compatible consumer release. Until then verify the generated result explicitly. Cover nullable access, projection guards, JsonList and JsonObject.

## 2. Hydration and collection performance

### Baseline

Generated bookstore models on PHP 8.5.12, Xdebug off, SQLite in memory, pooling disabled. One book with distinct persisted review IDs, fresh `BookQuery::create()->joinWith('Book.Review')->find($con)` per iteration. Median of three runs. Fixture setup excluded.

| Reviews | End-to-end ms |
| ---: | ---: |
| 50 | 1.1 |
| 250 | 14.2 |
| 500 | 51.5 |
| 1,000 | 188.9 |
| 2,000 | 744.4 |

The [generated adder](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php#L5212) calls contains() for each child. An indexed miss triggers a [linear repair scan](../../src/Propel/Runtime/Collection/ObjectCollection.php#L822). At 2,000 children the isolated adder took 704 ms versus 2.1 ms for indexed membership and append alone. The comparison omits relationship synchronization.

- [ ] **P1** Commit a repeatable benchmark measuring time, peak memory, query count and identity comparisons. Include pooling on and off, duplicate join rows, nested joins, composite keys, many parents and disjoint collection differences. Target near-linear growth as fan-out doubles. Check child counts, order, back-references and dirty flags.
- [ ] **P1** Use indexed membership during trusted hydration and a temporary identity lookup for [collection differences](../../src/Propel/Runtime/Collection/Collection.php#L459). Retain mutation recovery for public operations. Avoid generating calls unavailable on older runtimes.
- [ ] **P1** Scope [ObjectFormatter](../../src/Propel/Runtime/Formatter/ObjectFormatter.php#L35) state to each result and close cursors on exceptional exits. Reusing the same joined query with keepQuery(false) returned one book then zero. Require identical results on repeated execution and after exceptions.
- [ ] **P1** Skip primary key serialization for plain reads. Deduplicate once per joined row. Chipstars' `Formatters/UnpooledObjectFormatter.php` directly reads protected `$objects` using serialized primary keys. Preserve that contract until migrated. Test GraphQL and contact-list reads without polluting the instance pool. Preserve `SelectReturnsArraysTrait` behavior for grouped scalar queries.
- [ ] **P1** [Projection hydration](../../src/Propel/Runtime/ActiveRecord/ActiveRecordHydrationTrait.php#L76) fills a full-width row then calls hydrate(). Benchmark 4 of 100 columns against full hydration and scalar select. Compile the selected mapping once per query, reuse generated converters and retain the current fallback. Verify omitted columns, explicit nulls, lazy fields, enums, lifecycle hooks and partial-object write protections.

## 3. Type safety and generator compatibility

- [ ] **P1** Centralize column storage, accepted input, getter result, hydration conversion, default and PDO type rules in the generator. An existing Book fixture accepts `setId('abc')` and returns that string through a getter documented as int. Test invalid values and legitimate numeric strings from drivers. Preserve exact decimals and unsigned ranges.
- [ ] **P1** Introduce native properties and signatures by column family. Check unsaved IDs, nullable defaults, fluent return values and downstream overrides before enabling each family. Preserve Chipstars' enum resolvers, custom defaults, equality, filters, table-map pool template, model collections and helpers in `Generators/Custom{Object,Query,TableMap}Builder.php`.
- [ ] **P1** Keep ActiveRecordInterface stable. Check generated capabilities at runtime and retain legacy paths. Never emit a dependency on a newer runtime API. Test subclass signatures, protected extension points and generated behavior patches.
- [ ] **P2** Specify exact binding shapes for [PreparedStatementDto](../../src/Propel/Runtime/ActiveQuery/SqlBuilder/PreparedStatementDto.php) and adapter consumers. Benchmark readonly value objects before adopting them per binding. Chipstars' `Extensions/CustomSelectExecutor.php` rewrites SQL and parameters and reconstructs the DTO. Cover table replacement, parameter order and quoting.
- [ ] **P2** Add representative generated models to static analysis. Remove iterable and initialization exemptions in measured batches, strengthen collection generics and advance PHPStan from level 7 incrementally. Only shrink baselines. Do not mask errors with casts, inline type overrides or suppressions.

## 4. Modern database work

- [ ] **P2** Align [generated inserts](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php#L7385) with the existing PostgreSQL query executor's RETURNING support. Cover identity, sequences, explicit IDs, partitioned tables and zero returned rows. Preserve MySQL lastInsertId behavior and verify ID ranges.
- [ ] **P2** Add optional cursor pagination alongside [the pager](../../src/Propel/Runtime/Util/PropelModelPager.php#L118). Fetch one extra row, require deterministic ordering with a unique tie-breaker, and cover mixed directions and null ordering. Compare deep pages and indexed query plans on both engines.
- [ ] **P2** Design typed, chunked bulk inserts and upserts with explicit conflict targets or supported unique-key semantics. Specify hooks, validation, pool invalidation, transaction ownership and per-driver limits. Require explicit conflict behavior for financial records.
- [ ] **P2** Batch [PostgreSQL index lookups](../../src/Propel/Generator/Reverse/PgsqlSchemaParser.php#L596) and [MySQL column comments](../../src/Propel/Generator/Reverse/MysqlSchemaParser.php#L318). Combine MySQL primary and secondary index discovery. Measure catalog query counts. Round-trip expression, partial, included and ordered indexes where supported.
- [ ] **P1 for migration safety** Chipstars' `Generators/CallbackLoggingSchemaParser.php` restores timestamptz on selected tables and delegates MySQL parsing. Verify an empty second diff for timezone-aware columns, defaults, partitions, local unique indexes and partitionPkMode none. Retain the override until equivalent behavior is proven.
- [ ] **P3** Inventory Oracle, SQL Server and legacy configuration dependencies before retiring unused platforms. Keep shared dialect abstractions and SQLite test coverage.

## 5. Verification for each implementation PR

- [ ] Update [CI](../../.github/workflows/ci.yml) and the README for PHP 8.5 and projection branch pushes. Run agnostic, SQLite, PostgreSQL 18 and MySQL 8.0/8.4 jobs with compatible Symfony versions. Establish baseline results on the parent revision.
- [ ] Rebuild fixtures after generator changes with the corresponding tests/bin/setup script. Lint every generated PHP file with error_reporting=-1. Run composer test:agnostic and XDEBUG_MODE=off composer test:sqlite, plus the relevant server suites on isolated databases.
- [ ] Run composer stan, composer psalm, PHPCS and PHP-CS-Fixer dry-run on touched files per AGENTS.md. Require no new failures or diagnostics. Record before and after performance data separately from correctness results.
- [ ] Repeat the Chipstars comparison whenever changing connections, statements, formatting, generated code or schema parsing. Keep changes to the fork and consumer in independently deployable commits.
