> Historical investigation of the projection branch. For current implementation status, measurements and open work, use the [modernization roadmap](propel-modernization.md).

I investigated the `projection` branch at `baad6509d`, including the runtime, query builders, generated models, collections, database adapters, schema reverse engineering, and static analysis configuration.

**My recommendation is to modernize this fork incrementally, starting with correctness, relationship hydration performance, and generated model type safety.** There are substantial improvements available without redesigning the ORM or breaking existing casino models.

I also reproduced several issues locally on PHP 8.5.12. No repository files were changed.

## 1. Executive summary

| Priority | Improvement | Impact | Effort |
|---|---|---|---|
| P0 | Fix transaction state desynchronization | Critical correctness | Medium |
| P0 | Fix collection identity index inconsistencies | Data correctness | Medium |
| P0 | Prevent silent JSON corruption | Data integrity | Low |
| P1 | Eliminate quadratic relationship hydration | Very high performance | Medium |
| P1 | Fix formatter state leaking between queries | Correctness and memory | Low |
| P1 | Generate genuinely typed model properties and methods | Very high type safety | High |
| P1 | Modernize CI for PHP 8.5 and target databases | Reliability | Medium |
| P1 | Optimize partial model hydration | High performance | Medium |
| P2 | Unify PostgreSQL generated ID retrieval | Performance and correctness | Medium |
| P2 | Add cursor pagination | High for large datasets | Medium |
| P2 | Add typed bulk operations | High for write-heavy workloads | High |
| P2 | Improve schema introspection | Migration performance | Medium |
| P3 | Remove obsolete database support | Maintainability | Medium |
| P3 | Raise static analysis strictness | Long-term quality | High |

## 2. Performance findings

### 2.1 Relationship hydration has quadratic complexity

**This is the most significant measured performance issue I found.**

Generated relationship methods effectively perform this operation:

```php
if (!$this->collReviews?->contains($review)) {
    $this->doAddReview($review);
}
```

The collection already maintains identity indexes. However, when a record isn't found in the index, `indexOfSameRecord()` falls back to scanning the entire collection to account for objects whose primary keys may have changed.

Every new distinct child therefore triggers another increasingly expensive scan.

Relevant code:

- [ObjectBuilder.php:5212](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php)
- [ObjectCollection.php:478](../../src/Propel/Runtime/Collection/ObjectCollection.php)
- [ObjectCollection.php:822](../../src/Propel/Runtime/Collection/ObjectCollection.php)

#### Measured results

I ran a real `BookQuery::create()->joinWith('Book.Review')->find()` using generated bookstore models, in-memory SQLite, disabled instance pooling and Xdebug disabled.

| Related records | Median execution time |
|---:|---:|
| 50 | 1.1 ms |
| 250 | 14.2 ms |
| 500 | 51.5 ms |
| 1,000 | 188.9 ms |
| 2,000 | 744.4 ms |

Doubling the number of records approximately quadruples execution time.

I also isolated the collection operations without SQL.

| Records | Generated `addReview()` | Indexed membership and append |
|---:|---:|---:|
| 500 | 52.3 ms | 0.5 ms |
| 1,000 | 174.9 ms | 1.0 ms |
| 2,000 | 704.1 ms | 2.1 ms |

The indexed comparison excludes relationship synchronization, so it represents the optimization opportunity rather than a guaranteed application speedup.

#### Recommended solution

Introduce a dedicated relationship hydration path that:

- Uses indexed identity lookups for records being hydrated.
- Avoids repeatedly checking unchanged persisted identities.
- Maintains bidirectional relationships.
- Preserves duplicate prevention.
- Keeps the existing defensive lookup behavior for externally mutated objects.

The existing `containsSameRecordIndexed()` provides a useful foundation.

I would specifically avoid globally replacing `contains()` with indexed-only lookups because primary keys can change after insertion.

### 2.2 ObjectFormatter performs unnecessary work

[ObjectFormatter.php:126](../../src/Propel/Runtime/Formatter/ObjectFormatter.php)

