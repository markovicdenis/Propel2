<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Tests\Generator\Builder\Om;

use PHPUnit\Framework\TestCase;
use Propel\Generator\Platform\PgsqlPlatform;
use Propel\Generator\Util\QuickBuilder;
use Propel\Runtime\Adapter\Pdo\PgsqlAdapter;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use ReturningInvoice;

class GeneratedPostgresReturningTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        if (!class_exists(ReturningInvoice::class)) {
            $builder = new QuickBuilder();
            $builder->setPlatform(new PgsqlPlatform());
            $builder->setSchema(<<<'XML'
<database name="returning_invoices" defaultIdMethod="native">
    <table name="returning_invoice" allowPkInsert="true">
        <column name="id" type="INTEGER" primaryKey="true" autoIncrement="true"/>
        <column name="label" type="VARCHAR"/>
    </table>
</database>
XML);
            $builder->buildClasses();
        }
        Propel::getStandardServiceContainer()->setAdapter('returning_invoices', new PgsqlAdapter());
    }

    /**
     * Run the generated PostgreSQL method against SQLite's compatible RETURNING syntax.
     *
     * @return void
     */
    public function testDefaultValuesRepeatedAndExplicitKeys(): void
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $connection->exec('CREATE TABLE returning_invoice (id INTEGER PRIMARY KEY, label TEXT)');
        $connection->useDebug(true);
        foreach ([null, 'first', 'second', 'manual'] as $index => $label) {
            $invoice = new ReturningInvoice();
            if ($label !== null) {
                $invoice->setLabel($label);
            }
            if ($label === 'manual') {
                $invoice->setId(90);
            }
            $invoice->save($connection);
            self::assertFalse($invoice->isNew());
            self::assertSame($label === 'manual' ? 90 : $index + 1, $invoice->getId());
            self::assertStringContainsString('RETURNING', $connection->getLastExecutedQuery());
        }
    }

    /**
     * @return void
     */
    public function testMissingRowDoesNotAssignAnIdOrRetry(): void
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $connection->exec('CREATE TABLE returning_invoice (id INTEGER PRIMARY KEY, label TEXT)');
        $connection->exec('CREATE TRIGGER skip_invoice BEFORE INSERT ON returning_invoice BEGIN SELECT RAISE(IGNORE); END');
        $connection->useDebug(true);
        $invoice = new ReturningInvoice();
        try {
            $invoice->save($connection);
            self::fail('Expected the missing ID to abort the insert.');
        } catch (PropelException $error) {
            self::assertStringContainsString('RETURNING', $error->getMessage());
        }
        self::assertTrue($invoice->isNew());
        self::assertTrue($invoice->isPrimaryKeyNull());
        self::assertSame(1, $connection->getQueryCount());
    }
}
