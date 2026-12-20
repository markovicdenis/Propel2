<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Adapter\Pdo;

use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use Propel\Generator\Model\PropelTypes;
use Propel\Runtime\ActiveQuery\AggregationConfig;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Adapter\NullOrdering;
use Propel\Runtime\Adapter\Pdo\PgsqlAdapter;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Connection\StatementInterface;
use Propel\Runtime\Map\DatabaseMap;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use Propel\Runtime\ServiceContainer\StandardServiceContainer;
use Propel\Tests\Bookstore\BookQuery;
use Propel\Tests\Bookstore\Map\BookTableMap;
use Propel\Tests\TestCaseFixtures;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Pgsql adapter
 *
 * @author Kévin Gomez <contact@kevingomez.fr>
 */
class PgsqlAdapterTest extends TestCaseFixtures
{
    /**
     * @return void
     */
    public function testRepeatedBindingsResolveMetadataOnceAndKeepCastAndValueOrder(): void
    {
        $map = new class ('pgsql') extends DatabaseMap {
            public int $lookups = 0;

            /**
             * @return \Propel\Runtime\Map\TableMap
             */
            public function getTable(string $name): TableMap
            {
                ++$this->lookups;

                return parent::getTable($name);
            }
        };
        $table = new TableMap('events', $map);
        $table->addColumn('id', 'Id', 'INTEGER');
        $table->addColumn('code', 'Code', 'VARCHAR');
        $map->addTableObject($table);
        $statement = (new ConnectionWrapper(new PdoConnection('sqlite::memory:')))->prepare('SELECT :p1, :p2, :p3, :p4, :p5');
        $map->lookups = 0;
        (new PgsqlAdapter())->bindValues($statement, [
            ['table' => 'events', 'column' => 'id::bigint', 'value' => 42],
            ['table' => 'events', 'column' => 'id::bigint', 'value' => 7],
            ['value' => null],
            ['value' => 'text', 'type' => PDO::PARAM_STR],
            ['table' => 'events', 'column' => 'code', 'value' => '009'],
        ], $map);
        $statement->execute();
        self::assertSame([42, 7, null, 'text', '009'], $statement->fetch(PDO::FETCH_NUM));
        self::assertSame(2, $map->lookups);
    }

    /**
     * @return string
     */
    protected function getDriver()
    {
        return 'pgsql';
    }

    /**
     * @return void
     */
    public function testPrimaryKeyIsRetrievedAfterInsert()
    {
        $adapter = new PgsqlAdapter();

        $this->assertFalse($adapter->isGetIdBeforeInsert());
        $this->assertTrue($adapter->isGetIdAfterInsert());
    }

    /**
     * @return void
     */
    public function testGetIdUsesLastInsertIdWithSequenceName()
    {
        $adapter = new PgsqlAdapter();
        /** @var ConnectionInterface&MockObject $connection */
        $connection = $this->createMock(ConnectionInterface::class);
        $connection
            ->expects($this->once())
            ->method('lastInsertId')
            ->with('logs_id_seq')
            ->willReturn('42');

        $this->assertSame('42', $adapter->getId($connection, 'logs_id_seq'));
    }

    protected function createPgsqlSql(Criteria $query): string
    {
        $params = [];
        $serviceContainer = Propel::getServiceContainer();
        if ($serviceContainer instanceof StandardServiceContainer) {
            $serviceContainer->setAdapter('pgsql', new PgsqlAdapter());
        }
        $query->setDbName('pgsql');

        return $query->createSelectSql($params);
    }

