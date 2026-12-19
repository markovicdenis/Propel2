<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Connection;

use Error;
use Exception;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Connection\Exception\ConnectionException;
use Propel\Tests\TestCase;
use Throwable;

/**
 * Tests the PdoConnection class
 *
 * @author Markus Staab <markus.staab@redaxo.de>
 */
class TransactionTraitTest extends TestCase
{
    /**
     * @throws \Exception
     *
     * @return void
     */
    public function testTransactionRollback()
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->once())->method('beginTransaction')->willReturn(true);
        $con->expects($this->once())->method('rollback');
        $con->expects($this->never())->method('commit')->willReturn(true);

        try {
            $con->transaction(function () {
                throw new Exception('boom');
            });
            $this->fail('missing exception');
        } catch (Exception $e) {
            $this->assertEquals('boom', $e->getMessage(), 'exception was rethrown');
        }
    }

    /**
     * @return void
     */
    public function testTransactionRollbackOnThrowable()
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->once())->method('beginTransaction')->willReturn(true);
        $con->expects($this->once())->method('rollback');
        $con->expects($this->never())->method('commit')->willReturn(true);

        try {
            $con->transaction(function () {
                throw new Error('boom');
            });
            $this->fail('missing throwable');
        } catch (Throwable $e) {
            $this->assertEquals('boom', $e->getMessage(), 'exception was rethrown');
        }
    }

    /**
     * @return void
     */
    public function testTransactionCommit()
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->once())->method('beginTransaction')->willReturn(true);
        $con->expects($this->never())->method('rollback');
        $con->expects($this->once())->method('commit')->willReturn(true);

        $this->assertNull($con->transaction(function () {
            // do nothing
        }), 'transaction() returns null by default');
    }

    public function testTransactionChaining()
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->once())->method('beginTransaction')->willReturn(true);
        $con->expects($this->never())->method('rollback');
        $con->expects($this->once())->method('commit')->willReturn(true);

        $this->assertSame('myval', $con->transaction(function () {
            return 'myval';
        }), 'transaction() returns the returned value from the Closure');
    }

    /**
     * @return void
     */
    public function testTransactionNestedCommit()
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->exactly(2))->method('beginTransaction')->willReturn(true);
        $con->expects($this->never())->method('rollback');
        $con->expects($this->exactly(2))->method('commit')->willReturn(true);

        $this->assertNull($con->transaction(function () use ($con) {
            $this->assertNull($con->transaction(function () {
                // do nothing
            }), 'transaction() returns null by default');
        }), 'transaction() returns null by default');
    }

    /**
     * @throws \Exception
     *
     * @return void
     */
    public function testTransactionNestedException()
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->exactly(2))->method('beginTransaction')->willReturn(true);
        $con->expects($this->exactly(2))->method('rollback');
        $con->expects($this->never())->method('commit')->willReturn(true);

        try {
            $con->transaction(function () use ($con) {
                $con->transaction(function () {
                    throw new Exception('boooom');
                });
            });
            $this->fail('expecting a nested exception to be re-thrown');
        } catch (Exception $e) {
            $this->assertEquals('boooom', $e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function testTransactionNestedThrowable()
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->exactly(2))->method('beginTransaction')->willReturn(true);
        $con->expects($this->exactly(2))->method('rollback');
        $con->expects($this->never())->method('commit')->willReturn(true);

        try {
            $con->transaction(function () use ($con) {
                $con->transaction(function () {
                    throw new Error('boooom');
                });
            });
            $this->fail('expecting a nested throwable to be re-thrown');
        } catch (Throwable $e) {
            $this->assertEquals('boooom', $e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function testFailedBeginNeverRunsTheCallback(): void
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->once())->method('beginTransaction')->willReturn(false);
        $con->expects($this->never())->method('rollback');
        $con->expects($this->never())->method('commit');

        $ran = false;
        try {
            $con->transaction(static function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('A transaction that cannot begin must throw.');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('begin', $e->getMessage());
        }
        $this->assertFalse($ran);
    }

    /**
     * @return void
     */
    public function testFailedCommitRollsBackAndThrows(): void
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->once())->method('beginTransaction')->willReturn(true);
        $con->expects($this->once())->method('commit')->willReturn(false);
        $con->expects($this->once())->method('rollback')->willReturn(true);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('commit');

        $con->transaction(static fn (): string => 'unreported');
    }

    /**
     * @return array<string, array{\Throwable}>
     */
    public static function callbackErrors(): array
    {
        return [
            'exception' => [new Exception('boom')],
            'error' => [new Error('boom')],
        ];
    }

    /**
     * @return void
     */
    #[DataProvider('callbackErrors')]
    public function testFailedRollbackKeepsTheCallbackError(Throwable $error): void
    {
        $con = $this->getMockForTrait('Propel\Runtime\Connection\TransactionTrait');

        $con->expects($this->once())->method('beginTransaction')->willReturn(true);
        $con->expects($this->never())->method('commit');
        $con->expects($this->once())->method('rollback')->willThrowException(new PDOException('rollback failed'));

        try {
            $con->transaction(static function () use ($error): void {
                self::raise($error);
            });
            $this->fail('The callback error must surface.');
        } catch (Throwable $e) {
            $this->assertSame($error, $e);
        }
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
