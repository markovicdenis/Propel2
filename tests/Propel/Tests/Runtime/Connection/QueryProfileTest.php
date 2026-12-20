<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Tests\Runtime\Connection;

use Fiber;
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Connection\QueryProfile;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

class QueryProfileTest extends TestCase
{
    /**
     * @return void
     */
    public function testOnlyExecutionIsCountedAndValuesAreNeverRetained(): void
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $statement = $connection->prepare('SELECT :p1');
        foreach ([false, true] as $debug) {
            $connection->setLogger(new NullLogger());
            $connection->useDebug($debug);
            $profile = new QueryProfile();
            $result = $profile->run(static function () use ($statement, $connection): int {
                foreach (['secret-one', 'secret-two'] as $value) {
                    $statement->execute([':p1' => $value]);
                    self::assertSame($value, $statement->fetchColumn());
                    $statement->closeCursor();
                }
                $connection->query("SELECT 'private-value'")->close();
                $connection->exec('CREATE TEMP TABLE example (id INTEGER)');
                $connection->exec('DROP TABLE example');

                return 42;
            });
            self::assertSame(42, $result);
            self::assertSame(5, $profile->queryCount);
            self::assertCount(4, $profile->statements);
            $group = $profile->statements[hash('sha256', 'SELECT :p1')];
            self::assertSame(2, $group['count']);
            self::assertSame('SELECT', $group['operation']);
            self::assertGreaterThan(0, $group['maxNanoseconds']);
            self::assertLessThanOrEqual($group['totalNanoseconds'], $group['maxNanoseconds']);
            self::assertSame($profile->totalNanoseconds, array_sum(array_column($profile->statements, 'totalNanoseconds')));
            self::assertStringNotContainsString('secret-', serialize($profile));
            self::assertStringNotContainsString('private-value', serialize($profile));
            self::assertNull(QueryProfile::start());
        }
    }

    /**
     * @return void
     */
    public function testCountsDriverCommandsAndBoundsDistinctStatements(): void
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $profile = new QueryProfile(2);
        $profile->run(static function () use ($connection): void {
            $connection->beginTransaction();
            $connection->beginTransaction();
            $connection->exec('SAVEPOINT example');
            $connection->exec('rollback  to savepoint example');
            $connection->exec('RELEASE SAVEPOINT example');
            $connection->commit();
            $connection->commit();
            $connection->beginTransaction();
            $connection->rollBack();
        });
        self::assertSame(0, $profile->queryCount);
        self::assertSame(4, $profile->transactionCount);
        self::assertSame(3, $profile->savepointCount);
        self::assertCount(2, $profile->statements);
        self::assertSame(4, $profile->untrackedCount);
    }

    /**
     * @return void
     */
    public function testFailureRestoresOuterScopeAcrossConnections(): void
    {
        $one = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $two = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $outer = new QueryProfile();
        $inner = new QueryProfile(0);
        $outer->run(static function () use ($inner, $one, $two): void {
            $one->query('SELECT 1')->close();
            try {
                $inner->run(static fn (): int => $one->exec('INSERT INTO missing VALUES (1)'));
                self::fail('Expected the driver exception.');
            } catch (PDOException $error) {
                self::assertStringContainsString('missing', $error->getMessage());
            }
            $two->query('SELECT 2')->close();
        });
        $two->query('SELECT 3')->close();
        self::assertSame(2, $outer->queryCount);
        self::assertSame(1, $inner->queryCount);
        self::assertSame(1, $inner->untrackedCount);
        self::assertSame([], $inner->statements);
        self::assertNull(QueryProfile::start());
    }

    /**
     * @return void
     */
    public function testInterleavedFibersDoNotShareProfilesOnOneConnection(): void
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $outer = new QueryProfile();
        $inner = new QueryProfile();
        $fiber = new Fiber(static function () use ($connection, $inner): void {
            $inner->run(static function () use ($connection): void {
                $connection->query('SELECT 1')->close();
                Fiber::suspend();
                $connection->query('SELECT 1')->close();
            });
        });
        $outer->run(static function () use ($connection, $fiber): void {
            $fiber->start();
            $connection->query('SELECT 2')->close();
        });
        self::assertNull(QueryProfile::start());
        $fiber->resume();
        self::assertSame(1, $outer->queryCount);
        self::assertSame(2, $inner->queryCount);
        self::assertCount(1, $inner->statements);
    }

    /**
     * @return void
     */
    #[RequiresPhpExtension('swoole')]
    public function testOverlappingCoroutinesKeepIndependentCounters(): void
    {
        $one = new QueryProfile();
        $two = new QueryProfile();
        \Swoole\Coroutine\run(static function () use ($one, $two): void {
            $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
            $gate = new Channel(1);
            $ready = new Channel(1);
            Coroutine::create(static function () use ($one, $connection, $gate, $ready): void {
                $one->run(static function () use ($connection, $gate, $ready): void {
                    $connection->query('SELECT 1')->close();
                    $ready->push(true);
                    $gate->pop();
                    $connection->query('SELECT 2')->close();
                });
            });
            $ready->pop();
            $two->run(static function () use ($gate, $connection): void {
                $gate->push(true);
                $connection->query('SELECT 3')->close();
            });
        });
        self::assertSame(2, $one->queryCount);
        self::assertSame(1, $two->queryCount);
    }
}