Every hydrated object currently executes:

```php
$pk = $obj->getPrimaryKey();
$serializedPk = serialize($pk);
```

This happens even for ordinary queries without one-to-many relationships.

For one-to-many queries, primary key serialization also happens again in `format()`.

Recommended improvements:

- Skip identity tracking entirely for ordinary object queries.
- Calculate identity once per row when needed.
- Use efficient scalar identity keys where semantics permit.
- Reserve composite-key serialization for composite keys.
- Avoid unnecessary hydration-chain initialization.

This affects one of the most frequently executed paths in the ORM.

### 2.3 Partial projections still hydrate a full-width row

The existing projection implementation is a good feature, particularly for GraphQL and list endpoints.

However, [ActiveRecordHydrationTrait.php:76](../../src/Propel/Runtime/ActiveRecord/ActiveRecordHydrationTrait.php) constructs a full-width row for every projected record.

```php
$fullRow = array_fill(0, $plan['hydrateColumnCount'], null);
```

It then assigns the selected columns and invokes the regular hydrator:

```php
$this->hydrate($fullRow);
```

For a table with 100 columns and a projection requesting four, Propel still allocates a 100-element array and runs the regular hydration logic.

The SQL bandwidth savings remain valuable, but PHP-side processing can improve considerably.

#### Recommended design

Generate specialized projection hydration logic that operates directly on selected columns.

Conceptually:

```php
foreach ($columns as $position => $column) {
    match ($column) {
        'Id' => $this->id = $row[$position],
        'Title' => $this->title = $row[$position],
        // Generated column-specific conversions.
    };
}
```

Cache the projection mapping once per query and reuse it across rows.

Preserve the existing fallback for older generated models and all protections against accessing unloaded fields.

### 2.4 Collection differences can also become quadratic

[Collection.php:459](../../src/Propel/Runtime/Collection/Collection.php)

`diff()` iterates one collection and calls `contains()` on the other.

With the current missing-record fallback, comparing two large disjoint object collections becomes O(n × m).

For object collections, build a temporary identity lookup once and perform indexed comparisons. Preserve the existing identity semantics for unsaved and mutated records.

This matters particularly when synchronizing large many-to-many relationships.

## 3. Correctness issues

### 3.1 Transaction state can become desynchronized

**I would fix this first because the casino projects perform financially sensitive operations.**

[ConnectionWrapper.php:233](../../src/Propel/Runtime/Connection/ConnectionWrapper.php)

The wrapper maintains its own transaction depth independently of PDO.

If the underlying transaction disappears, `rollBack()` and `commit()` can leave the nesting counter unchanged.

I reproduced this sequence using an in-memory database:

1. Start a transaction through `ConnectionWrapper`.
2. Roll back the underlying connection directly, simulating loss of the physical transaction.
3. Call the wrapper's rollback.
4. Start another transaction through the wrapper.
5. Insert a record and throw an exception.

The result was:

| State | Actual result |
|---|---:|
| Wrapper transaction depth after first rollback | 1 |
| Physical transaction active | False |
| Records remaining after subsequent exception | 1 |
| Final wrapper transaction depth | 2 |

The subsequent write survived the exception.

This is a controlled reproduction of the wrapper defect. I have not established which production database failure scenarios trigger it in the casino applications.

#### Recommended solution

- Increment transaction depth only after a successful physical begin.
- Detect disagreement between wrapper depth and physical transaction state.
- Reset invalid transaction state and throw a clear exception.
- Never silently report a successful commit when an expected physical transaction has disappeared.
- Test exception handling, connection loss, failed commits and nested rollbacks on both supported databases.

Keep the existing nested rollback semantics until a separate decision is made about savepoints.

### 3.2 Collection indexes can return incorrect positions

[ObjectCollection.php:632](../../src/Propel/Runtime/Collection/ObjectCollection.php)

I reproduced this:

```php
$collection[5] = $first;
$collection[] = $second;
```

The actual array keys are `5` and `6`.

`indexOfInstance($second)` returns `1`.

