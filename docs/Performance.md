# ORM performance and compatibility

Measured 2026-12-20 with PHP 8.5.12 and Xdebug off. These small local benchmarks isolate ORM and driver costs. They do not predict production request latency.

## Reproduce the ORM comparison

Run from the Propel root with development dependencies installed.

```sh
XDEBUG_MODE=off php tests/bin/benchmark-orm.php --check
```

The [benchmark](../tests/bin/benchmark-orm.php) generates its own models and creates an in-memory SQLite database. It warms each case once with SQL counting enabled, then takes the median of five timed samples with debug off. Fixture creation, query construction, garbage collection, pool clearing and result checks are outside the timed section. Peak bytes are the maximum increase in PHP memory during a measured sample. Identity work counts calls to the child model's hashCode().

For a baseline, copy the same script and its sibling `benchmark/` directory into a disposable checkout of `9aae1c8e2` and omit `--check`. The check rejects more than 2.5× as many hashes at 1,000 children as at 500, with pooling both on and off. No elapsed time threshold is enforced.

| Case | Baseline ms | Updated ms | Baseline peak bytes | Updated peak bytes | SQL |
| --- | ---: | ---: | ---: | ---: | ---: |
| 500 joined children | 48.899 | 3.879 | 173,680 | 175,224 | 1 |
| 1,000 joined children | 187.061 | 7.480 | 334,832 | 336,376 | 1 |
| 2,000 joined children | 734.465 | 14.991 | 657,136 | 658,680 | 1 |
| 2,000 joined children with pooling | 731.158 | 14.182 | 694,272 | 695,816 | 1 |
| Disjoint diff of two 2,000-object collections | 1,491.160 | 2.963 | 850,432 | 406,048 | 0 |
| Full objects, 2,000 rows of 100 columns | 46.435 | 47.632 | 10,139,376 | 10,139,408 | 1 |
| Partial objects, 4 of 100 columns | 31.128 | 8.079 | 4,735,144 | 3,981,472 | 1 |
| Scalar select, same four columns | 1.898 | 1.880 | 984,536 | 984,536 | 1 |

At 2,000 children, join hash calls fell from 2,003,000 to 4,000. The disjoint diff fell from 4,008,000 to 6,000. The full-row and scalar cases are controls. The measurements include fetching and formatting. No network bytes or production queries were measured.

## Which code benefits

| Change | Existing generated models | Regenerated models |
| --- | --- | --- |
| Ordinary ObjectCollection differences | Yes | Yes |
| Projection mapping once per result | Yes, with projection metadata and the standard hydration trait | Yes |
| Indexed one-to-many joins | Public adder fallback | Eligible fresh collections with the standard ObjectFormatter |
| Compact scalar projections | Full-row fallback | Supported scalar selections from eligible models with numeric rows |

See [collection behavior](ObjectCollection.md) and [projection behavior](Projection.md). Rivalix's updated UnpooledObjectFormatter delegates the join loop to Propel and overrides `populateRow()` to keep reads independent of the instance pool. On older runtimes it retains its own loop.

## Rivalix ORM measurements

Run `XDEBUG_MODE=off php core/tools/benchmark-orm.php` from the Rivalix brand root. The command uses the installed package and current models. It measures PHP work with synthetic rows, PostgreSQL SQL generation and an in-memory SQLite statement for binding. Each result is the median of five rounds after warmup. Database execution time and network latency are excluded.

| Work per sample | Before (µs) | After (µs) |
| --- | ---: | ---: |
| User SQL for one ID | 153.7 | 118.3 |
| User SQL for 100 IDs | 179.7 | 124.3 |
| Bind one ID | 1.1 | 0.9 |
| Bind 100 IDs | 81.3 | 70.3 |
| Project Nick and Id for 1,000 users | 10,511 | 3,386 |
| Unpooled transaction with 250 logs | 13,817 | 3,356 |
| Unpooled transaction with 500 logs | 50,212 | 6,851 |
| Unpooled transaction with 1,000 logs | 193,581 | 14,089 |

The comparison starts at Propel `af16d675e`. Both runs used the working Rivalix Transaction model with its generated relation helper. The second run used the local Propel sources, updated core formatter and timestamp trait, and a temporary copy of Base/User with the generated subset helper. The existing User model still took about 10.5 ms. Reproduce the projection gain by regenerating with the updated builder in an isolated checkout. No bulk model refresh was performed.

SQL construction bypasses the quoted-string scanner for unquoted expressions. Binding reuses only the most recent column metadata within one call. Neither optimization needs regenerated models. Every value is still bound separately.

## PostgreSQL generated IDs

Regeneration enables `INSERT … RETURNING` for single native auto-increment SMALLINT, INTEGER and BIGINT keys mapped to PHP int, integer or string. Empty inserts use `DEFAULT VALUES`; a table with a required object-typed column binds it on every insert, so its model has no `DEFAULT VALUES` branch. The generated code checks the returned integer and closes the cursor even on failure. MySQL, composite keys and other mappings retain their previous retrieval paths. Restoring the previous generated files rolls back the SQL change.

## Reproduce the PostgreSQL comparison

From the Rivalix brand root run the following command. The script loads the installed Propel package and the working core wrapper. It reads only the local test configuration, requires localhost or 127.0.0.1 and casino_test, and uses a read-only PostgreSQL session.

```sh
XDEBUG_MODE=off php core/tools/benchmark-pgsql-prepares.php
```

The benchmark alternates three strategies, warms each once, then reports medians of seven rounds of 300 iterations. Every returned value is checked. The indexed lookup uses pg_catalog.pg_class. The overlapping case leaves the first result partially consumed while the second executes.

| PostgreSQL 18.6 | Indexed lookup µs | Two overlapping reads µs |
| --- | ---: | ---: |
| Separate named prepares | 147.6 | 220.8 |
| Single-call parameterized execution | 91.1 | 115.7 |
| Local reuse with one exclusive handle per active cursor | 54.4 | 75.8 |

Rivalix core's normal read and write managers and Swoole connections now set `Pdo\Pgsql::ATTR_DISABLE_PREPARES` to true with `PDO::ATTR_EMULATE_PREPARES` false. Every caller still receives an independent statement. SQL and bound parameters travel together. The local reuse case is a control for loops with explicit ownership. No shared handle cache was introduced. MySQL configuration and Propel's generic driver defaults are unchanged.

To roll back the PostgreSQL option, restore the previous connection attributes in both Rivalix managers and recycle existing connections. Keep independent statement ownership. To roll back generated optimizations, restore the previous generated files. The patched runtime supports their existing public methods. No schema change is required.
