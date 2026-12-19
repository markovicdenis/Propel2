<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Connection;

use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Tests\Helpers\Bookstore\BookstoreTestBase;
use Exception;
use ValueError;
use PHPUnit\Framework\Attributes\Group;

#[Group('database')]
class StatementWrapperTest extends BookstoreTestBase
{
    /**
     * @return void
     */
    public function testExecuteRunsInDebugMode()
    {
        $exitCode = $this->executeSimpleQueryWithGivenDebugMode('ENABLED', true);
        $this->assertTrue($exitCode);
    }

    /**
     * @return void
     */
    public function testExecuteRunsWithoutDebugMode()
    {
        $exitCode = $this->executeSimpleQueryWithGivenDebugMode('DISABLED', false);
        $this->assertTrue($exitCode);
    }

    /**
     * No row is false and a NULL value is null: the wrapper keeps the two apart, and apart from an empty string and from a boolean false value.
     *
     * @return void
     */
    public function testFetchColumnTellsNoRowFromAnEmptyOrNullValue()
    {
        $column = function (string $sql) {
            $statement = $this->con->prepare($sql);
            $statement->execute();

            return $statement->fetchColumn();
        };

        $this->assertFalse($column('SELECT 1 FROM book WHERE 1 = 0'));
        $this->assertNull($column('SELECT NULL'));
        $this->assertSame('', $column("SELECT ''"));
        $this->assertSame('1', $column('SELECT 1'));
        // Only PostgreSQL gives a boolean, which casts to ''; MySQL and SQLite give the integer 0.
        $this->assertSame($this->runningOnPostgreSQL() ? '' : '0', $column('SELECT 1 = 0'), 'a boolean false value is not "no row"');
        $this->assertSame('1', $column('SELECT 1 = 1'));
    }

    /**
     * @return void
     */
    public function testFetchColumnRefusesAColumnTheRowDoesNotHave()
    {
        $statement = $this->con->prepare('SELECT 1');
        $statement->execute();

        $this->expectException(ValueError::class);
        $statement->fetchColumn(3);
    }

    /**
     *
     * @return void
     */
    private function executeSimpleQueryWithGivenDebugMode(string $description, bool $debugMode): bool
    {
        $query = 'SELECT * FROM book';
        $wrapper = new ConnectionWrapper($this->con->getWrappedConnection());
        $wrapper->useDebug($debugMode);
        
        $stmt = $wrapper->prepare($query);
        try{
            return $stmt->execute();
        } catch (Exception $e) {
            $this->fail("Could not run query with debug mode $description: " . $e->getMessage());
        }
    }
}
