<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Adapter\Pdo;

use PDO;
use Propel\Common\Util\PgsqlArrayCodec;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\Lock;
use Propel\Runtime\Adapter\AdapterInterface;
use Propel\Runtime\Adapter\NullOrdering;
use Propel\Runtime\Adapter\SqlAdapterInterface;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\StatementInterface;
use Propel\Runtime\Exception\InvalidArgumentException;
use Propel\Runtime\Map\ColumnMap;
use Propel\Runtime\Propel;
use PDOStatement;
use RuntimeException;

use function array_map;
use function array_search;
use function array_unique;
use function implode;
use function in_array;
use function sprintf;
use function strtr;
use function substr;
use function is_array;

/**
 * This is used to connect to PostgreSQL databases.
 *
 * @author Hans Lellelid <hans@xmpl.org> (Propel)
 * @author Hakan Tandogan <hakan42@gmx.de> (Torque)
 */
class PgsqlAdapter extends PdoAdapter implements SqlAdapterInterface
{
    /**
     * @see PdoAdapter::SUPPORTS_ALIASES_IN_DELETE
     *
     * @var bool
     */
    protected const SUPPORTS_ALIASES_IN_DELETE = false;

    /**
     * @see PdoAdapter::SUPPORTS_NULL_ORDERING_CLAUSE
     *
     * @var bool
     */
    protected const SUPPORTS_NULL_ORDERING_CLAUSE = true;

    /**
     * PostgreSQL sorts NULL as larger than any other value.
     *
     * @see PdoAdapter::NATIVE_NULL_ORDERING
     *
     * @var \Propel\Runtime\Adapter\NullOrdering
     */
    protected const NATIVE_NULL_ORDERING = NullOrdering::NullsLargest;

    /**
     * Returns SQL which concatenates the second string to the first.
     *
     * @param string $s1 String to concatenate.
     * @param string $s2 String to append.
     *
     * @return string
     */
    public function concatString(string $s1, string $s2): string
    {
        return "($s1 || $s2)";
    }

    /**
     * @inheritDoc
     */
    public function compareRegex($left, $right): string
    {
        return sprintf('%s ~* %s', $left, $right);
    }

    /**
     * Returns SQL which extracts a substring.
     *
     * @param string $s String to extract from.
     * @param int $pos Offset to start from.
     * @param int $len Number of characters to extract.
     *
     * @return string
     */
    public function subString(string $s, int $pos, int $len): string
    {
        return "substring($s from $pos" . ($len > -1 ? "for $len" : '') . ')';
    }

    /**
     * Returns SQL which calculates the length (in chars) of a string.
     *
     * @param string $s String to calculate length of.
     *
     * @return string
     */
    public function strLength(string $s): string
    {
        return "char_length($s)";
    }

    /**
     * @see AdapterInterface::getIdMethod()
     *
     * @return int
     */
    protected function getIdMethod(): int
    {
        return AdapterInterface::ID_METHOD_AUTOINCREMENT;
    }

    /**
     * Gets ID for specified sequence name.
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface $con
     * @param string|null $name
     *
     * @throws \Propel\Runtime\Exception\InvalidArgumentException
     * @return string|int|false
     */
    public function getId(ConnectionInterface $con, ?string $name = null)
    {
        if ($name === null) {
            throw new InvalidArgumentException('Unable to fetch the last inserted ID without sequence name.');
        }

        return $con->lastInsertId($name);
    }

    /**
     * @param \Propel\Runtime\Map\ColumnMap|null $primaryKeyColumn
     *
     * @return string|null
     */
    public function getInsertReturningSql(?ColumnMap $primaryKeyColumn): ?string
    {
        if ($primaryKeyColumn === null || !$primaryKeyColumn->getTable()->isUseIdGenerator() || !$this->isGetIdAfterInsert()) {
            return null;
        }

        return 'RETURNING ' . $this->quoteIdentifier($primaryKeyColumn->getName());
    }

    /**
     * Returns timestamp formatter string for use in date() function.
     *
     * @return string
     */
    public function getTimestampFormatter(): string
    {
        return 'Y-m-d H:i:s.u O';
    }

    /**
     * Returns timestamp formatter string for use in date() function.
     *
     * @return string
     */
    public function getTimeFormatter(): string
    {
        return 'H:i:s.u O';
    }

    /**
     * @see AdapterInterface::applyLimit()
     *
     * @param string $sql
     * @param int $offset
     * @param int $limit
     * @param \Propel\Runtime\ActiveQuery\Criteria|null $criteria
     *
     * @return void
     */
    public function applyLimit(string &$sql, int $offset, int $limit, ?Criteria $criteria = null): void
    {
        if ($limit >= 0) {
            $sql .= sprintf(' LIMIT %u', $limit);
        }
        if ($offset > 0) {
            $sql .= sprintf(' OFFSET %u', $offset);
        }
    }