The implementation uses:

```php
$pos = count($this->data) - 1;
```

That assumes contiguous integer keys, while `offsetSet()` permits arbitrary integer offsets.

I also reproduced:

```php
$collection[] = $object;
$collection[] = $object;
$collection->pop();
```

The collection still contains one occurrence, but `containsInstance($object)` returns `false`.

#### Recommended solution

Define and enforce collection invariants consistently:

- Decide whether `ObjectCollection` guarantees a dense list.
- Preserve correct indexes across replacement, removal, append and duplicate entries.
- Explicitly define duplicate identity behavior.
- Add randomized mutation tests comparing indexed operations against a straightforward reference implementation.

The current documentation also describes some lookups as O(1), although missing entries can trigger a full scan.

### 3.3 Reusing a query can return an empty result incorrectly

[ObjectFormatter.php:35](../../src/Propel/Runtime/Formatter/ObjectFormatter.php)

I reproduced this with a book containing two reviews:

```php
$query = BookQuery::create()
    ->joinWith('Book.Review')
    ->keepQuery(false);

$first = $query->find($connection);
$second = $query->find($connection);
```

| Configuration | First execution | Second execution |
|---|---:|---:|
| `keepQuery(true)` | 1 | 1 |
| `keepQuery(false)` | 1 | 0 |

The formatter retains its `$objects` identity map across executions.

The fix should scope this map to one formatting operation and release it after completion, including exceptional exits.

This will also reduce unnecessary object retention in long-running workers.

### 3.4 JSON setters silently corrupt invalid data

[ObjectBuilder.php:2369](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php)

The generated JSON setter currently performs unchecked decoding and encoding.

I generated a model and reproduced these results:

| Input | Stored property |
|---|---|
| Invalid JSON `"{bad"` | String `"null"` |
| `{"id":9223372036854775809}` | Scientific notation with lost precision |
| Array containing `INF` | Boolean `false` |

These are particularly dangerous failure modes for payment metadata, configuration and external provider payloads.

Recommended changes:

- Use `JSON_THROW_ON_ERROR`.
- Preserve large integer precision.
- Define explicit behavior for SQL `NULL` and JSON `null`.
- Avoid destructive decode/encode cycles for valid raw JSON where possible.
- Ensure failed conversion leaves the existing model unchanged.
- Test JSON scalars, arrays, objects, invalid UTF-8 and numeric boundaries.

The current JSON implementation deserves a dedicated cleanup before adding more advanced JSON functionality.

## 4. Type safety

### 4.1 Generated models are the biggest remaining opportunity

Despite the PHP 8.5 requirement, generated models still contain patterns such as:

```php
protected $id;

public function getId()
{
    // ...
}

public function setId($v)
{
    // ...
}
```

I verified that the generated bookstore model accepts:

```php
$book = new Book();
$book->setId('abc');

var_dump($book->getId());
```

Result:

```text
string(3) "abc"
```

The generated getter advertises an integer return type in PHPDoc.

That is exactly the kind of discrepancy that makes static analysis less trustworthy.

Relevant generator code:

- [ObjectBuilder.php:1667](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php)
- [ObjectBuilder.php:2061](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php)
- [ObjectBuilder.php:2699](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php)

#### Target generated code

```php
protected ?int $id = null;

public function getId(): ?int
{
    return $this->id;
}

public function setId(?int $value): static
{
    if ($this->id !== $value) {
        $this->id = $value;
        $this->modifiedColumns[BookTableMap::COL_ID] = true;
    }

    return $this;
}
```

The precise getter contract must follow the existing unset-value and exception semantics of each column.

I would implement this gradually.

| Database type | Recommended PHP representation |
|---|---|
| INTEGER | `int` |
| BIGINT | `int` or validated decimal string according to range |
| DECIMAL / NUMERIC | Decimal string or explicit decimal value object |
| BOOLEAN | `bool` |
| VARCHAR / TEXT | `string` |
| UUID | Existing supported UUID value object |
| DATE / TIMESTAMP | `DateTimeImmutable` where compatible |
| JSON | Explicit JSON value contract |
| ENUM | Optionally generated backed enum |
| Binary data | Explicit binary or stream handling |

