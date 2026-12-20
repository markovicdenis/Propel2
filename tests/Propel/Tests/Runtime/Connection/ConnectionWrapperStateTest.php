<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Connection;

use Closure;
use Error;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\Exception\ConnectionException;
use Propel\Runtime\Connection\Exception\RollbackException;
use Propel\Runtime\Connection\Exception\TransactionLostException;
use Propel\Tests\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * How ConnectionWrapper keeps its logical transaction depth in line with the driver, on an in-memory SQLite connection.
 */
class ConnectionWrapperStateTest extends TestCase
{
    private ScriptedPdoConnection $driver;

    private RecordingConnectionWrapper $con;

    private TestHandler $log;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->driver = new ScriptedPdoConnection();
        $this->con = new RecordingConnectionWrapper($this->driver);
        $this->con->setName('state_test');
        $this->log = new TestHandler();
        $this->con->setLogger(new Logger('state_test', [$this->log]));
    }

    /**
     * @return void
     */
    public function testFailedFirstBeginOpensNoScope(): void
    {
        $this->driver->onBegin = static fn (Closure $begin): bool => false;

        $this->assertFalse($this->con->beginTransaction());
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertCallbackNeverRunsAndThrows(ConnectionException::class);
        $this->assertSame(0, $this->con->getNestedTransactionCount());
    }

    /**
     * @return void
     */
    public function testThrowingFirstBeginOpensNoScope(): void
    {
        $this->driver->onBegin = static fn (Closure $begin): bool => throw new PDOException('begin failed');

        try {
            $this->con->beginTransaction();
            $this->fail('The begin error must surface.');
        } catch (PDOException $e) {
            $this->assertSame('begin failed', $e->getMessage());
        }
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertCallbackNeverRunsAndThrows(PDOException::class);
        $this->assertSame(0, $this->con->getNestedTransactionCount());
    }

    /**
     * @return void
     */
    public function testTwoBeginsAndOneCommitKeepTheTransactionOpen(): void
    {
        $this->con->beginTransaction();
        $this->con->beginTransaction();
        $this->driver->insertItem();

        $this->assertTrue($this->con->commit());

        $this->assertSame(1, $this->con->getNestedTransactionCount());
        $this->assertTrue($this->driver->inTransaction());
        $this->assertSame(0, $this->driver->calls['commit']);

        $this->assertTrue($this->con->commit());

        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertSame(1, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testInnerRollbackMakesTheOuterCommitThrowAndLetsTheOuterRollBack(): void
    {
        $this->con->beginTransaction();
        $this->driver->insertItem();
        $this->con->beginTransaction();

        $this->assertTrue($this->con->rollBack());
        $this->assertSame(1, $this->con->getNestedTransactionCount());
        $this->assertFalse($this->con->isCommitable());

        try {
            $this->con->commit();
            $this->fail('The outer commit must refuse after an inner rollback.');
        } catch (RollbackException) {
        }
        $this->assertSame(1, $this->con->getNestedTransactionCount());
        $this->assertSame(0, $this->driver->calls['commit']);

        $this->assertTrue($this->con->rollBack());
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return array<string, array{int, \Closure(\Propel\Runtime\Connection\ConnectionWrapper): bool}>
     */
    public static function operationsOnALostTransaction(): array
    {
        return [
            'nested begin' => [1, static fn (ConnectionWrapper $con): bool => $con->beginTransaction()],
            'outer commit' => [1, static fn (ConnectionWrapper $con): bool => $con->commit()],
            'outer rollback' => [1, static fn (ConnectionWrapper $con): bool => $con->rollBack()],
            'forced rollback' => [2, static fn (ConnectionWrapper $con): bool => $con->forceRollBack()],
            'nested commit' => [2, static fn (ConnectionWrapper $con): bool => $con->commit()],
            'nested rollback' => [2, static fn (ConnectionWrapper $con): bool => $con->rollBack()],
        ];
    }

    /**
     * @param \Closure(\Propel\Runtime\Connection\ConnectionWrapper): bool $operation
     *
     * @return void
     */
    #[DataProvider('operationsOnALostTransaction')]
    public function testOperationOnALostTransactionResetsTheScopeAndThrows(int $depth, Closure $operation): void
    {
        for ($i = 0; $i < $depth; $i++) {
            $this->con->beginTransaction();
        }
        $this->driver->insertItem();
        $this->driver->loseTransaction();

        try {
            $operation($this->con);
            $this->fail('The loss must surface.');
        } catch (TransactionLostException $e) {
            $this->assertStringContainsString('state_test', $e->getMessage());
        }

        $this->assertSame([0], $this->con->depthsSeenOnLoss, 'The hook runs once, after the reset.');
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertFalse($this->con->isQuarantined());
        $this->assertSame(0, $this->driver->calls['commit']);
        $this->assertSame(0, $this->driver->countItems());

        $this->assertTrue($this->con->rollBack(), 'Cleanup after the loss is a no-op.');
        $this->assertTrue($this->con->commit(), 'A commit with no scope is a no-op.');
        $this->assertSame([0], $this->con->depthsSeenOnLoss);
    }

    /**
     * @return void
     */
    public function testWorkAfterALostScopeRunsInARealTransaction(): void
    {
        $this->con->beginTransaction();
        $this->driver->insertItem();
        $this->driver->loseTransaction();

        try {
            $this->con->transaction(function (): void {
                $this->fail('A scope nested in a lost transaction must not run.');
            });
            $this->fail('The loss must surface.');
        } catch (TransactionLostException) {
        }

        try {
            $this->con->transaction(function (): void {
                $this->driver->insertItem();

                throw new RuntimeException('abort');
            });
            $this->fail('The callback error must surface.');
        } catch (RuntimeException $e) {
            $this->assertSame('abort', $e->getMessage());
        }

        $this->assertSame(0, $this->driver->countItems(), 'The insert ran inside a transaction that was rolled back, not in autocommit.');
        $this->assertSame(0, $this->con->getNestedTransactionCount());
    }

    /**
     * @return void
     */
    public function testFailedCommitThatEndedTheTransactionDropsTheScope(): void
    {
        $this->driver->onCommit = function (Closure $commit): bool {
            $this->driver->loseTransaction();

            throw new PDOException('commit failed');
        };
        $this->con->beginTransaction();
        $this->driver->insertItem();

        try {
            $this->con->commit();
            $this->fail('The commit error must surface.');
        } catch (PDOException $e) {
            $this->assertSame('commit failed', $e->getMessage());
        }

        $this->assertSame([0], $this->con->depthsSeenOnLoss);
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertFalse($this->con->isQuarantined());
        $this->assertSame(1, $this->driver->calls['commit'], 'A failed commit is not retried.');
    }

    /**
     * @return void
     */
    public function testTransactionKeepsTheCommitErrorWhenTheCommitEndedTheTransaction(): void
    {
        $this->driver->onCommit = function (Closure $commit): bool {
            $this->driver->loseTransaction();

            throw new PDOException('commit failed');
        };

        try {
            $this->con->transaction(function (): void {
                $this->driver->insertItem();
            });
            $this->fail('The commit error must surface.');
        } catch (PDOException $e) {
            $this->assertSame('commit failed', $e->getMessage());
        }

        $this->assertSame(0, $this->driver->calls['rollBack'], 'Nothing is left to roll back.');
        $this->assertSame(0, $this->con->getNestedTransactionCount());
    }

    /**
     * @return array<string, array{\Closure(\Closure(): bool): bool}>
     */
    public static function failedCommitsThatKeepTheTransaction(): array
    {
        return [
            'commit throws' => [static fn (Closure $commit): bool => throw new PDOException('commit failed')],
            'commit returns false' => [static fn (Closure $commit): bool => false],
        ];
    }

    /**
     * @param \Closure(\Closure(): bool): bool $failingCommit
     *
     * @return void
     */
    #[DataProvider('failedCommitsThatKeepTheTransaction')]
    public function testFailedCommitThatKeptTheTransactionAllowsOnlyARollback(Closure $failingCommit): void
    {
        $this->driver->onCommit = $failingCommit;
        $this->con->beginTransaction();
        $this->driver->insertItem();

        try {
            $this->assertFalse($this->con->commit());
        } catch (PDOException) {
        }

        $this->assertSame(1, $this->con->getNestedTransactionCount());
        $this->assertFalse($this->con->isCommitable());
        $this->assertSame([], $this->con->depthsSeenOnLoss);

        try {
            $this->con->commit();
            $this->fail('A transaction whose commit failed must not commit later.');
        } catch (RollbackException) {
        }
        $this->assertSame(1, $this->driver->calls['commit']);

        $this->assertTrue($this->con->rollBack());
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testTransactionRollsBackWhenItsCommitFailsAndKeepsTheTransaction(): void
    {
        $this->driver->onCommit = static fn (Closure $commit): bool => false;

        try {
            $this->con->transaction(function (): void {
                $this->driver->insertItem();
            });
            $this->fail('A failed commit must surface.');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('commit', $e->getMessage());
        }

        $this->assertSame(1, $this->driver->calls['rollBack']);
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testFailedRollbackThatKeptTheTransactionQuarantinesTheConnection(): void
    {
        $this->driver->onRollBack = static fn (Closure $rollBack): bool => throw new PDOException('rollback failed');
        $this->con->beginTransaction();

        try {
            $this->con->rollBack();
            $this->fail('The rollback error must surface.');
        } catch (PDOException $e) {
            $this->assertSame('rollback failed', $e->getMessage());
        }

        $this->assertTrue($this->con->isQuarantined());
        $this->assertSame([0], $this->con->depthsSeenOnLoss);
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertQuarantined();
    }

    /**
     * @return void
     */
    public function testFailedProbeQuarantinesTheConnection(): void
    {
        $this->con->beginTransaction();
        $this->driver->onProbe = static fn (Closure $probe): bool => throw new PDOException('probe failed');

        try {
            $this->con->beginTransaction();
            $this->fail('The failed probe must surface.');
        } catch (TransactionLostException $e) {
            $previous = $e->getPrevious();
            $this->assertInstanceOf(PDOException::class, $previous);
            $this->assertSame('probe failed', $previous->getMessage());
        }

        $this->assertSame([0], $this->con->depthsSeenOnLoss);
        $this->assertQuarantined();
    }

    /**
     * @return void
     */
    public function testWithNoScopeTheWrapperLeavesAnExternalTransactionAlone(): void
    {
        $this->driver->beginTransaction();
        $this->driver->insertItem();

        $this->assertTrue($this->con->commit());
        $this->assertTrue($this->con->rollBack());
        $this->assertTrue($this->con->forceRollBack());

        $this->assertTrue($this->driver->inTransaction());
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertSame(0, $this->driver->calls['commit']);
        $this->assertSame(0, $this->driver->calls['rollBack']);
        $this->driver->rollBack();
    }

    /**
     * @return array<string, array{\Throwable}>
     */
    public static function callbackErrors(): array
    {
        return [
            'exception' => [new RuntimeException('boom')],
            'error' => [new Error('boom')],
        ];
    }

    /**
     * @return void
     */
    #[DataProvider('callbackErrors')]
    public function testTransactionKeepsTheCallbackErrorWhenTheRollbackFails(Throwable $error): void
    {
        $this->driver->onRollBack = static fn (Closure $rollBack): bool => throw new PDOException('rollback failed');

        try {
            $this->con->transaction(static function () use ($error): void {
                self::raise($error);
            });
            $this->fail('The callback error must surface.');
        } catch (Throwable $e) {
            $this->assertSame($error, $e);
        }

        $this->assertTrue($this->log->hasWarningThatContains('rollback failed'));
        $this->assertSame(0, $this->con->getNestedTransactionCount());
    }

    /**
     * @return void
     */
    #[DataProvider('callbackErrors')]
    public function testFailedNestedScopeRollsBackOnlyItsOwnScope(Throwable $error): void
    {
        try {
            $this->con->transaction(function () use ($error): void {
                $this->driver->insertItem();

                try {
                    $this->con->transaction(static function () use ($error): void {
                        self::raise($error);
                    });
                } catch (Throwable $e) {
                    $this->assertSame($error, $e);
                }

                $this->assertSame(1, $this->con->getNestedTransactionCount());
                $this->assertFalse($this->con->isCommitable());
                $this->assertTrue($this->driver->inTransaction());
                $this->assertSame(0, $this->driver->calls['rollBack']);

                throw new RuntimeException('give up');
            });
            $this->fail('The outer callback error must surface.');
        } catch (RuntimeException $e) {
            $this->assertSame('give up', $e->getMessage());
        }

        $this->assertSame(1, $this->driver->calls['rollBack']);
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testRollbackAfterALossLeavesAScopeOpenedSinceAlone(): void
    {
        try {
            $this->con->transaction(function (): void {
                $this->driver->loseTransaction();
                try {
                    $this->con->beginTransaction();
                } catch (TransactionLostException) {
                }
                $this->con->beginTransaction();
                $this->driver->insertItem();

                throw new RuntimeException('abort');
            });
            $this->fail('The callback error must surface.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, $this->con->getNestedTransactionCount(), 'The scope opened after the loss is not the outer call\'s to roll back.');
        $this->assertTrue($this->con->commit());
        $this->assertSame(1, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testCallbackThatHidesALossCannotCommit(): void
    {
        try {
            $this->con->transaction(function (): string {
                $this->driver->insertItem();
                $this->driver->loseTransaction();
                try {
                    $this->con->transaction(static fn (): null => null);
                } catch (TransactionLostException) {
                }

                return 'done';
            });
            $this->fail('The lost scope must not report a commit.');
        } catch (TransactionLostException) {
        }

        $this->assertSame(0, $this->driver->calls['commit']);
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testFailingCallbackUnwindsTheScopesItLeftOpen(): void
    {
        try {
            $this->con->transaction(function (): void {
                $this->con->beginTransaction();
                $this->driver->insertItem();

                throw new RuntimeException('abort');
            });
            $this->fail('The callback error must surface.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertFalse($this->driver->inTransaction());
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testCallbackThatClosedItsOwnScopeIsNotCommittedAgain(): void
    {
        $this->con->beginTransaction();
        $this->driver->insertItem();

        $this->con->transaction(function (): void {
            $this->con->commit();
        });

        $this->assertSame(1, $this->con->getNestedTransactionCount(), 'The outer scope stays open.');
        $this->assertSame(0, $this->driver->calls['commit']);
        $this->con->rollBack();
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testUnclosedNestedScopeCannotReportSuccess(): void
    {
        try {
            $this->con->transaction(function (): void {
                $this->con->beginTransaction();
                $this->driver->insertItem();
            });
            $this->fail('The extra scope must be reported.');
        } catch (ConnectionException) {
        }

        $this->assertFalse($this->driver->inTransaction());
        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertSame(0, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testReplacementScopeIsNeverCommittedOrRolledBackByItsPredecessor(): void
    {
        foreach ([false, true] as $fail) {
            try {
                $this->con->transaction(function () use ($fail): void {
                    $this->con->rollBack();
                    $this->con->beginTransaction();
                    $this->driver->insertItem();
                    if ($fail) {
                        throw new RuntimeException('callback failed');
                    }
                });
                $this->fail('A replacement scope must be reported.');
            } catch (Throwable $error) {
                if ($fail) {
                    $this->assertSame('callback failed', $error->getMessage());
                } else {
                    $this->assertInstanceOf(TransactionLostException::class, $error);
                }
            }

            $this->assertSame(1, $this->con->getNestedTransactionCount());
            $this->assertTrue($this->driver->inTransaction());
            $this->con->rollBack();
            $this->assertSame(0, $this->driver->countItems());
        }
    }

    /**
     * @return void
     */
    public function testNestedReplacementDoesNotCloseTheOuterOrReplacementScope(): void
    {
        $this->con->beginTransaction();
        try {
            $this->con->transaction(function (): void {
                $this->con->commit();
                $this->con->beginTransaction();
            });
            $this->fail('The callback replaced the nested scope.');
        } catch (TransactionLostException) {
        }

        $this->assertSame(2, $this->con->getNestedTransactionCount());
        $this->assertTrue($this->con->isCommitable());
        $this->con->forceRollBack();
    }

    /**
     * @return void
     */
    public function testDebugLoggingCannotChangeTransactionOutcome(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('info')->willThrowException(new RuntimeException('logging failed'));
        $this->con->setLogger($logger);
        $this->con->useDebug(true);
        $this->con->setLogMethods(['beginTransaction', 'commit']);
        $this->con->transaction($this->driver->insertItem(...));

        $this->assertSame(0, $this->con->getNestedTransactionCount());
        $this->assertFalse($this->driver->inTransaction());
        $this->assertSame(1, $this->driver->countItems());
    }

    /**
     * @return void
     */
    public function testQuarantineBlocksNewAndPreviouslyPreparedWrites(): void
    {
        $sql = 'INSERT INTO item DEFAULT VALUES';
        $statement = $this->con->prepare($sql);
        $this->assertNotFalse($statement);
        $this->driver->onRollBack = static fn (): bool => false;
        $this->con->beginTransaction();
        $this->assertFalse($this->con->rollBack());

        $operations = [
            fn () => $this->con->prepare($sql),
            fn () => $this->con->exec($sql),
            fn () => $this->con->query($sql),
            $statement->execute(...),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('A quarantined wrapper must refuse SQL.');
            } catch (TransactionLostException) {
            }
        }
        $this->assertSame(0, $this->driver->countItems());
        $this->assertTrue($statement->closeCursor());
    }

    /**
     * @return void
     */
    public function testFailedCleanupLoggingCannotReplaceTheCallbackError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->willThrowException(new RuntimeException('logging failed'));
        $this->con->setLogger($logger);
        $this->driver->onRollBack = static fn (): bool => false;
        $error = new RuntimeException('original');
        try {
            $this->con->transaction(static fn (): never => self::raise($error));
        } catch (Throwable $caught) {
            $this->assertSame($error, $caught);

            return;
        }

        $this->fail('Missing callback error.');
    }

    /**
     * @param class-string<\Throwable> $expected
     *
     * @return void
     */
    private function assertCallbackNeverRunsAndThrows(string $expected): void
    {
        $ran = false;
        try {
            $this->con->transaction(static function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('A transaction that cannot begin must throw.');
        } catch (Throwable $e) {
            $this->assertInstanceOf($expected, $e);
        }
        $this->assertFalse($ran, 'The callback must not run outside a transaction.');
    }

    /**
     * @return void
     */
    private function assertQuarantined(): void
    {
        $begins = $this->driver->calls['begin'];
        foreach ([$this->con->beginTransaction(...), $this->con->commit(...)] as $operation) {
            try {
                $operation();
                $this->fail('A quarantined connection must refuse to begin or commit.');
            } catch (TransactionLostException $e) {
                $this->assertStringContainsString('replaced', $e->getMessage());
            }
        }
        $this->assertSame($begins, $this->driver->calls['begin'], 'The driver is not asked to begin.');
        $this->assertTrue($this->con->rollBack(), 'Cleanup stays a no-op.');
    }

    /**
     * Throws the provided error from a callback.
     *
     * @param \Throwable $error
     *
     * @throws \Throwable
     *
     * @return never
     */
    private static function raise(Throwable $error): never
    {
        throw $error;
    }
}