    /**
     * @param \Propel\Runtime\ActiveQuery\Criteria $criteria
     *
     * @return string
     */
    public function getGroupBy(Criteria $criteria): string
    {
        $groupBy = $criteria->getGroupByColumns();

        if ($groupBy) {
            // check if all selected columns are groupBy'ed.
            $selected = $this->getPlainSelectedColumns($criteria);
            $asSelects = $criteria->getAsColumns();

            foreach ($selected as $colName) {
                if ($this->didHandleAggregateSelect($colName)) {
                    continue;
                }
                if (!in_array($colName, $groupBy, true)) {
                    // is a alias there that is grouped?
                    $alias = array_search($colName, $asSelects);
                    if ($alias) {
                        if (in_array($alias, $groupBy, true)) {
                            continue; // yes, alias is selected.
                        }
                    }
                    $groupBy[] = $colName;
                }
            }
        }

        if ($groupBy) {
            return 'GROUP BY ' . implode(',', $groupBy);
        }

        return '';
    }

    /**
     * @see AdapterInterface::random()
     *
     * @param string|null $seed
     *
     * @return string
     */
    public function random(?string $seed = null): string
    {
        return 'random()';
    }

    /**
     * @see AdapterInterface::quoteIdentifierTable()
     *
     * @param string $table
     *
     * @return string
     */
    public function quoteIdentifierTable(string $table): string
    {
        // e.g. 'database.table alias' should be escaped as '"database"."table" "alias"'
        return '"' . strtr($table, ['.' => '"."', ' ' => '" "']) . '"';
    }

    /**
     * Do Explain Plan for query object or query string
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface $con propel connection
     * @param \Propel\Runtime\ActiveQuery\Criteria|string $query query the criteria or the query string
     *
     * @throws RuntimeException
     *
     * @return \Propel\Runtime\Connection\StatementInterface|PDOStatement|false A PDO statement executed using the connection, ready to be fetched
     */
    public function doExplainPlan(ConnectionInterface $con, $query)
    {
        if ($query instanceof Criteria) {
            $params = [];
            $dbMap = Propel::getServiceContainer()->getDatabaseMap($query->getDbName());
            $sql = $query->createSelectSql($params);
        } else {
            $sql = $query;
        }

        /** @var \Propel\Runtime\Connection\StatementInterface|false $stmt */
        $stmt = $con->prepare($this->getExplainPlanQuery($sql));

        if ($stmt === false) {
            throw new RuntimeException('PdoConnection::prepare() failed and did not return statement object for execution.');
        }

        if ($query instanceof Criteria) {
            $this->bindValues($stmt, $params, $dbMap);
        }

        $stmt->execute();

        return $stmt;
    }

    /**
     * Explain Plan compute query getter
     *
     * @param string $query query to explain
     *
     * @return string
     */
    public function getExplainPlanQuery(string $query): string
    {
        return 'EXPLAIN ' . $query;
    }

    /**
     * @see AdapterInterface::applyLock()
     *
     * @param string $sql
     * @param \Propel\Runtime\ActiveQuery\Lock $lock
     *
     * @return void
     */
    public function applyLock(string &$sql, Lock $lock): void
    {
        $type = $lock->getType();

        if ($type === Lock::SHARED) {
            $sql .= ' FOR SHARE';
        } elseif ($type === Lock::EXCLUSIVE) {
            $sql .= ' FOR UPDATE';
        }

        $tableNames = $lock->getTableNames();
        if ($tableNames) {
            $tableNames = array_map([$this, 'quoteIdentifier'], array_unique($tableNames));
            $sql .= ' OF ' . implode(', ', $tableNames);
        }

        if ($lock->isNoWait()) {
            $sql .= ' NOWAIT';
        } elseif ($lock->isSkipLocked()) {
            $sql .= ' SKIP LOCKED';
        }
    }

    /**
     * PostgreSQL casts belong in SQL, while metadata lookup needs the bare column name.
     *
     * @return string
     */
    protected function bindingColumnName(string $column): string
    {
        $cast = strpos($column, '::');

        return $cast === false ? $column : substr($column, 0, $cast);
    }

    /**
     * @inheritDoc
     *
     * @throws \Propel\Runtime\Exception\InvalidArgumentException
     */
    public function bindValue(StatementInterface $stmt, string $parameter, $value, ColumnMap $cMap, ?int $position = null): bool
    {
        if ($cMap->getType() === 'NATIVE_ARRAY') {
            if (!is_array($value)) {
                throw new InvalidArgumentException('NATIVE_ARRAY values must be PHP arrays.');
            }

            return $stmt->bindValue($parameter, PgsqlArrayCodec::encode($value), PDO::PARAM_STR);
        }

        if ($cMap->getType() === 'UID_BINARY') {
            return $stmt->bindValue($parameter, $value, PDO::PARAM_STR);
        }

        return parent::bindValue($stmt, $parameter, $value, $cMap, $position);
    }

    public function resolveAggregateOrderBy(
        string $clause,
        Criteria $criteria,
        SqlAdapterInterface $adapter
    ): ?string {
        return parent::resolveAggregateOrderBy($clause, $criteria, $this);
    }
}