    /**
     * @return void
     */
    public function testGetExplainPlanQuery()
    {
        $db = new PgsqlAdapter();
        $query = 'SELECT B.* FROM (SELECT A.*, rownum AS PROPEL_ROWNUM FROM (SELECT book.ID AS ORA_COL_ALIAS_0, book.TITLE AS ORA_COL_ALIAS_1, book.ISBN AS ORA_COL_ALIAS_2, book.PRICE AS ORA_COL_ALIAS_3, book.PUBLISHER_ID AS ORA_COL_ALIAS_4, book.AUTHOR_ID AS ORA_COL_ALIAS_5, author.ID AS ORA_COL_ALIAS_6, author.FIRST_NAME AS ORA_COL_ALIAS_7, author.LAST_NAME AS ORA_COL_ALIAS_8, author.EMAIL AS ORA_COL_ALIAS_9, author.AGE AS ORA_COL_ALIAS_10, book.PRICE AS BOOK_PRICE FROM book, author) A ) B WHERE  B.PROPEL_ROWNUM <= 1';
        $expected = 'EXPLAIN SELECT B.* FROM (SELECT A.*, rownum AS PROPEL_ROWNUM FROM (SELECT book.ID AS ORA_COL_ALIAS_0, book.TITLE AS ORA_COL_ALIAS_1, book.ISBN AS ORA_COL_ALIAS_2, book.PRICE AS ORA_COL_ALIAS_3, book.PUBLISHER_ID AS ORA_COL_ALIAS_4, book.AUTHOR_ID AS ORA_COL_ALIAS_5, author.ID AS ORA_COL_ALIAS_6, author.FIRST_NAME AS ORA_COL_ALIAS_7, author.LAST_NAME AS ORA_COL_ALIAS_8, author.EMAIL AS ORA_COL_ALIAS_9, author.AGE AS ORA_COL_ALIAS_10, book.PRICE AS BOOK_PRICE FROM book, author) A ) B WHERE  B.PROPEL_ROWNUM <= 1';

        $this->assertEquals($expected, $db->getExplainPlanQuery($query), 'getExplainPlanQuery() returns a SQL Explain query');
    }

    /**
     * Test `applyLock`
     *
     * @return void
     */
    #[Group('pgsql')]
    public function testSimpleLock(): void
    {
        $c = new BookQuery();
        $c->addSelectColumn(BookTableMap::COL_ID);
        $c->lockForShare();

        $result = $this->createPgsqlSql($c);

        $expected = 'SELECT book.id FROM book FOR SHARE';

        $this->assertEquals($expected, $result);
    }

    /**
     * Test `applyLock`
     *
     * @return void
     */
    #[Group('pgsql')]
    public function testComplexLock(): void
    {
        $c = new BookQuery();
        $c->addSelectColumn(BookTableMap::COL_ID);
        $c->lockForUpdate([BookTableMap::TABLE_NAME], true);

        $result = $this->createPgsqlSql($c);

        $expected = 'SELECT book.id FROM book FOR UPDATE OF "book" NOWAIT';

        $this->assertEquals($expected, $result);
    }

    /**
     * Test `applyLock`
     *
     * @return void
     */
    #[Group('pgsql')]
    public function testSkipLockedLock(): void
    {
        $c = new BookQuery();
        $c->addSelectColumn(BookTableMap::COL_ID);
        $c->lockForUpdate([BookTableMap::TABLE_NAME], false, true);

        $result = $this->createPgsqlSql($c);

        $expected = 'SELECT book.id FROM book FOR UPDATE OF "book" SKIP LOCKED';

        $this->assertEquals($expected, $result);
    }

    /**
     * @return void
     */
    #[Group('pgsql')]
    public function testSubQueryWithSharedLock()
    {
        $subCriteria = new BookQuery();
        $subCriteria->addSelectColumn(BookTableMap::COL_ID);
        $subCriteria->setDbName('pgsql');
        $subCriteria->lockForShare([BookTableMap::TABLE_NAME]);

        $c = new BookQuery();
        $c->addSelectColumn(BookTableMap::COL_ID);
        $c->addSelectQuery($subCriteria, 'subCriteriaAlias', false);
        $c->lockForShare([BookTableMap::TABLE_NAME], true);

        $expected = 'SELECT book.id FROM book, (SELECT book.id FROM book FOR SHARE OF "book") AS subCriteriaAlias FOR SHARE OF "book" NOWAIT';

        $this->assertSame($expected, $this->createPgsqlSql($c), 'Subquery contains shared read lock');
    }

    /**
     * @return void
     */
    #[Group('pgsql')]
    public function testOrderByAggregateAliasUsesUnderlyingExpression()
    {
        $query = BookQuery::create()
            ->addSelectColumn(BookTableMap::COL_AUTHOR_ID)
            ->withColumn('MAX(Book.Id)', 'CreatedAt')
            ->groupBy('Book.AuthorId')
            ->orderBy('CreatedAt', Criteria::DESC);

        $generatedSql = $this->createPgsqlSql($query);

        $this->assertStringContainsString('MAX(book.id) AS "CreatedAt"', $generatedSql);
        $this->assertStringContainsString('ORDER BY MAX(book.id) DESC', $generatedSql);
        $this->assertStringNotContainsString('ANY_VALUE(MAX(book.id))', $generatedSql);
        $this->assertStringNotContainsString('ORDER BY CreatedAt DESC', $generatedSql);
    }