For casino balances, wager amounts and exchange rates, I would avoid introducing floating-point conversions.

### 4.2 Introduce one authoritative column type definition

Type handling is distributed across:

- Generator column definitions.
- Platform mappings.
- Generated property declarations.
- Accessors and mutators.
- Hydration.
- PDO binding.
- Query filters.
- PHPDoc generation.

This creates multiple places where type semantics can diverge.

I would introduce a generator-side immutable type description covering:

```php
final readonly class ColumnTypeDefinition
{
    public function __construct(
        public string $propertyType,
        public string $getterType,
        public string $setterType,
        public int $pdoType,
        public bool $nullable,
    ) {
    }
}
```

The actual implementation should also represent conversion and validation strategies.

Importantly, this can be implemented inside the generator without requiring older runtimes to understand a new class.

### 4.3 Replace loosely structured binding arrays

[PreparedStatementDto.php](../../src/Propel/Runtime/ActiveQuery/SqlBuilder/PreparedStatementDto.php) still has untyped properties and an `array<mixed>` parameter collection.

[PdoAdapter.php:714](../../src/Propel/Runtime/Adapter/Pdo/PdoAdapter.php) depends on parameter keys such as:

```php
$param['value'];
$param['table'];
$param['column'];
$param['type'];
```

Start by defining precise PHPStan and Psalm array shapes for every supported binding variant.

Then consider immutable binding objects where they improve clarity. Benchmark this change because allocating an object for every parameter can increase overhead on large inserts.

### 4.4 Tighten static analysis progressively

Current configuration:

| Check | Current state |
|---|---|
| PHPStan | Level 7 |
| Psalm | Level 6 |
| PHPStan baseline | 412 lines |
| Psalm baseline | 85 lines |
| Generated fixtures analyzed by PHPStan configuration | No |

[phpstan.neon](../../phpstan.neon) globally ignores missing iterable value types and unused traits, among other patterns.

[psalm.xml](../../psalm.xml) suppresses several categories, including implemented return type mismatches and uninitialized properties.

I would prioritize:

1. Removing the global missing iterable value type exemption.
2. Adding precise collection generics and binding shapes.
3. Checking generated representative models in CI.
4. Resolving property initialization inconsistencies.
5. Removing obsolete suppressions as their underlying problems are fixed.
6. Advancing PHPStan to level 8, then 9 and eventually 10.

No baseline expansion should be needed to accomplish this incrementally.

## 5. PostgreSQL 18 and MySQL 8 improvements

### 5.1 Unify PostgreSQL `INSERT ... RETURNING`

The runtime already supports PostgreSQL `RETURNING`:

- [PgsqlAdapter.php:151](../../src/Propel/Runtime/Adapter/Pdo/PgsqlAdapter.php)
- [InsertQuerySqlBuilder.php:53](../../src/Propel/Runtime/ActiveQuery/SqlBuilder/InsertQuerySqlBuilder.php)
- [InsertQueryExecutor.php:123](../../src/Propel/Runtime/ActiveQuery/QueryExecutor/InsertQueryExecutor.php)

However, the generated Active Record insertion path still generates sequence-based `lastInsertId()` retrieval through:

- [ObjectBuilder.php:7275](../../src/Propel/Generator/Builder/Om/ObjectBuilder.php)
- [PgsqlPlatform.php:1105](../../src/Propel/Generator/Platform/PgsqlPlatform.php)

I would consolidate PostgreSQL generated inserts around:

```sql
INSERT INTO account (name)
VALUES (:name)
RETURNING id
```

This removes the generated model's dependency on knowing the sequence name.

It should also support retrieving database-generated values where explicitly requested.

Keep the appropriate MySQL `lastInsertId()` path.

### 5.2 Introduce cursor pagination

[PropelModelPager.php:118](../../src/Propel/Runtime/Util/PropelModelPager.php) uses count and offset-based pagination.

