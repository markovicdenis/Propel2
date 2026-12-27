<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Adapter\Pdo;

use Error;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Adapter\Pdo\SqliteAdapter;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;

use function extension_loaded;

class SqliteAdapterTest extends TestCase
{
    /**
     * @return void
     */
    public function testANewConnectionIsUsableWithForeignKeysOn(): void
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        (new SqliteAdapter())->initConnection($connection, []);

        $this->assertEquals(1, $connection->query('PRAGMA foreign_keys')->fetchColumn());
    }

    /**
     * @throws \PDOException
     *
     * @return void
     */
    public function testANewConnectionKnowsRegexpWhereTheDriverTakesCallbackFunctions(): void
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        (new SqliteAdapter())->initConnection($connection, []);

        try {
            $matches = $connection->query("SELECT 'hello-1' REGEXP '^hello-[0-9]+$', 'hello-a' REGEXP '^hello-[0-9]+$'")->fetch(PDO::FETCH_NUM);
        } catch (PDOException $e) {
            if (!extension_loaded('swoole')) {
                throw $e;
            }
            $this->markTestSkipped('Swoole replaces the SQLite driver and refuses callback functions on it since 6.3.3: ' . $e->getMessage());
        }

        $this->assertEquals([1, 0], $matches);
    }

    /**
     * @return void
     */
    public function testADriverThatRefusesCallbackFunctionsIsAcceptedFromSwooleOnly(): void
    {
        $connection = new class (new PdoConnection('sqlite::memory:')) extends ConnectionWrapper {
            public int $asked = 0;

            /**
             * @param string $functionName
             * @param callable $callback
             * @param int $numArgs
             * @param int $flags
             *
             * @throws \Error
             *
             * @return never
             */
            public function createFunction(string $functionName, callable $callback, int $numArgs = -1, int $flags = 0): never
            {
                ++$this->asked;

                throw new Error('Pdo\Sqlite::createFunction() is not supported by the Swoole SQLite driver');
            }
        };
        $refused = false;

        try {
            (new SqliteAdapter())->initConnection($connection, []);
        } catch (Error) {
            $refused = true;
        }

        $this->assertSame(1, $connection->asked);
        $this->assertSame(!extension_loaded('swoole'), $refused, 'without Swoole the error is a real one');
        $this->assertEquals(1, $connection->query('SELECT 1')->fetchColumn());
    }
}
