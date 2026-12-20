<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Runtime\ActiveQuery\Traits;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\LogicException;
use Propel\Runtime\Exception\UnexpectedValueException;
use Propel\Runtime\Propel;

use function array_is_list;
use function array_key_exists;
use function count;
use function is_array;
use function is_finite;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function preg_match;

/**
 * Read one row directly through the query's normal executor without model hydration.
 */
trait TypedFetchTrait
{
    /**
     * @throws \Propel\Runtime\Exception\UnexpectedValueException
     *
     * @return int|null
     */
    public function fetchInt(string $column, ?ConnectionInterface $con = null): ?int
    {
        $value = $this->fetchRow([$column], $con)[$column] ?? null;
        if ($value === null || is_int($value)) {
            return $value;
        }
        if (is_string($value) && (string)(int)$value === $value) {
            return (int)$value;
        }

        throw new UnexpectedValueException("Expected an in-range integer for $column.");
    }

    /**
     * Preserve exact digits and scale. Floats have already lost the original decimal representation.
     *
     * @throws \Propel\Runtime\Exception\UnexpectedValueException
     *
     * @return string|null
     */
    public function fetchDecimal(string $column, ?ConnectionInterface $con = null): ?string
    {
        $value = $this->fetchRow([$column], $con)[$column] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_int($value) || (is_string($value) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $value))) {
            return (string)$value;
        }

        throw new UnexpectedValueException("Expected an exact decimal for $column.");
    }

    /**
     * @throws \Propel\Runtime\Exception\UnexpectedValueException
     *
     * @return bool|null
     */
    public function fetchBool(string $column, ?ConnectionInterface $con = null): ?bool
    {
        return match ($this->fetchRow([$column], $con)[$column] ?? null) {
            null => null,
            true, 1, '1', 't', 'true' => true,
            false, 0, '0', 'f', 'false' => false,
            default => throw new UnexpectedValueException("Expected a boolean for $column."),
        };
    }

    /**
     * @throws \Propel\Runtime\Exception\UnexpectedValueException
     *
     * @return string|null
     */
    public function fetchString(string $column, ?ConnectionInterface $con = null): ?string
    {
        $value = $this->fetchRow([$column], $con)[$column] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new UnexpectedValueException("Expected a string for $column.");
        }

        return $value;
    }

    /**
     * @throws \Propel\Runtime\Exception\UnexpectedValueException
     *
     * @return float|null
     */
    public function fetchFloat(string $column, ?ConnectionInterface $con = null): ?float
    {
        $value = $this->fetchRow([$column], $con)[$column] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value) || !is_finite((float)$value)) {
            throw new UnexpectedValueException("Expected a finite number for $column.");
        }

        return (float)$value;
    }

    /**
     * The original criteria stay reusable even with keepQuery(false). Only a missing row returns null.
     *
     * @template TColumn of string
     *
     * @param list<TColumn> $columns Unique PHP names on the root model
     *
     * @throws \Propel\Runtime\Exception\LogicException
     * @throws \Propel\Runtime\Exception\UnexpectedValueException
     *
     * @return array<TColumn, bool|int|float|string|null>|null
     */
    public function fetchRow(array $columns, ?ConnectionInterface $con = null): ?array
    {
        if ($columns === []) {
            throw new LogicException('fetchRow() requires a non-empty list of column names.');
        }

        $query = clone $this;
        $con ??= Propel::getServiceContainer()->getReadConnection($query->getDbName());
        $query->basePreSelect($con);
        if ($query->hasSelectClause() || $query->getSelect() !== null || $query->getProjectionColumns() !== null || $query->getWith()) {
            throw new LogicException('Use fetchRow() without select(), project(), eager loading or additional select columns.');
        }

        $table = $query->getTableMapOrFail();
        $prefix = $query->useAliasInSQL ? $query->getModelAlias() : $table->getName();
        $result = [];
        foreach ($columns as $index => $column) {
            $map = $table->getColumnByPhpName($column);
            if ($index !== count($result) || array_key_exists($column, $result)) {
                throw new LogicException('Expected unique PHP column names on the root model.');
            }
            $result[$column] = null;
            $query->addSelectColumn($prefix . '.' . $map->getName());
        }

        $query->limit(1);
        $fetcher = $query->doSelect($con);
        try {
            $row = $fetcher->fetch();
            if ($row === false || $row === null) {
                return null;
            }
            if (!is_array($row) || !array_is_list($row) || count($row) !== count($columns)) {
                throw new UnexpectedValueException('Expected one numeric row matching the requested columns.');
            }
            foreach ($columns as $index => $column) {
                $value = $row[$index];
                if ($value !== null && !is_scalar($value)) {
                    throw new UnexpectedValueException("Expected a scalar or null for $column.");
                }
                $result[$column] = $value;
            }

            return $result;
        } finally {
            $fetcher->close();
        }
    }
}
