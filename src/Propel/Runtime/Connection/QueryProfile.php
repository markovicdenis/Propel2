<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Runtime\Connection;

use Fiber;
use stdClass;
use Swoole\Coroutine;
use Throwable;
use WeakMap;

use function class_exists;
use function count;
use function hash;
use function hrtime;
use function max;
use function preg_match;
use function strtoupper;

/**
 * Aggregate execution attempts across all wrapped connections in one execution context.
 */
final class QueryProfile
{
    /**
     * @var WeakMap<object, self>|null
     */
    private static ?WeakMap $active = null;

    private static ?stdClass $main = null;

    public private(set) int $queryCount = 0;

    public private(set) int $transactionCount = 0;

    public private(set) int $savepointCount = 0;

    public private(set) int $totalNanoseconds = 0;

    public private(set) int $untrackedCount = 0;

    /**
     * @var array<string, array{operation: string, count: int, totalNanoseconds: int, maxNanoseconds: int}>
     */
    public private(set) array $statements = [];

    /**
     * @param int $maxStatements Maximum distinct fingerprints to retain. Zero collects totals only.
     */
    public function __construct(private readonly int $maxStatements = 100)
    {
    }

    /**
     * Nested scopes capture only their own work. Reusing the same profile accumulates totals.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(callable $work): mixed
    {
        $context = self::context();
        $active = self::$active ??= new WeakMap();
        $previous = $active[$context] ?? null;
        $active[$context] = $this;
        try {
            return $work();
        } finally {
            if ($previous !== null) {
                $active[$context] = $previous;
            } else {
                unset($active[$context]);
                if (count($active) === 0) {
                    self::$active = null;
                }
            }
        }
    }

    /**
     * @return object
     */
    private static function context(): object
    {
        return Fiber::getCurrent()
            ?? (class_exists(Coroutine::class, false) ? Coroutine::getContext() : null)
            ?? (self::$main ??= new stdClass());
    }

    /**
     * @internal
     *
     * @return \Propel\Runtime\Connection\QueryTimer|null
     */
    public static function start(): ?QueryTimer
    {
        if (self::$active === null) {
            return null;
        }

        try {
            $profile = self::$active[self::context()] ?? null;

            return $profile === null ? null : new QueryTimer($profile, hrtime(true));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @internal
     *
     * @return void
     */
    public function record(string $sql, int $elapsed): void
    {
        $this->totalNanoseconds += $elapsed;
        $key = hash('sha256', $sql);
        $operation = $this->statements[$key]['operation'] ?? self::operation($sql);
        match ($operation) {
            'SAVEPOINT', 'RELEASE', 'ROLLBACK TO' => ++$this->savepointCount,
            'BEGIN', 'COMMIT', 'ROLLBACK', 'START TRANSACTION' => ++$this->transactionCount,
            default => ++$this->queryCount,
        };

        if (!isset($this->statements[$key])) {
            if (count($this->statements) >= $this->maxStatements) {
                ++$this->untrackedCount;

                return;
            }
            $this->statements[$key] = ['operation' => $operation, 'count' => 0, 'totalNanoseconds' => 0, 'maxNanoseconds' => 0];
        }
        ++$this->statements[$key]['count'];
        $this->statements[$key]['totalNanoseconds'] += $elapsed;
        $this->statements[$key]['maxNanoseconds'] = max($elapsed, $this->statements[$key]['maxNanoseconds']);
    }

    /**
     * Only retain known verbs, even for direct SQL containing literal values.
     *
     * @return string
     */
    private static function operation(string $sql): string
    {
        if (!preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|WITH|SAVEPOINT|RELEASE|ROLLBACK\s+TO|ROLLBACK|BEGIN|COMMIT|START\s+TRANSACTION)\b/i', $sql, $match)) {
            return 'OTHER';
        }

        $verb = strtoupper($match[1]);

        return match (true) {
            str_starts_with($verb, 'ROLLBACK') && $verb !== 'ROLLBACK' => 'ROLLBACK TO',
            str_starts_with($verb, 'START') => 'START TRANSACTION',
            default => $verb,
        };
    }
}