    /**
     * @return void
     */
    #[Group('pgsql')]
    public function testOrderByAliasedExtraAggregationUsesUnderlyingExpression()
    {
        $query = new class () extends BookQuery {
            public function getDefaultAggregationConfigs(): array
            {
                return [
                    BookTableMap::COL_TITLE => AggregationConfig::create(function: 'MAX'),
                ];
            }
        };

        $query
            ->addSelectColumn(BookTableMap::COL_AUTHOR_ID)
            ->addSelectColumn(BookTableMap::COL_TITLE)
            ->groupBy('Book.AuthorId')
            ->withAggregation('Book.Title')
            ->withAggregation('Book.Title', 'MIN', 'MinTitle')
            ->orderBy('MinTitle', Criteria::DESC);

        $generatedSql = $this->createPgsqlSql($query);

        $this->assertStringContainsString('MIN(book.title) AS "MinTitle"', $generatedSql);
        $this->assertStringContainsString('ORDER BY MIN(book.title) DESC', $generatedSql);
        $this->assertStringNotContainsString('ORDER BY MinTitle DESC', $generatedSql);
    }

    /**
     * @return void
     */
    #[Group('database')]
    #[Group('pgsql')]
    public function testGroupedOpaqueColumnsUseAnyValue(): void
    {
        $tableMap = new TableMap('grouped_value', new DatabaseMap('pgsql'));
        $tableMap->addColumn('group_id', 'GroupId', PropelTypes::INTEGER, true);
        $columns = [
            'uuid' => PropelTypes::UUID,
            'uuid_binary' => PropelTypes::UUID_BINARY,
            'uid' => PropelTypes::UID,
            'uid_binary' => PropelTypes::UID_BINARY,
            'payload' => PropelTypes::JSON,
            'legacy_values' => PropelTypes::PHP_ARRAY,
            'native_values' => PropelTypes::NATIVE_ARRAY,
            'metadata' => PropelTypes::OBJECT,
            'shape' => PropelTypes::GEOMETRY,
        ];
        foreach ($columns as $name => $type) {
            $tableMap->addColumn($name, ucfirst($name), $type);
        }

        $query = new class ($tableMap) extends ModelCriteria {
            private TableMap $testTableMap;

            /**
             * @param TableMap $testTableMap
             */
            public function __construct(TableMap $testTableMap)
            {
                $this->testTableMap = $testTableMap;

                parent::__construct();
            }

            /**
             * @return TableMap|null
             */
            public function getTableMap(): ?TableMap
            {
                return $this->testTableMap;
            }
        };
        $query->addSelectColumn('grouped_value.group_id');
        foreach (array_keys($columns) as $name) {
            $query->addSelectColumn("grouped_value.$name");
        }
        $query->addGroupByColumn('grouped_value.group_id');

        $fromClause = [];
        $sql = (new PgsqlAdapter())->createSelectSqlPart($query, $fromClause);

        foreach (array_keys($columns) as $name) {
            $this->assertStringContainsString("ANY_VALUE(grouped_value.$name)", $sql);
            $this->assertStringNotContainsString("MAX(grouped_value.$name)", $sql);
        }
    }

    /**
     * Builds the SQL of a query against the bookstore database map, using a PostgreSQL
     * adapter with the given null ordering.
     *
     * @param \Propel\Runtime\ActiveQuery\Criteria $query
     * @param \Propel\Runtime\Adapter\NullOrdering|null $nullOrdering
     *
     * @return string
     */
    protected function createBookstorePgsqlSql(Criteria $query, ?NullOrdering $nullOrdering = null): string
    {
        $params = [];
        $adapter = (new PgsqlAdapter())->setNullOrdering($nullOrdering);
        $serviceContainer = Propel::getServiceContainer();
        if ($serviceContainer instanceof StandardServiceContainer) {
            $serviceContainer->setAdapter(BookTableMap::DATABASE_NAME, $adapter);
        }
        $query->setDbName(BookTableMap::DATABASE_NAME);

        return $query->createSelectSql($params);
    }

    /**
     * @return void
     */
    public function testOrderByUsesNativeNullOrderingByDefault(): void
    {
        $sql = $this->createBookstorePgsqlSql(BookQuery::create()->orderByPrice(Criteria::DESC));

        $this->assertStringEndsWith('ORDER BY book.price DESC', $sql);
    }