For large casino transaction histories, game rounds and audit logs, introduce a separate cursor pagination API.

For example:

```php
$transactions = TransactionQuery::create()
    ->filterByUserId($userId)
    ->orderByCreatedAt(Criteria::DESC)
    ->orderById(Criteria::DESC)
    ->cursorPaginate(100, $cursor);
```

Generating SQL equivalent to:

```sql
SELECT id, created_at, amount
FROM transaction
WHERE user_id = :user_id
  AND (created_at, id) < (:created_at, :id)
ORDER BY created_at DESC, id DESC
LIMIT 101
```

With an appropriate composite index:

```sql
CREATE INDEX transaction_user_created_id
ON transaction (user_id, created_at DESC, id DESC);
```

The extra row determines whether another page exists without an exact total count.

Support mixed ordering directions and nullable sort columns explicitly. Require a deterministic unique tie-breaker.

### 5.3 Add first-class bulk operations

I would consider these additive APIs:

```php
TransactionQuery::create()->insertMany($rows);

PlayerStatQuery::create()->upsertMany(
    $rows,
    conflictColumns: ['UserId', 'Date'],
    updateColumns: ['TotalBets', 'TotalWins'],
);
```

Use database-specific implementations.

| Operation | PostgreSQL | MySQL |
|---|---|---|
| Bulk insert | Multi-row INSERT | Multi-row INSERT |
| Upsert | `ON CONFLICT` | `ON DUPLICATE KEY UPDATE` |
| Generated values | `RETURNING` | Explicit supported retrieval strategy |
| Bulk update | `UPDATE ... FROM` | Joined update |

These operations need explicit semantics around validation, lifecycle hooks, transaction ownership and instance pool invalidation.

For financial operations, I would keep conflict behavior explicit and avoid implicitly overwriting existing ledger entries.

### 5.4 Optimize schema reverse engineering

The PostgreSQL parser executes additional queries for individual index columns and operator classes.

[PgsqlSchemaParser.php:651](../../src/Propel/Generator/Reverse/PgsqlSchemaParser.php)

The MySQL parser similarly loads individual column descriptions and executes separate queries for primary and secondary indexes.

[MysqlSchemaParser.php:318](../../src/Propel/Generator/Reverse/MysqlSchemaParser.php)

Recommended improvements:

- Retrieve PostgreSQL index metadata through set-based catalog queries.
- Retrieve MySQL column comments alongside column metadata.
- Combine MySQL primary and secondary index discovery.
- Preserve index ordering, expressions, included columns and predicates.
- Add schema round-trip tests.

This should materially reduce migration-generation time on large schemas, particularly when the database is accessed over a network.

## 6. Simplify supported platforms

Given your requirements, I would formally establish this support policy.

| Platform | Support |
|---|---|
| PHP 8.5+ | Required |
| PostgreSQL 18+ | Production |
| MySQL 8.0+ | Production |
| SQLite | Development and fast tests |
| SQL Server | Remove |
| Oracle | Remove |
| Older PHP versions | Remove |

I would retain SQLite because it is useful for fast, isolated ORM tests.

Remove obsolete adapters, reverse parsers, platforms, configuration branches and corresponding compatibility tests gradually.

Keep the shared SQL abstractions where PostgreSQL and MySQL actually differ. Two supported production databases still justify a platform abstraction.

## 7. CI and overall code quality

The current [GitHub Actions workflow](../../.github/workflows/ci.yml) is substantially outdated.

It still specifies:

- PHP 7.4 and 8.2 for tests.
- PHP 8.1 for static analysis.
- Symfony 5 combinations.
- PostgreSQL 9 configuration.
- Push triggers targeting `master`.

The project now requires PHP 8.5.

The README also still advertises PHP 7.4.

### Recommended CI structure

