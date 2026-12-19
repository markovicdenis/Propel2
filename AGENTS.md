# Propel2 fork: rules for agents and contributors

This fork (branch `projection`) is what the casino projects install as `propel/propel` `dev-projection`. Read this before changing code here.

## PHP 8.5 or later only

The project supports PHP 8.5 and later, nothing older: `composer.json` requires `php >=8.5` and `phpcs.xml` checks functions against 8.5.

Use the language: native types on every parameter, return and property, `readonly`, enums, `never`, union and DNF types, first-class callables. Do not add polyfills, `PHP_VERSION` checks or workarounds for older versions.

## Type safety comes first

We care about type safety. The goal is code whose types are true, not code that passes PHPStan and Psalm. Never make the project less safe to get a check to pass.

- Fix the cause of a PHPStan or Psalm error, never the report.
- No `ignoreErrors` patterns in `phpstan.neon`, no `@phpstan-ignore*`, no `@psalm-suppress`, no new issue handlers in `psalm.xml`.
- Do not regenerate `phpstan-baseline.neon` or `psalm-baseline.xml` to hide new errors. Regenerate only to drop entries you fixed, and check that the diff only removes lines.
- No inline `@var`, `@phpstan-var` or `@psalm-var` to override an inferred type, no `assert()` to the same end, and no casts just to silence an error.
- Never widen a type (to `mixed`, `object`, a parent class or a wider union) to get past an error. Narrow the value instead.
- When a value comes from code Propel does not control (generated models, migration classes, user classes), check it at runtime with `instanceof`, `method_exists()` or `is_*()`, and throw a `LogicException` that names the class and what it lacks. Examples: `Propel\Generator\Manager\Migration`, `AbstractFormatter::getSingleObjectFromRow()`, `UniqueValidator::validate()`.
- Prefer native types. Use PHPDoc only for what native types cannot say: generics, `class-string<T>`, `list<T>`, `array<K, V>`, array shapes. Write the precise type (`array<string, string>`, not `array`).
- Return `$this` only from a method that returns the same object. An override that returns something else declares the exact class.
- PHPStan runs at level 7 (`composer stan`) and Psalm with its baseline (`composer psalm`). Your change adds no error to either.

## Generated models from older Propel versions must keep working

Generated model classes are committed in the casino projects, and one set of models is shared by projects that pin different Propel versions. So runtime and generator changes must work in both directions.

- Runtime code must not require new methods or interfaces on generated models. Check with `method_exists()` and keep the old path working, or throw a clear `LogicException`.
- Do not add methods to `ActiveRecordInterface`: classes outside Propel implement it without `ActiveRecordCommonTrait`.
- Generated code (templates and builders) must not call runtime classes, methods or constants that older Propel releases lack.

## Generated code

- Generated code must compile without PHP deprecations. A parameter with a `null` default is declared `?Type $x = null`, never `Type $x = null`. After changing a builder or template, rebuild the fixtures and lint the result: `find tests/Fixtures -path '*build/classes*' -name '*.php' -print0 | xargs -0 -n1 php -d error_reporting=-1 -l 2>&1 | grep -v '^No syntax errors'` prints nothing.
- A behavior that patches generated code by searching for text throws when the text is not found. A silent `str_replace()` that matches nothing turns the behavior off with no error, which is how `aggregate_column_relation` stopped tracking the previous parent after a setter signature changed.

## Tests

- PHPUnit 13. Use attributes (`#[Group('database')]`, `#[DataProvider('...')]`, `#[RequiresOperatingSystem('...')]`). PHPUnit ignores docblock annotations since version 12, so a test tagged `@group database` silently runs in the wrong suite.
- Data providers are `public static` and build real objects, not mocks.
- Do not use `$this->any()` in new code: PHPUnit 13 deprecates it and 14 removes it.
- Build the SQLite fixtures once with `sh tests/bin/setup.sqlite.sh`, then run `composer test:agnostic` and `XDEBUG_MODE=off composer test:sqlite`. `composer test:mysql` and `composer test:pgsql` need a server and `tests/bin/setup.mysql.sh` or `tests/bin/setup.pgsql.sh` first.
- Run the database suites with `XDEBUG_MODE=off`. Xdebug's `develop` mode keeps the arguments of the last thrown exception alive, so a test that throws with a query open keeps its SQLite cursor, and later tests fail with "database is locked" or hang.
- Rebuild the fixtures after changing a builder, a behavior or a template: the database tests run against the generated classes in `tests/Fixtures/*/build`, not against the generator.
- The suites are not fully green yet. Compare with a run on the commit before your change, and add no new failure.

## Before you call a change done

- `composer stan` and `composer psalm` report nothing new.
- `vendor/bin/phpcs <files>` reports no more errors in the files you touched than before. phpcs flags some repo-wide style that php-cs-fixer requires, such as the blank line between `use` and `use function`; where the two disagree, php-cs-fixer wins.
- `vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php --path-mode=intersection --dry-run --diff <files>` is clean.
- The tests for the code you changed pass, and both suites have no new failures.

## Code comments

One line per paragraph, list item or `@param`: no line breaks to fit a width, no spaces to line text up, no hanging indent. The editor wraps long lines.
