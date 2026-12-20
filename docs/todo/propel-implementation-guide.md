# Implementation guide for the Propel modernization plan

Use this with the [roadmap](propel-modernization.md). The roadmap records observed behavior. The algorithms, API choices and thresholds below are proposals. Review the current code before applying them. This guide makes no changes to the installed package.

## How to assign work

Updated 2026-12-20. Read the [current status](propel-modernization.md#implementation-status) before assigning work. **Start with 09** for the next Propel change. Task 10 starts with round-trip tests and task 14 can proceed independently. Tasks 12–13 remain optional. Use Rivalix as the active consumer and run tools from its brand root. Pin database tests to the local casino_test environment. Revisit 01 for Chipstars after its core migration.

Tasks 02–08 and 11 below preserve the original acceptance cases for regression work. The original code locations, symptoms and proposed designs reflect the starting revision. Do not reapply those fixes or reintroduce the removed prepared-statement cache. The [benchmark notes](../Performance.md) describe the implemented algorithms, commands and remaining coverage limits.

Suggested assignment text for a coding agent

> Implement task NN from docs/todo/propel-implementation-guide.md. Read AGENTS.md and the linked roadmap first. Work in the named repository only. Reproduce the problem with a focused test, show the failure on the starting revision, then make the smallest change that satisfies the acceptance cases. Run the relevant checks below. Leave changes uncommitted. Report changed files, commands, results, existing failures and any dependent consumer work. If the proposed algorithm breaks an existing contract, preserve the contract and explain the conflict. Do not silently skip a test, change a baseline, update a dependency or implement adjacent tasks.

### Common rules

- Propel paths start at the fork root. Short names under Runtime or Generator start at `src/Propel/`. Test paths mirror these below `tests/Propel/Tests/`. Chipstars paths start at `casino-chipstars/`, and D below means `core/src/shared/Infrastructure/Database/`. Execute Chipstars tools only at the brand root.
- A task marked **both** has two deliverables. In a Propel-only assignment add a small subclass fixture exercising the relevant extension behavior. Record the real Chipstars change separately. Do not copy application callbacks, Swoole or pool policy into Propel.
- Capture `git status --short` and `git rev-parse HEAD` in each relevant checkout, including `git -C core` for Chipstars. Preserve unrelated work. Use separate disposable checkouts for baseline and candidate when rebuilding fixtures. Never edit vendor, installed lockfiles or committed consumer models as a shortcut.
- Write PHP 8.5 code. Use native types and precise PHPDoc shapes, PHPUnit 13 attributes, real objects in static providers and explicit runtime guards at extension boundaries. Keep ActiveRecordInterface unchanged. No new suppressions, inference overrides, broad casts, version checks or baseline additions. Existing overrides must still load under PHP's variance rules.
- Add a failing test before the fix. For performance work use a deterministic operation count and record timings separately. For new APIs test the contract before implementation. A passing SQLite test does not prove a PostgreSQL or MySQL behavior.

### Commands and exit criteria

Run from the Propel root. Use an isolated test checkout because fixture setup recreates the SQLite test file. Run setup before the baseline and again after any generator, behavior or template change. Source-only test files can use the agnostic configuration. Database tests need `#[Group('database')]` and the matching database configuration. Check the executed test count.

```sh
sh tests/bin/setup.sqlite.sh
find tests/Fixtures -path '*build/classes*' -name '*.php' -print0 | xargs -0 -n1 php -d error_reporting=-1 -l 2>&1 | grep -v '^No syntax errors'
XDEBUG_MODE=off vendor/bin/phpunit -c tests/sqlite.phpunit.xml tests/Propel/Tests/Runtime/Formatter/ObjectFormatterWithTest.php
composer test:agnostic
XDEBUG_MODE=off composer test:sqlite
composer stan
composer psalm
```

The lint filter should print nothing. grep exits 1 on zero matches. For each changed PHP file, including new files, run the following with its path in `file`.

```sh
vendor/bin/phpcs "$file"
vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php --path-mode=intersection --dry-run --diff "$file"
```

Compare named failures and diagnostics with the starting revision. Require no new failures, no new PHPCS errors and a clean fixer diff. For driver work inspect the setup scripts and confirm disposable targets before running `sh tests/bin/setup.pgsql.sh` then `XDEBUG_MODE=off composer test:pgsql`, or the corresponding mysql commands. Use separate fixture trees per driver. Record unavailable checks as unverified. Never run these setup scripts against a casino database.

## 01. Verify the next Chipstars dependency update

**Deferred for Chipstars.**

**Chipstars, verification only.** Recheck the version before comparing. The reviewed pin was 721aac6b9 and the candidate was baad6509d. The candidate changes StatementInterface::fetchColumn() and StatementWrapper::fetchColumn(). The cache and transaction failures in the probe below predate that change. These revisions describe the original comparison only.

1. In two isolated Chipstars installations use the same root and core revisions, PHP version, configuration and committed models. Resolve the candidate only in the upgrade installation when authorized to update dependencies. For a source-only comparison, load the brand autoloader then set its Propel PSR-4 prefix to the candidate's absolute src/Propel directory before PHPUnit loads. Verify the actual source with reflection. A classmap may take precedence. Discard a run that resolves the wrong source.
2. Run the [30-test selection](propel-modernization.md#release-checklist) on both versions. Compare failing method names and assertions. The two existing QueryModifierTest failures are dialect-sensitive. Add explicit backtick and double-quote cases to a separate Chipstars test change. Keep the default-dialect check meaningful.
3. Search `rg -n -- '->fetchColumn\(' core/src`. Classify each receiver as a statement, data fetcher or raw PDO. Test an empty result, one SQL NULL, zero, empty text, PostgreSQL false, a valid ID and a bad column index through the actual custom statement. On the candidate expect strict false for exhaustion, null for SQL NULL, string values for populated columns including an empty string for a native boolean false, and ValueError for an invalid index on a populated row. Confirm actual driver conversions. Avoid truthiness to detect exhaustion.
4. Exercise D/Management/Partitions/PartitionService.php, D/Pool/Swoole/ConnectionHealthChecker.php and `core/src/casino/Services/Notification/GameEventNotificationService.php` on present and missing rows. Inspect method return types and comparisons before changing any caller.
5. For integration use only the verified Chipstars test environment pinned to casino_test and its internal test database. Run these from the brand root. Never use plain composer db. Compare results with the pin before diagnosing candidate regressions.

```sh
php -dxdebug.mode=off vendor/bin/phpunit core/tests/shared/Infrastructure/Database/SavepointTransactionIntegrationTest.php core/tests/shared/Infrastructure/Database/Pool/Swoole/ConnectionHealthCheckerTest.php
php -dxdebug.mode=off vendor/bin/phpunit core/tests/shared/Graphql/ModelGraphTrait{Join,Count,Projection}Test.php
vendor/bin/phpstan analyse -c phpstan.neon --memory-limit=4G
```

6. Keep the runtime-only comparison separate from regeneration. Use the compatibility matrix at the end. Report any changed dependency, migration, test or diagnostic. An autoload comparison alone is insufficient release evidence.

### Repeat the source-only comparison

Use Bash or Zsh at the Chipstars root. Run the block once after `unset SRC` for the installed pin, then set `SRC=/absolute/path/to/Propel2/src/Propel` in the same shell and repeat for the candidate. Replace the example path with the actual checkout. Each run starts a fresh process. The reviewed versions both returned two failures and one notice. Keep the failing exit status visible.

```sh
SRC="${SRC:-vendor/propel/propel/src/Propel}" \
php -dxdebug.mode=off -r '
$l=require "vendor/autoload.php";
$root = realpath(getenv("SRC")) ?: throw new RuntimeException("Missing Propel source directory");
$l->setPsr4("Propel\\", $root);
foreach (["ConnectionWrapper", "StatementWrapper"] as $name) {
    $file = (new ReflectionClass("Propel\\Runtime\\Connection\\" . $name))->getFileName();
    if ($file !== $root . "/Runtime/Connection/" . $name . ".php") {
        throw new RuntimeException("Unexpected source " . $file);
    }
}
echo (new ReflectionClass(Propel\Runtime\Connection\ConnectionWrapper::class))->getFileName(),"\n";
require "vendor/phpunit/phpunit/phpunit";
' -- --do-not-record-test-run-history core/tests/shared/Infrastructure/Database/{Extensions/CustomConnectionWrapperTest,SavepointTransactionTest,ConnectionFailureDetectorTest,Types/JsonObjectTest,Queries/QueryModifierTest}.php
```

### Reusable SQLite probe for 02 and 03

Run the following from the Propel root and from the Chipstars root with its installed dependencies. It uses only an in-memory database. It prints the resolved source, class, four reads, rollback outcome, logical depth and pending callback count. It is a diagnostic script, not a replacement for PHPUnit assertions.

```sh
XDEBUG_MODE=off php <<'PHP'
<?php
require 'vendor/autoload.php';
use Propel\Runtime\Connection\{ConnectionWrapper, PdoConnection};

$classes = [ConnectionWrapper::class];
$custom = 'Shared\\Infrastructure\\Database\\Extensions\\CustomConnectionWrapper';
if (class_exists($custom)) {
    $classes[] = $custom;
}
echo (new ReflectionClass(ConnectionWrapper::class))->getFileName(), PHP_EOL;
foreach ($classes as $class) {
    $pdo = new PdoConnection('sqlite::memory:');
    $con = new $class($pdo);
    $con->setAttribute(ConnectionWrapper::PROPEL_ATTR_CACHE_PREPARES, true);
    $sql = 'SELECT 1 UNION ALL SELECT 2';
    $con->prepare($sql);
    $a = $con->prepare($sql);
    $a->execute();
    $values = [$a->fetchColumn()];
    $b = $con->prepare($sql);
    $b->execute();
    $values[] = $b->fetchColumn();
    $values[] = $a->fetchColumn();
    $values[] = $b->fetchColumn();
    $a->closeCursor();
    $b->closeCursor();
    $con->beginTransaction();
    if ($class === $custom) {
        $con->onCommit(static function (): void { echo "UNEXPECTED callback\n"; });
    }
    $pdo->rollBack();
    try {
        $con->rollBack();
        $lost = 'returned';
    } catch (Throwable $e) {
        $lost = $e::class;
    }
    echo json_encode([$class, $values, $lost, $con->getNestedTransactionCount(),
        $class === $custom ? $con->afterCommitCallbackCount() : null], JSON_THROW_ON_ERROR), PHP_EOL;
}
PHP
```

Verified before changes. The first three reads were "1", "1", "2". The last was false on the candidate and an empty string on the pin. Rollback returned with depth 1 and Chipstars retained one callback. The target is four reads "1", "1", "2", "2", explicit transaction loss, depth zero and zero pending Chipstars callbacks. The plain wrapper prints null for callback count.

## 02. Fail safely on transaction loss

**Implemented.**

**Both.** Edit [ConnectionWrapper](../../src/Propel/Runtime/Connection/ConnectionWrapper.php), [TransactionTrait](../../src/Propel/Runtime/Connection/TransactionTrait.php) and their focused tests. Start with a new Runtime/Connection/ConnectionWrapperStateTest.php. Use PdoConnection with SQLite memory for real rollback and a controlled ConnectionInterface test double for failed operations. Existing TransactionTraitTest mocks must explicitly return true for successful boolean operations if the helper starts checking results.

| Operation | Required outcome |
| --- | --- |
| First begin fails or throws | Depth stays zero. The transaction helper never invokes the callback. |
| Two begins, one commit | Depth one, physical transaction open, no after-commit callback. |
| Inner rollback | Depth decreases by one and outer commit still raises RollbackException. Outer rollback can clean up. |
| Positive depth, physical transaction gone | Detect at nested begin, commit, rollback and forced rollback. Invalidate logical state and signal loss. Never report a successful commit. |
| Physical commit fails or outcome unknown | No callback or automatic retry. Preserve the error, quarantine uncertain connections. |
| No logical scope | Retain documented no-op behavior for cleanup. Never adopt or commit a transaction owned externally. |

1. Keep isInTransaction() as logical depth and inTransaction() as the physical check. Add one protected invalidation hook with a collision-checked name, for example `protected function onTransactionStateLost(): void`. The base implementation resets depth and the rollback-only flag. Invoke it before throwing a dedicated transaction-loss exception. Test that subclasses receive the hook exactly once. Keep current public signatures.
2. Increment only after a successful begin. For positive depth, check the physical state before changing depth. A failed physical state probe means the connection cannot be trusted. Preserve the cause. Never silently start a replacement transaction inside a lost scope.
3. On outer commit or rollback record success only after driver success. If a failure leaves a known open transaction, permit cleanup and prevent commit. If the transaction vanished, invalidate it. If the state is unknown, prevent further use until the connection is replaced. Do not treat a failed commit as proof of rollback.
4. TransactionTrait::transaction() must check false from begin and commit. Roll back only its own active scope on failure. Preserve the original Throwable if rollback also fails and surface cleanup failure via the existing diagnostics mechanism where available. Exercise both Exception and Error. Ensure a nested failure cannot roll back an unrelated new scope.
5. **Chipstars companion** In D/Extensions/CustomConnectionWrapper.php clear queued callbacks and active transaction diagnostics on invalidation. Retain forceResetTransactionState() for the pin. Check D/SavepointTransaction.php separately because its missing-transaction commit currently resets and returns before parent commit. Treat missing commit as failure, keep destructor cleanup nonthrowing, and preserve callback marks and pre-existing rollback-only state. Check D/Pool/Swoole/ConnectionHealthChecker.php so an invalidated wrapper cannot pass the zero-depth shortcut when physical state is unknown.
6. Reproduce the probe in PHPUnit. After the failure start a clean transaction on a verified healthy or replacement connection, insert a row, throw and assert row count zero. Assert abandoned callbacks never run after later successful commits. Test failed save inside a savepoint, rollback to that savepoint and successful outer commit. No generic savepoint emulation in the base wrapper.

## 03. Isolate cached statements

**Implemented with independent handles.**

**Both.** Read [prepare()](../../src/Propel/Runtime/Connection/ConnectionWrapper.php), [StatementWrapper](../../src/Propel/Runtime/Connection/StatementWrapper.php), D/Extensions/CustomConnectionWrapper.php, CustomStatementWrapper.php and ManagesPreparedStatementCacheTrait.php. The custom prepare() bypasses the parent implementation. A shallow clone shares the PDO statement and its parameter bindings.

1. Add Runtime/Connection/PreparedStatementIsolationTest.php and corresponding CustomConnectionWrapperTest cases. Run with caching off and on. Warm the Chipstars cache through its configured threshold. Test the probe, then prepare A and B before executing either, bind 11 and 22 to the same placeholder, execute in reverse order and verify each value. Closing A must leave B usable.
2. Establish the safe reference behavior by preparing a separate driver statement per caller. Cache only immutable preparation information until a safe reuse mechanism is proven. Bypass reuse for nonempty driver options and internal health checks. Never return the same live wrapper or clone a wrapper containing an active driver handle.
3. If retaining handle reuse, give each caller a distinct wrapper with exclusive ownership from prepare through its entire usable lifetime. An old wrapper may execute again after closeCursor(). Do not return its handle to the cache merely on cursor close. Prove that no borrower, fetcher, reference binding or driver option can survive into another execution. Discard handles with unsafe bindings, failed execution or failed cleanup. If safe reuse cannot be demonstrated, keep independent preparation and report the performance cost and any cache contract change for review.
4. Verify cache eviction, disposal, clearing after failure, disabled caching, SQL shape diagnostics, internal context bypass, early iteration exit, live fetchers, stale bindParam references and rebinding. Run existing warmup and eviction tests unchanged for any optimization claiming equivalent caching. Avoid retaining wrappers through a cache ownership cycle.
5. Benchmark repeated identical reads and interleaved reads on each target driver. Record prepares, executions, memory and elapsed time. Only enable reuse after correctness tests pass. Avoid implementing two independent cache policies in the same patch.

## 04. Repair collection indexes

**Implemented.**

**Propel.** Edit [ObjectCollection](../../src/Propel/Runtime/Collection/ObjectCollection.php) and add a focused agnostic test using ordinary objects and a small typed test record with a mutable hashCode(). Keep the existing database-backed ObjectCollectionTest cases for implicit identity repair.

1. For append use the actual integer key from array_key_last() after insertion. An empty collection assigned at 5 and then appended must expose keys 5 and 6. Verify lookup, replacement at 5 and removal of each. Test nonmonotone integer keys too. Never pass a sparse key as an array_splice position.
2. Keep the existing exchangeArray() normalization. For stable removal locate the actual key, remove the entry, compact remaining values in iteration order and rebuild indexes on the sparse path. For unordered removal use the actual last key. Preserve the dense unique swap path. Track when duplicate or sparse state needs a rebuild so common append and swap stay constant time. Do not run array_is_list() over an entire sparse collection per append.
3. Define duplicate behavior explicitly. Use the first surviving record position for indexOfSameRecord() as documented. For exact instances preserve a valid occurrence and prefer exact identity in search(). When deleting a representative, reindex surviving duplicates. Cover same instance twice and distinct instances with the same hash. Ensure object-to-scalar replacement removes stale indexes and scalar-to-object replacement restores them. Test offsetSet, offsetUnset, pop, prepend, shift, removeObjects, clear, setData and exchangeArray.
4. Compare a fixed-seed sequence of operations with a simple reference array. After each step check actual keys, retained objects, valid lookup positions and absence of removed identities. Mark the record index dirty after explicit external key changes. Keep the existing difference between indexed-only and repairing lookups. Run ObjectCombinationCollection cases too. Update [the collection docs](../ObjectCollection.md) with miss and duplicate costs.

**Done when** the probe cases pass, the mutable-key tests still pass and inserting N distinct objects does not perform N full index rebuilds.

## 05. Reset formatter state per execution

**Implemented.**

**Propel first.** Edit [ObjectFormatter](../../src/Propel/Runtime/Formatter/ObjectFormatter.php). Extend Runtime/Formatter/ObjectFormatterWithTest.php using the existing database fixture and connection.

1. Select one known book with two reviews. Create a single BookQuery with joinWith('Book.Review') and keepQuery(false). Execute twice, compare root keys, child keys and counts. Repeat with keepQuery(true) and pooling enabled and disabled. Restore the original pooling state in finally.
2. Reset protected $objects before formatting. Keep it available for the entire row loop. In finally clear it and close the active data fetcher on normal, empty, unsupported-limit and exceptional exits. Do this for format() and formatOne() after resolving the actual fetcher. Verify close is called once. Never reset per row. Keep returned collections and their formatter metadata usable.
3. Use a test formatter that throws on the second row, then reuse it with a new fetcher. Assert no retained roots and no stale rows. Verify the one-to-many limit exception is unchanged. Check related formatters before altering shared init() or fetcher ownership.
4. In a separate optimization skip primary-key lookup and serialization in getAllObjectsFromRow() when there is no one-to-many identity map. Keep serialized keys for joined rows. Chipstars' D/Formatters/UnpooledObjectFormatter.php reads the same protected property. Do not make it private or change the key format. Test a subclass that overrides getAllObjectsFromRow().

**Done when** the second query returns the same book and both reviews, exceptions release cursors and plain queries do no formatter-level identity serialization.

## 06. Remove quadratic relationship scans

**Implemented for fresh relations with standard membership, including eligible Rivalix typed collections and the updated unpooled formatter.**

**Propel, after 04 and 05.** Split into a benchmark, a narrow optimization and a separate diff change. Do not change global contains() semantics.

1. Use the [recorded benchmark](propel-modernization.md#baseline). Create rows before timing, disable Xdebug, warm the autoloader and time only find() with hrtime(true). Use 250, 500, 1000 and 2000 persisted children. Run at least five measured samples per size and report the median, peak memory and returned child counts. Repeat with pooling on, clearing pools between independent trials. Also instrument a test collection that counts getHashCode() calls. The current failed lookup walks every prior entry. Doubling fan-out should take approximately twice the work. Use a proposed ceiling of 2.5 times the hash calls from 500 to 1000 for the optimized fixture, without a wall-clock assertion in PHPUnit.
2. Trace [ObjectBuilder::addRefFKAdd()](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php), ModelWith::init(), ObjectFormatter::getAllObjectsFromRow() and generated Book::doAddReview(). The public adder checks contains(), maintains scheduled deletions and calls doAddReview(), which appends and sets the back-reference. A formatter seen-set alone still leaves a linear miss inside the public adder.
3. First optimize only a new, empty, formatter-owned one-to-many collection populated with persisted children of stable identity. One design is a generated optional hydration adder paired with a runtime capability check. Preserve the existing public adder and doAdd method. Share generated initialization, attachment and deletion bookkeeping so they cannot drift. A runtime call to an optional generated method must guard it and fall back to the existing public adder. Any generated call to an indexed helper must also work on the oldest supported runtime. Keep eligible identities in a per-result map keyed by parent instance, relation and child identity. Do not store mutable process-wide flags.
4. Require concrete proof of eligibility before bypassing a public adder. A fresh query can return a pooled parent with an existing collection. Fall back for prepopulated or externally mutated collections, overridden adders, scheduled removals, unsaved keys, custom collection semantics and unrecognized generated versions. When eligibility cannot be established, use the public path. Test recursion through setBook(), repeated child rows, sibling joins, left joins without children, composite keys, partial flags, custom adders and no additional SELECTs. Verify an old model still runs unchanged. Report the measured gain only for eligible paths.
5. For diff(), specialize ordinary object collections only. Build temporary right-hand membership sets once for live instance IDs and current record hashes. Iterate the left in order, preserving multiplicity, model and formatter metadata using the current clone-and-clear behavior. Fall back to the original comparison for custom contains(), tuple collections and scalar values. Compare with the old algorithm on overlapping, disjoint, duplicate, unsaved and mutated inputs. Measure both work and memory.

## 07. Reduce projection hydration cost

**Implemented for supported selections on scalar and mixed models with full hydration fallback. See [projection eligibility](../Projection.md).**

**Propel, after 05.** Begin with [ActiveRecordHydrationTrait](../../src/Propel/Runtime/ActiveRecord/ActiveRecordHydrationTrait.php), [ProjectionObjectFormatter](../../src/Propel/Runtime/Formatter/ProjectionObjectFormatter.php) and ObjectBuilder::addHydrateBody(). Extend Runtime/ActiveQuery/ModelCriteriaSelectTest.php and Generator/Builder/Om/GeneratedObjectLazyLoadTest.php.

1. Preserve the full-row fallback as a reference. Measure a four-column projection on a 100-column fixture against full hydration and select(). Compare selected bytes, PHP time and peak memory separately.
2. First compute a result-local mapping of row keys, PHP names, full positions and loaded-column keys. Build it once after the projection and index type are known. Reset it on reuse or column change. Validate each row with array_key_exists() so loaded null remains distinguishable from a missing key. Never cache arbitrary projection combinations forever in a worker.
3. Then prototype an optional generated fast path only for simple scalar columns. Share the generator's conversion rules with full hydration. Use compact row positions, including reordered columns. Keep the old path for unsupported types, inheritance, custom hydrate hooks, lazy fields and any missing capability. Preserve getResolveFromRowExpression() and addHydrateColumn() overrides. Chipstars resolves enums in both.
4. Compare loaded names and values, explicit null, unloaded getter exceptions, new/modified flags, write guards, lifecycle hooks and instance-pool isolation. Read [Projection.md](../Projection.md) for existing restrictions. A model missing HYDRATE_COLUMN_NAMES must keep the documented regeneration error. Ship the fast path only if measured savings justify both paths.

## 08. Stop JSON corruption

**Implemented in Propel and verified on Rivalix log models.**

**Propel then Chipstars.** Edit ObjectBuilder::addJsonMutator(), addJsonAccessorBody() and addJsonAccessorComment(). Extend [GeneratedObjectJsonColumnTypeTest](../../tests/Propel/Tests/Generator/Builder/Om/GeneratedObjectJsonColumnTypeTest.php). Use its public test subclass to inspect raw storage.

1. Before editing, characterize PHP null separately from the string 'null' and a database NULL. Preserve existing setter storage semantics in this patch. Keep the getter's projection guard and return null for SQL NULL before calling json_decode(). Test arrays, objects, strings encoded as JSON, booleans and numbers. Document the actual scalar return types.
2. For PHP values encode into a local variable with JSON_THROW_ON_ERROR. For raw JSON input validate before assignment. Preserve the original valid numeric tokens, including 9223372036854775809 and long decimals. One precise strategy is to validate with json_decode() in throwing mode, then remove only insignificant whitespace outside quoted strings for comparison. Track escape state so spaces, escaped quotes and backslashes inside strings survive. Never re-encode a rounded float or convert a numeric token to a quoted string. Keep the existing whitespace-equivalence test. If a stricter comparison would change other dirty-tracking behavior add explicit fixtures and document the change.
3. Decode with JSON_THROW_ON_ERROR and JSON_BIGINT_AS_STRING on reads. Verify malformed JSON, invalid UTF-8, recursive objects, INF and excess depth throw and leave the old value and modified columns untouched. Keep JSON scalar string syntax distinct from malformed raw text. Do not log payloads.
4. Chipstars D/Generators/CustomObjectBuilder.php currently replaces the literal json_encode($v) call and overrides the getter. Test the generated TransactionLog and CallbackRequestLog methods. Retire the patch only when all supported generators already throw, or guard and verify the replacement count and equivalent generated behavior on both versions. Preserve enum and JsonObject/JsonList conversions. Do not rewrite stored JSON on read.

## 09. Introduce accurate types in small batches

**Propel generator and runtime in separate changes.** Start with INTEGER, VARCHAR and BOOLEAN on a miniature schema. Leave other families unchanged until covered by their own fixtures.

1. Generate a matrix of nullable, required, defaulted, auto-increment and lazy columns. Capture getter results and exceptions on new, hydrated, projected and cleared objects. Test valid numeric driver strings and invalid input such as setId('abc'). Inspect consumer subclasses for property redeclarations and overridden signatures.
2. Add a generator-only final readonly value object describing storage type, public input, getter result, null/default policy and binding strategy. Derive these from the column and existing null guard and fallback helpers. A required database value may be absent on a new model. Retain the current unset exception or fallback. Do not infer the getter contract from isNotNull() alone.
3. Apply the result first to documentation and generated storage, then accessors, then mutators. Check ObjectBuilder::addDefaultAccessorComment(), addDefaultAccessorOpen(), addMutatorOpenOpen() and addHydrateBody(). Preserve custom type hints, visibility, parameter names, explicit nullable defaults and fluent returns. Validate conversions at hydration and assignment boundaries. Check integer overflow, decimal precision, false versus zero, UUID representation, temporal precision and enum defaults before expanding the matrix. Never cast invalid input to zero.
4. Independently inventory every constructor call for [PreparedStatementDto](../../src/Propel/Runtime/ActiveQuery/SqlBuilder/PreparedStatementDto.php) and every parameter producer feeding PdoAdapter::bindValues(). Collect actual shapes for typed literals, column references, expressions and nulls. Add verified shapes and native private properties first. Keep getSqlStatement(), getParameters() and constructor call compatibility. Chipstars D/Extensions/CustomSelectExecutor.php modifies SQL and parameters then constructs another DTO. Verify unchanged placeholder order and binding types.
5. Add a representative generated fixture set to a separate analysis run. Fix diagnostics by source category. Remove a global exemption only after its affected paths pass. Keep raising strictness separate from generator behavior changes. Review every baseline diff for removals only.

## 10. Protect schema round trips before optimizing introspection

**Propel with Chipstars verification.** Keep correctness and query reduction in separate commits. Start with Generator/Reverse/PgsqlSchemaParserTest.php, MysqlSchemaParserTest.php and the matching platform migration tests.

1. On a disposable PostgreSQL 18 database create representative tables with timestamp and timestamptz, precision and defaults, a partitioned parent, local unique indexes and a partitionPkMode none fixture. Compare reverse-engineered logical and SQL types against the declared schema. Generate a second diff after applying the intended schema once. It must contain no changes. Never apply a proposed destructive diff to application data.
2. In [PgsqlSchemaParser::addColumns()](../../src/Propel/Generator/Reverse/PgsqlSchemaParser.php) preserve the timestamp family and actual SQL type separately, following the existing native-type handling. Verify the comparator treats equivalent spellings consistently and detects real timezone changes. Keep D/Generators/CallbackLoggingSchemaParser.php until the pin and candidate both round-trip affected tables. Its MySQL delegation must keep working. Preserve protected override signatures.
3. For addIndexes() load ordered index metadata in one query per table. Join pg_index to pg_class and pg_am. Expand indkey with ordinality and join pg_attribute by table OID and attribute number. Pair indclass by position, account for vector lower bounds and retain nondefault operator classes. Separate included attributes using indnkeyatts. An attribute number of zero requires expression handling. Preserve predicates and sort order. If a form cannot be represented, report it explicitly and prevent a lossy migration. Use the same attribute map for primary keys or one ordered primary-key query.
4. For MySQL collect column comments alongside columns using SHOW FULL COLUMNS or a single parameterized metadata query. Read SHOW INDEX once per table, group by Key_name and order by Seq_in_index. Route PRIMARY to primary-key metadata and preserve prefix lengths, uniqueness and supported vendor fields. Verify exact table-name matching with underscores in names. Keep parser state scoped to a single parse.
5. Instrument statement execution. At fixed table count, doubling columns and index parts must not double catalog queries. Compare defaults, comments, foreign keys, index metadata and second diffs against the baseline. Run both driver suites.

## 11. Retrieve PostgreSQL generated IDs directly

**Implemented for single native PostgreSQL auto-increment integer keys.** Keep the portable regression test and add automated driver coverage for partition routing and suppressed inserts.

**Propel generator.** Compare [ObjectBuilder::addDoInsertBodyRaw()](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php) with Runtime/ActiveQuery/SqlBuilder/InsertQuerySqlBuilder.php and QueryExecutor/InsertQueryExecutor.php. Keep the existing runtime path intact.

1. Write generated-SQL and execution tests first. Cover one auto-generated integer key, identity and sequence-backed tables, allowed explicit ID, no generated key, partition routing and an insert with no values. Keep composite and unusual key paths unchanged until covered.
2. Determine eligibility before emitting SQL. At generation time use the PostgreSQL platform and quote the column with the existing platform helper. Append RETURNING only to the appropriate insert. Generate SQL using existing APIs available on the oldest runtime. Preserve explicit-ID checks, placeholder order, logging and transaction ownership.
3. Fetch the returned value on that statement immediately after execute. Use a numeric row fetch when supporting the older fetchColumn() contract. Validate a populated, non-null, correctly ranged identity before assignment. Close the cursor in finally. Throw on a missing row. Never issue a second insert or silently turn missing data into ID zero. Retain the MySQL lastInsertId path.
4. Assert generated model ID equals the persisted ID, the object exits new state, and subsequent same-SQL insertions are independent. Compare query traces and IDs under both runtime versions.

## 12. Add optional cursor pagination

**Propel feature proposal.** Keep [PropelModelPager](../../src/Propel/Runtime/Util/PropelModelPager.php) and paginate() intact. Start with a separate typed helper accepting a ModelCriteria, an ordered list of validated column/direction pairs, a positive page size, optional last values and an optional connection. Return items, hasMore and an optional next position. Keep cursor transport and application authorization outside the ORM.

1. Clone the criteria and preserve its filters, aliases, parameters and selected connection. Require a unique order ending in a complete key. Reject unsupported nullable expressions, missing ordering columns in projections, grouping, ambiguous joins and pre-existing offsets until separately supported. Do not silently drop sort clauses.
2. Use bound criteria for the lexicographic condition. For descending created_at and ascending id, generate the equivalent of `created_at < :t1 OR (created_at = :t2 AND id > :id)` grouped under existing filters. Use distinct placeholders. Generalize by equating all preceding keys and comparing the current one in its direction. Validate arity and value types.
3. Fetch page size plus one without COUNT. Drop the extra row and derive the next values from the last returned item only when more exist. Test ties, empty and exact pages, mixed order, composite keys, malformed positions and unchanged source criteria. Concatenated pages must match a single ordered query on stable data. Add explicit null ordering only with a tested truth table on both drivers.
4. Capture execution plans and timing for first and deep pages with matching indexes. Document behavior when sort keys change between requests.

## 13. Add bulk writes in two stages

**Propel feature proposal.** Begin with insert-only rows sharing one column set. Implement upsert separately. Use the existing SQL builder, parameter binding and executor conventions. Keep model save() unchanged.

1. Define a typed builder input using table metadata, a nonempty ordered column list and a list of rows. Return zero for empty input. Validate all rows before writing. Reject unknown, duplicate or missing columns. Preserve omitted defaults separately from explicit null. Convert via the same binders as single-row writes.
2. Generate unique bound placeholders per cell. Compute chunk size from configured row and parameter limits and column count. Also bound statement size. Make limits injectable for deterministic tests. Quote identifiers through the platform. Define atomicity explicitly. Join a caller-owned transaction without committing it. When owning a multi-chunk operation, roll back all chunks on failure.
3. Document that direct bulk SQL bypasses model hooks and object validation. Require an explicit policy for affected instance pools and dependent caches. Do not infer contiguous IDs or successful input count from driver affected-row counts.
4. Test chunk boundaries, decimal and UUID round trips, JSON, embedded quotes, later-chunk constraint failures and outer rollback. Only then add PostgreSQL ON CONFLICT and MySQL ON DUPLICATE KEY UPDATE separately. Reject conflict semantics that a driver cannot guarantee. Require explicit update columns and never default to overwriting ledger values.

## 14. CI and platform cleanup

**Propel.** Update [CI](../../.github/workflows/ci.yml) and [README](../../README.md) independently from any adapter removal.

1. Add projection pushes and keep pull requests and manual runs. Replace every obsolete PHP job, including static checks, with PHP 8.5. Remove obsolete Symfony constraints and legacy database conditionals. Use supported Composer dependency ranges and a lockfile job. Check that the selected CI runner and service images actually start.
2. Run independent agnostic, SQLite, PostgreSQL 18 and MySQL 8.0 and 8.4 jobs. Wait for healthy services, verify server versions and build the right fixtures in each job. Keep Xdebug off for database tests. Run lint, static analysis and style checks separately. Preserve failing test names and logs without exposing credentials. Verify the workflow on a pull request.
3. Before deleting platforms inventory adapter registration, generator config, schema types, command options, tests and consumers. Deliver an impact list first. Remove only confirmed unused backends in separate reviewed changes. Retain SQLite development support. Do not delete shared dialect logic or compatibility tests to obtain a passing build.

## Compatibility matrix and handoff

The table describes release gates. The [verification record](propel-modernization.md#verification-record) identifies the checks already run and their limits.

| Models | Runtime | Required evidence |
| --- | --- | --- |
| Committed Chipstars | Locked pin | Baseline tests, generated API and SQL behavior |
| Committed Chipstars | Candidate | No new failures or required regeneration for existing APIs |
| Regenerated with candidate and custom builders | Oldest active consumer runtime | Classes load, no missing helpers, existing reads and writes work |
| Regenerated with candidate and custom builders | Candidate | New behavior, projection guards, enum conversion, collection and pool semantics |

Run each cell in a separate process. Verify actual loaded paths and revisions. Use a disposable output directory or checkout for regeneration. Run representative model construction, hydration, save inside a rolled-back test transaction, joins, select(), project(), findPk(), custom table replacement and grouped statistics. Verify the custom table-map pool and unpooled reads remain isolated. If another brand uses an older runtime than the Chipstars pin, include that revision before claiming backward compatibility.

End each assignment with a short record of the starting revisions, reproduction, changed files, tests run and counts, remaining baseline failures, measurements, unverified drivers or matrix cells, consumer dependencies and rollback procedure. A documentation task ends after validating its links and commands. An implementation task ends only after the relevant behavior is verified or a concrete blocker is recorded.