| Job | Configuration |
|---|---|
| Static analysis | PHP 8.5, PHPStan, Psalm |
| Coding standards | PHP-CS-Fixer and PHPCS |
| Agnostic tests | PHP 8.5 |
| SQLite tests | PHP 8.5, Xdebug off |
| PostgreSQL integration | PostgreSQL 18 |
| MySQL integration | MySQL 8.0 and 8.4 |
| Generated model validation | Build, lint and analyze fixtures |
| Compatibility | Old generated models with current runtime and reverse combinations |
| Performance | Repeatable hydration and collection benchmarks |

I would establish the performance benchmarks before making optimization changes.

## 8. What I would implement first

### Phase 1 — Correctness and regression protection

- Transaction state synchronization.
- Collection index consistency.
- Formatter state reset.
- JSON conversion failure handling.
- Modern CI configuration.
- Regression tests for every reproduced defect.

### Phase 2 — Runtime performance

- Linear relationship hydration.
- Optimize object identity handling.
- Optimize collection differences.
- Specialized projection hydration.
- Benchmark memory consumption and query execution.

### Phase 3 — Type safety

- Centralize column type resolution.
- Introduce native generated property types.
- Introduce accurate getter and setter signatures.
- Improve collection generics.
- Replace unstructured query parameter types.
- Gradually strengthen static analysis.

### Phase 4 — Database modernization

- PostgreSQL generated `RETURNING`.
- Cursor pagination.
- Bulk insert and upsert APIs.
- Set-based schema introspection.
- Remove unsupported platforms.

## 9. Verification boundaries

I performed this investigation against the current checkout using PHP 8.5.12.

| Verification | Result |
|---|---|
| Generated relationship performance | Reproduced |
| SQL-backed relationship hydration | Reproduced using SQLite |
| Collection index inconsistencies | Reproduced |
| Formatter reuse defect | Reproduced |
| Transaction state desynchronization | Reproduced under controlled conditions |
| JSON conversion defects | Reproduced using freshly generated model |
| Invalid scalar model assignment | Reproduced |
| Selected agnostic PHPUnit tests | 12 passed, 34 assertions |
| Full PHPUnit suites | Not run |
| PostgreSQL 18 integration benchmarks | Not run |
| MySQL 8 integration benchmarks | Not run |
| Repository modifications | None |

**My overall assessment:** This fork has a useful foundation, particularly its projections, explicit collection identity APIs and existing PostgreSQL enhancements. The largest immediate return will come from correcting the transaction and collection defects, eliminating quadratic relationship hydration, and making generated model types trustworthy.

I would preserve compatibility with existing committed casino models throughout the modernization. A wholesale rewrite is unnecessary.


Created [docs/todo/propel-modernization.md](../../docs/todo/propel-modernization.md).

The plan includes the performance findings, type safety improvements, database modernization, regression tests and a dedicated **Chipstars upgrade checklist**.

### Chipstars investigation

Chipstars currently pins `721aac6b9`. I tested its extensions against both that version and the current Propel checkout, `baad6509d`.

| Verification | Installed | Current |
|---|---:|---:|
| Connection wrapper and savepoint tests | 20 passed | 20 passed |
| Expanded unit test selection | 28/30 | 28/30 |
| Custom builders and formatter loading | — | Passed |

Both versions have the same two existing SQL quoting test failures.

### Important additional findings

- **Prepared statement caching:** Chipstars clones cached wrappers but shares the underlying PDO statement. I reproduced interference between overlapping cursors.
- **Transactions:** Chipstars has additional recovery mechanisms, but I reproduced stale transaction depth and pending callbacks after physical transaction loss.
- **JSON:** Chipstars already protects against encoding failures through a generator override. Invalid JSON decoding remains unchecked.
- **Hydration:** Its custom unpooled formatter depends directly on Propel's protected identity map.
- **Migrations:** Its custom PostgreSQL schema parser compensates for timezone-aware timestamp handling.

All these dependencies are documented in the plan, including which changes belong in Propel and which require coordinated Chipstars changes.

**No new regression appeared in the selected unit tests.** Full PostgreSQL/MySQL integration and model regeneration remain unverified.

Only the plan was created. No Chipstars files or dependencies were changed.