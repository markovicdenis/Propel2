<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Tests\Runtime\ActiveQuery;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Propel\Generator\Util\QuickBuilder;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\QueryProfile;
use Propel\Runtime\DataFetcher\ArrayDataFetcher;
use Propel\Runtime\DataFetcher\DataFetcherInterface;
use Propel\Runtime\Exception\LogicException;
use Propel\Runtime\Exception\UnexpectedValueException;
use Propel\Runtime\Map\Exception\ColumnNotFoundException;
use TypedFetchEntryQuery;

class TypedFetchTest extends TestCase
{
    private static ConnectionWrapper $connection;

    /**
     * @return void
     */
    public static function setUpBeforeClass(): void
    {
        self::$connection = QuickBuilder::buildSchema(<<<'XML'
<database name="typed_fetch">
    <table name="typed_fetch_entry">
        <column name="id" type="INTEGER" primaryKey="true"/>
        <column name="name" type="VARCHAR"/>
        <column name="enabled" type="BOOLEAN"/>
        <column name="ratio" type="DOUBLE"/>
    </table>
</database>
XML);
        self::$connection->exec("INSERT INTO typed_fetch_entry VALUES (1, '-9007199254740993.1200', 0, 0.125), (2, NULL, 1, NULL)");
    }

    /**
     * @return void
     */
    public function testOneQueryPerReadWithNativeValuesAndNoStateChanges(): void
    {
        $query = TypedFetchEntryQuery::create()->orderById()->keepQuery(false)->limit(2);
        $profile = new QueryProfile();
        $row = $profile->run(static fn (): ?array => $query->fetchRow(['Name', 'Id'], self::$connection));
        self::assertSame(['Name' => '-9007199254740993.1200', 'Id' => 1], $row);
        self::assertSame(1, $profile->queryCount);
        self::assertSame(1, $query->fetchInt('Id'));
        self::assertFalse($query->fetchBool('Enabled'));
        self::assertSame('-9007199254740993.1200', $query->fetchDecimal('Name'));
        self::assertSame('1', $query->fetchDecimal('Id'));
        self::assertSame(0.125, $query->fetchFloat('Ratio'));
        self::assertSame(2, $query->getLimit());
        self::assertFalse($query->hasSelectClause());
        self::assertCount(2, $query->find());
    }

    /**
     * @return void
     */
    public function testAliasOffsetNullAndAbsentRows(): void
    {
        $query = TypedFetchEntryQuery::create()->setModelAlias('entry', true)->orderById()->offset(1);
        self::assertTrue($query->fetchBool('Enabled'));
        self::assertSame(['Name' => null], $query->fetchRow(['Name']));
        self::assertNull($query->fetchString('Name'));
        $missing = TypedFetchEntryQuery::create()->filterById(999);
        self::assertNull($missing->fetchRow(['Id']));
        self::assertNull($missing->fetchInt('Id'));
        self::assertNull($missing->fetchBool('Enabled'));
        self::assertNull($missing->fetchDecimal('Name'));
        self::assertNull($missing->fetchFloat('Ratio'));
    }

    /**
     * @return void
     */
    public function testPreSelectScopeIsAppliedOnTheClone(): void
    {
        $query = new class () extends TypedFetchEntryQuery {
            /**
             * @return void
             */
            protected function preSelect(ConnectionInterface $con): void
            {
                $this->filterById(2);
            }
        };
        self::assertSame(2, $query->fetchInt('Id', self::$connection));
        self::assertFalse($query->hasSelectClause());
        self::assertCount(0, $query->getMap());
    }

