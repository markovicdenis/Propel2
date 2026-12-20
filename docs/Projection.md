# Partial Model Projections

`ModelCriteria::project()` selects a small set of root-table columns while
still returning model objects. It is intended for read paths such as list and
GraphQL responses where loading every column would be wasteful.

Unlike `select()`, which returns scalar values or arrays, `project()` returns
explicitly partial model objects. A partial object knows exactly which columns
were loaded and refuses to treat missing data as a stored `NULL`.

## Fetch one value or row

Use a typed fetch when the caller only needs a value or a few fields. The methods run one query with a limit of one, use the normal pre-select hook and query executor, and close the fetcher in a finally block. They bypass model hydration, formatters, collections and the instance pool. Existing generated queries inherit them without regeneration.

```php
$user = UserQuery::create()->filterById($id);
$nick = $user->fetchString('Nick', $connection);
$blocked = $user->fetchBool('Blocked', $connection);

// When both fields are needed, read them together in one call.
$row = $user->fetchRow(['Nick', 'Blocked'], $connection);
$cap = CasinoPromotionQuery::create()->filterById($promotionId)->fetchDecimal('WinCap', $connection);
```

| Method | Return type | Accepted non-null driver values |
| --- | --- | --- |
| `fetchInt` | `?int` | Native integers and canonical integer strings in PHP's range |
| `fetchDecimal` | `?string` | Integers or plain signed decimal strings, keeping every fractional digit |
| `fetchBool` | `?bool` | Booleans, integer or string 0 and 1, and lowercase t, f, true and false |
| `fetchString` | `?string` | Strings, including the empty string |
| `fetchFloat` | `?float` | Finite numeric values and numeric strings for approximate quantities |
| `fetchRow` | `?array` | Scalar driver values and null, keyed by the requested PHP column names in order |

A scalar fetch returns null for either SQL NULL or a missing row. Use `fetchRow(['Nick'])` to distinguish `['Nick' => null]` from a missing row, which returns null. Row values retain their driver types. The scalar methods throw `Propel\Runtime\Exception\UnexpectedValueException` on incompatible values. For exact amounts, use a decimal database column and `fetchDecimal()`. A float from the driver is rejected because the original decimal digits cannot be recovered.

Pass a nonempty list of distinct root model PHP names to `fetchRow()`. The scalar methods take one PHP name. Raw expressions, wildcard columns and extra selections such as `select()`, `project()`, `withColumn()` and eager loading are unsupported. Custom executors must return numeric rows in the selected order. Filtering, ordering, aliases and offsets apply to the cloned query. The original query stays reusable even with `keepQuery(false)`. Pass the current transaction connection explicitly for reads that must see its writes. Without one the query uses the configured read connection.

## Model requirements and hydration

The table map must define `HYDRATE_COLUMN_NAMES` in normal hydration order. Regenerate models that lack this metadata before using `project()`. Existing projection-capable models continue to work.

ProjectionObjectFormatter compiles a column mapping once per result. Changing the selected columns, class, index type or data fetcher rebuilds the plan. Every row must contain the selected keys, including those whose value is SQL NULL.

Regenerated models can hydrate numeric projections directly when all selected columns have supported scalar conversions. A mixed model can project an ID and a name even if it also has timestamps. Selecting an unsupported position uses full hydration. Lazy columns remain unavailable for projection. Associative rows, inheritance, post-hydration behavior and incompatible overrides keep their existing paths. Both paths reset omitted properties and preserve write protection.

The generator uses a separate `hydrateProjectedSubset()` method for mixed models so older runtimes safely ignore it. A class overriding `hydrate()` must explicitly implement its equivalent initialization in a non-private `beforeCompactProjectionHydration(): void` on that same class to opt in. Rivalix uses this hook to record the fetch time. Keep full hydration if custom logic needs the full row.

[Performance measurements and commands](Performance.md)

## Basic usage

```php
$books = BookQuery::create()
    ->filterByIsbn('9780000000001')
    ->project(['Title', 'PublishedAt'])
    ->find();

foreach ($books as $book) {
    echo $book->getTitle();
}
```

All primary-key columns are added automatically. In the example above the
loaded columns are `Id`, `Title`, and `PublishedAt`, even though only the last
two were requested.

The projection accepts normal Propel column identifiers, including PHP names:

```php
BookQuery::create()->project('Title');
BookQuery::create()->project(['Book.Title', 'Book.PublishedAt']);
```

Projection results do not enter Propel's normal instance pool. A later full
query therefore cannot accidentally reuse a partial object.

## Working with a partial object

```php
$book = BookQuery::create()->project('Title')->findOne();

$book->isPartial();                 // true
$book->getLoadedColumns();          // ['Title', 'Id']
$book->isColumnLoaded('Title');     // true
$book->isColumnLoaded('Isbn');      // false
$book->toArray();                   // contains only Id and Title
```

Accessing a scalar column that was not selected throws a `PropelException`.
This is important because an unselected column must never be mistaken for a
database `NULL`.

```php
$book->getIsbn(); // throws: Isbn was not selected for this partial model
```

If the full object is needed, reload it explicitly. Reloading replaces the
partial state with full-object state.

```php
$book->reload();
$book->getIsbn(); // now safe
```

Partial objects cannot be saved. Reload before changing and saving one:

```php
$book->setTitle('New title');
$book->save(); // throws

$book->reload();
$book->setTitle('New title');
$book->save(); // safe
```

For the same reason, `ModelCriteria::update()` rejects projected objects when
called with `forceIndividualSaves: true`. Use a normal direct update or load
full models first.

## Supported query shape

Version one supports only a flat selection from the root model table. The
following combinations are rejected:

- `join()`, `joinWith()`, `with()`, and relation hydration
- `withColumn()` and other virtual/as-columns
- select subqueries
- grouped or `HAVING` queries
- lazy-loaded columns

For example, keep a relationship query as a normal object query:

```php
// Not supported: a projection has no multi-model hydration plan.
BookQuery::create()
    ->joinWith('Book.Author')
    ->project('Title')
    ->find();

// Use normal hydration instead.
BookQuery::create()
    ->joinWith('Book.Author')
    ->find();
```

Lazy-loaded columns are deliberately excluded from projection hydration. Their
normal loading behaviour depends on a full persisted object and must remain a
separate query.

## Criteria reuse

`project()` and `select()` represent different result shapes.

- Calling `select()` after `project()` clears the projection and returns the
  normal scalar/select result.
- Calling `project()` after `select()` replaces the scalar selection with a
  partial-model projection.
- `clear()`, `count()`, and `exists()` do not leave a projection configured on
  a subsequent query.

This makes criteria clones and reused query objects safe for count and exists
paths.

## GraphQL integration

The Chipstars GraphQL model resolver uses `project()` automatically only when
all of these are true:

- the selection contains direct scalar columns of the root model only;
- no joins, grouping, subquery, custom select, or virtual columns are present;
- the resolver is not returning the model itself and does not mutate result
  objects;
- the generated table map exposes `HYDRATE_COLUMN_NAMES`.

Relations, computed GraphQL fields, and result-shaping query mutations fall
back to normal full-model hydration. This keeps the optimisation transparent to
GraphQL callers while preserving model safety.

## Performance model

Projection uses generated table-map metadata and a hydration plan cached once
per model class in the PHP process. It does not use reflection. Per row, it
maps selected values into the generated model's normal hydration order and
then delegates conversion of enums, UUIDs, dates, and database-specific types
to the normal generated `hydrate()` method.

The main benefit comes from selecting and transferring fewer database columns;
the small in-process hydration-plan lookup is negligible in comparison.
