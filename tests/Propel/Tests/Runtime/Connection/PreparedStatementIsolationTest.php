<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Connection;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Connection\StatementInterface;
use Propel\Tests\TestCase;
use Psr\Log\NullLogger;

/**
 * Two callers that prepare the same SQL each get a statement of their own, with the statement cache off and on.
 */
class PreparedStatementIsolationTest extends TestCase
{
    /**
     * @return array<string, array{bool}>
     */
    public static function cacheSettings(): array
    {
        return [
            'cache off' => [false],
            'cache on' => [true],
        ];
    }

    /**
     * @return void
     */
    #[DataProvider('cacheSettings')]
    public function testStatementsFromTheSameSqlKeepTheirOwnBindings(bool $cache): void
    {
        $con = $this->connection($cache);
        $a = $this->prepare($con, 'SELECT :p1');
        $b = $this->prepare($con, 'SELECT :p1');
        $this->assertNotSame($a, $b);

        $a->bindValue(':p1', 11, PDO::PARAM_INT);
        $b->bindValue(':p1', 22, PDO::PARAM_INT);

        $b->execute();
        $this->assertSame('22', $b->fetchColumn());
        $a->execute();
        $this->assertSame('11', $a->fetchColumn());
        $this->assertSame([':p1' => '11'], $a->getBoundValues());
        $this->assertSame([':p1' => '22'], $b->getBoundValues());
    }

    /**
     * @return void
     */
    #[DataProvider('cacheSettings')]
    public function testExecutingOneStatementLeavesTheOtherCursorAlone(bool $cache): void
    {
        $con = $this->connection($cache);
        $a = $this->prepare($con, 'SELECT id FROM item ORDER BY id');
        $b = $this->prepare($con, 'SELECT id FROM item ORDER BY id');

        $a->execute();
        $this->assertSame('1', $a->fetchColumn());

        $b->execute();
        $this->assertSame([1, 2, 3], $b->fetchAll(PDO::FETCH_COLUMN));

        $this->assertSame('2', $a->fetchColumn());
        $this->assertSame('3', $a->fetchColumn());
    }

    /**
     * @return void
     */
    #[DataProvider('cacheSettings')]
    public function testClosingOneStatementLeavesTheOtherUsable(bool $cache): void
    {
        $con = $this->connection($cache);
        $a = $this->prepare($con, 'SELECT id FROM item WHERE id > :p1 ORDER BY id');
        $b = $this->prepare($con, 'SELECT id FROM item WHERE id > :p1 ORDER BY id');
        $a->bindValue(':p1', 0, PDO::PARAM_INT);
        $b->bindValue(':p1', 1, PDO::PARAM_INT);
        $a->execute();
        $b->execute();
        $this->assertSame('2', $b->fetchColumn());

        $a->closeCursor();

        $this->assertSame('3', $b->fetchColumn());
        $b->execute();
        $this->assertSame([2, 3], $b->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return void
     */
    #[DataProvider('cacheSettings')]
    public function testAReferenceBoundToOneStatementDoesNotReachTheOther(bool $cache): void
    {
        $con = $this->connection($cache);
        $a = $this->prepare($con, 'SELECT :p1');
        $value = 5;
        $a->bindParam(':p1', $value, PDO::PARAM_INT);
        $a->execute();
        $this->assertSame('5', $a->fetchColumn());

        $b = $this->prepare($con, 'SELECT :p1');
        $b->bindValue(':p1', 7, PDO::PARAM_INT);
        $value = 9;

        $b->execute();
        $this->assertSame('7', $b->fetchColumn());
        $a->execute();
        $this->assertSame('9', $a->fetchColumn());
    }

    /**
     * @return void
     */
    #[DataProvider('cacheSettings')]
    public function testAStatementPreparedAgainAfterTheFirstIsDoneStartsWithoutBindings(bool $cache): void
    {
        $con = $this->connection($cache);
        $a = $this->prepare($con, 'SELECT :p1');
        $a->bindValue(':p1', 11, PDO::PARAM_INT);
        $a->execute();
        $a->closeCursor();
        unset($a);

        $b = $this->prepare($con, 'SELECT :p1');

        $this->assertSame([], $b->getBoundValues());
    }

    /**
     * @param bool $cache
     *
     * @return \Propel\Runtime\Connection\ConnectionWrapper
     */
    private function connection(bool $cache): ConnectionWrapper
    {
        $driver = new PdoConnection('sqlite::memory:');
        $driver->exec('CREATE TABLE item (id INTEGER PRIMARY KEY)');
        $driver->exec('INSERT INTO item (id) VALUES (1), (2), (3)');
        $con = new ConnectionWrapper($driver);
        $con->setAttribute(ConnectionWrapper::PROPEL_ATTR_CACHE_PREPARES, $cache);
        // Debug mode records the bound values a statement keeps between executions.
        $con->useDebug(true);
        $con->setLogger(new NullLogger());

        return $con;
    }

    /**
     * @param \Propel\Runtime\Connection\ConnectionWrapper $con
     * @param string $sql
     *
     * @return \Propel\Runtime\Connection\StatementInterface
     */
    private function prepare(ConnectionWrapper $con, string $sql): StatementInterface
    {
        $statement = $con->prepare($sql);
        $this->assertInstanceOf(StatementInterface::class, $statement);

        return $statement;
    }
}