    /**
     * @return void
     */
    public function testOrderByAppendsNullsLastToDescendingOrderOfNullableColumn(): void
    {
        $sql = $this->createBookstorePgsqlSql(
            BookQuery::create()->orderByPrice(Criteria::DESC),
            NullOrdering::NullsSmallest,
        );

        $this->assertStringEndsWith('ORDER BY book.price DESC NULLS LAST', $sql);
    }

    /**
     * @return void
     */
    public function testOrderByAppendsNullsFirstToAscendingOrderOfNullableColumn(): void
    {
        $sql = $this->createBookstorePgsqlSql(
            BookQuery::create()->orderByPrice(Criteria::ASC),
            NullOrdering::NullsSmallest,
        );

        $this->assertStringEndsWith('ORDER BY book.price ASC NULLS FIRST', $sql);
    }

    /**
     * A NOT NULL column orders the same either way, so it keeps the ordering that
     * indexes can satisfy.
     *
     * @return void
     */
    public function testOrderByLeavesNotNullColumnsAlone(): void
    {
        $sql = $this->createBookstorePgsqlSql(
            BookQuery::create()->orderByTitle(Criteria::DESC),
            NullOrdering::NullsSmallest,
        );

        $this->assertStringEndsWith('ORDER BY book.title DESC', $sql);
    }

    /**
     * @return void
     */
    public function testOrderByDoesNotSpellOutTheNullOrderingOfPostgres(): void
    {
        $sql = $this->createBookstorePgsqlSql(
            BookQuery::create()->orderByPrice(Criteria::DESC),
            NullOrdering::NullsLargest,
        );

        $this->assertStringEndsWith('ORDER BY book.price DESC', $sql);
    }

    /**
     * @return void
     */
    public function testOrderByAppliesNullOrderingToEveryClauseEntry(): void
    {
        $query = BookQuery::create()
            ->orderByPrice(Criteria::DESC)
            ->orderByTitle(Criteria::ASC)
            ->orderById(Criteria::DESC);

        $sql = $this->createBookstorePgsqlSql($query, NullOrdering::NullsSmallest);

        $this->assertStringEndsWith('ORDER BY book.price DESC NULLS LAST,book.title ASC,book.id DESC', $sql);
    }

    /**
     * @return void
     */
    public function testOrderByUsesDefaultNullOrderingWhenAdapterHasNoSetting(): void
    {
        PgsqlAdapter::setDefaultNullOrdering(NullOrdering::NullsSmallest);

        try {
            $sql = $this->createBookstorePgsqlSql(BookQuery::create()->orderByPrice(Criteria::DESC));
        } finally {
            PgsqlAdapter::setDefaultNullOrdering(NullOrdering::Native);
        }

        $this->assertStringEndsWith('ORDER BY book.price DESC NULLS LAST', $sql);
    }

    /**
     * @return void
     */
    public function testAdapterNullOrderingOverridesDefault(): void
    {
        PgsqlAdapter::setDefaultNullOrdering(NullOrdering::NullsSmallest);

        try {
            $sql = $this->createBookstorePgsqlSql(
                BookQuery::create()->orderByPrice(Criteria::DESC),
                NullOrdering::Native,
            );
        } finally {
            PgsqlAdapter::setDefaultNullOrdering(NullOrdering::Native);
        }

        $this->assertStringEndsWith('ORDER BY book.price DESC', $sql);
    }

    /**
     * @return void
     */
    public function testBindValuesUsesStringBindingForUidBinaryColumns(): void
    {
        $adapter = new PgsqlAdapter();
        $dbMap = new DatabaseMap('pgsql');
        $tableMap = new TableMap('game_session', $dbMap);
        $tableMap->addColumn('uuid', 'Uuid', 'UID_BINARY');
        $dbMap->addTableObject($tableMap);

        $stmt = $this->createMock(StatementInterface::class);
        $stmt
            ->expects($this->once())
            ->method('bindValue')
            ->with(':p1', '0197702f-8b6c-73d0-9f02-32594f9c6a2a', PDO::PARAM_STR)
            ->willReturn(true);

        $adapter->bindValues($stmt, [[
            'table' => 'game_session',
            'column' => 'uuid',
            'value' => '0197702f-8b6c-73d0-9f02-32594f9c6a2a',
        ]], $dbMap);
    }
}