    /**
     * @return void
     */
    public function testStringDriverValues(): void
    {
        $stmt = self::$connection->prepare('INSERT OR REPLACE INTO typed_fetch_entry (id, name) VALUES (3, ?)');
        $query = TypedFetchEntryQuery::create()->filterById(3);
        try {
            foreach (['0', 'false', 'f'] as $value) {
                $stmt->execute([$value]);
                self::assertFalse($query->fetchBool('Name'));
                self::assertSame($value, $query->fetchString('Name'));
            }
            foreach (['1', 'true', 't'] as $value) {
                $stmt->execute([$value]);
                self::assertTrue($query->fetchBool('Name'));
            }
            foreach ([PHP_INT_MIN, 0, PHP_INT_MAX] as $value) {
                $stmt->execute([(string)$value]);
                self::assertSame($value, $query->fetchInt('Name'));
            }
        } finally {
            self::$connection->exec('DELETE FROM typed_fetch_entry WHERE id = 3');
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidValues(): array
    {
        return [
            'integer overflow' => ['fetchInt', '9223372036854775808'],
            'integer underflow' => ['fetchInt', '-9223372036854775809'],
            'fraction' => ['fetchInt', '1.23'],
            'junk' => ['fetchInt', '1foo'],
            'exponent' => ['fetchDecimal', '1e3'],
            'invalid decimal' => ['fetchDecimal', 'NaN'],
            'ambiguous boolean' => ['fetchBool', '2'],
            'float overflow' => ['fetchFloat', '1e999'],
        ];
    }

    /**
     * @return void
     */
    #[DataProvider('invalidValues')]
    public function testRejectLossyConversion(string $method, string $value): void
    {
        $stmt = self::$connection->prepare('INSERT OR REPLACE INTO typed_fetch_entry (id, name) VALUES (3, ?)');
        $stmt->execute([$value]);
        try {
            $this->expectException(UnexpectedValueException::class);
            TypedFetchEntryQuery::create()->filterById(3)->$method('Name');
        } finally {
            self::$connection->exec('DELETE FROM typed_fetch_entry WHERE id = 3');
        }
    }

    /**
     * @return void
     */
    public function testDecimalNeverRoundsFloat(): void
    {
        $this->expectException(UnexpectedValueException::class);
        TypedFetchEntryQuery::create()->filterById(1)->fetchDecimal('Ratio');
    }

    /**
     * @return void
     */
    public function testRejectUnknownColumn(): void
    {
        $this->expectException(ColumnNotFoundException::class);
        TypedFetchEntryQuery::create()->fetchRow(['COUNT(*)']);
    }

    /**
     * @return void
     */
    public function testInvalidSelectionsFailBeforeExecuting(): void
    {
        $profile = new QueryProfile();
        $reads = [
            static fn (): ?array => TypedFetchEntryQuery::create()->fetchRow([]),
            static fn (): ?array => TypedFetchEntryQuery::create()->fetchRow(['Id', 'Id']),
            static fn (): ?array => TypedFetchEntryQuery::create()->select('Name')->fetchRow(['Id']),
            static fn (): ?array => TypedFetchEntryQuery::create()->project('Id')->fetchRow(['Id']),
            static fn (): ?array => TypedFetchEntryQuery::create()->withColumn('1', 'Extra')->fetchRow(['Id']),
        ];
        foreach ($reads as $read) {
            try {
                $profile->run($read);
                self::fail('Expected invalid column selection to be rejected.');
            } catch (LogicException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertSame(0, $profile->queryCount);
    }

    /**
     * @return void
     */
    public function testCustomExecutorClosesMalformedResult(): void
    {
        $fetcher = new ArrayDataFetcher([[1, 2]]);
        $query = new class () extends TypedFetchEntryQuery {
            public ArrayDataFetcher $fetcher;

            /**
             * @return \Propel\Runtime\DataFetcher\DataFetcherInterface
             */
            public function doSelect(?ConnectionInterface $con = null): DataFetcherInterface
            {
                return $this->fetcher;
            }
        };
        $query->fetcher = $fetcher;
        try {
            $this->expectException(UnexpectedValueException::class);
            $query->fetchInt('Id');
        } finally {
            self::assertNull($fetcher->getDataObject());
        }
    }
}
