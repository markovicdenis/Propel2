<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Formatter;

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\DataFetcher\DataFetcherInterface;
use Propel\Runtime\Exception\LogicException;
use Propel\Runtime\Map\TableMap;
use ReflectionMethod;
use WeakMap;

use function is_int;

/**
 * Object formatter for Propel query
 * format() returns a ObjectCollection of Propel model objects
 *
 * @author Francois Zaninotto
 */
class ObjectFormatter extends AbstractFormatter
{
    /**
     * @var WeakMap<\Propel\Runtime\Collection\ObjectCollection, int>|null
     */
    private ?WeakMap $joinedCollections = null;

    /**
     * @var array<class-string, array<string, bool>>
     */
    private array $hydrationAdders = [];

    /**
     * @return bool
     */
    private function canAppend(ObjectCollection $collection, object $child, bool $fresh): bool
    {
        return $this->joinedCollections !== null && $collection->canAppendHydrated($child, $fresh, $this->joinedCollections);
    }

    /**
     * @return bool
     */
    private function hasHydrationAdder(object $parent, string $adder, string $init): bool
    {
        $helper = $adder . 'FromHydration';
        if (!method_exists($parent, $helper)) {
            return false;
        }

        $base = new ReflectionMethod($parent, $helper);
        if (!$base->isPublic()) {
            return false;
        }
        foreach ([$adder, 'do' . ucfirst($adder), $init] as $method) {
            if (!method_exists($parent, $method) || (new ReflectionMethod($parent, $method))->getDeclaringClass()->name !== $base->getDeclaringClass()->name) {
                return false;
            }
        }

        return true;
    }

    /**
     * Root objects of the result being formatted, keyed by serialized primary key, so the rows of a one-to-many with() attach to one object. It lives for one format() call only.
     *
     * @var array<string, \Propel\Runtime\ActiveRecord\ActiveRecordInterface>
     */
    protected $objects = [];

    /**
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     *
     * @throws \Propel\Runtime\Exception\LogicException
     *
     * @return \Propel\Runtime\Collection\Collection|array
     */
    public function format(?DataFetcherInterface $dataFetcher = null)
    {
        $this->checkInit();
        if ($dataFetcher) {
            $this->setDataFetcher($dataFetcher);
        } else {
            $dataFetcher = $this->getDataFetcher();
        }

        $this->objects = [];
        try {
            $collection = $this->getCollection();

            if ($this->isWithOneToMany()) {
                if ($this->hasLimit) {
                    throw new LogicException('Cannot use limit() in conjunction with with() on a one-to-many relationship. Please remove the with() call, or the limit() call.');
                }
                $this->joinedCollections = new WeakMap();
                foreach ($dataFetcher as $row) {
                    $object = $this->getAllObjectsFromRow($row);
                    $serializedPk = $this->rootKey($object);

                    if (!isset($this->objects[$serializedPk])) {
                        $this->objects[$serializedPk] = $object;
                        $collection[] = $object;
                    }
                }
            } else {
                // only many-to-one relationships
                foreach ($dataFetcher as $row) {
                    $collection[] = $this->getAllObjectsFromRow($row);
                }
            }
        } finally {
            $this->objects = [];
            $this->joinedCollections = null;
            $this->hydrationAdders = [];
            $dataFetcher->close();
        }

        return $collection;
    }

    /**
     * @return string|null
     */
    public function getCollectionClassName(): ?string
    {
        return $this->getTableMap()->getCollectionClassName();
    }

    /**
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     *
     * @throws \Propel\Runtime\Exception\LogicException
     *
     * @return \Propel\Runtime\ActiveRecord\ActiveRecordInterface|null
     */
    public function formatOne(?DataFetcherInterface $dataFetcher = null): ?ActiveRecordInterface
    {
        $this->checkInit();
        $result = null;

        if ($dataFetcher) {
            $this->setDataFetcher($dataFetcher);
        } else {
            $dataFetcher = $this->getDataFetcher();
        }

        $this->objects = [];
        try {
            if ($this->isWithOneToMany() && $this->hasLimit) {
                throw new LogicException('Cannot use limit() in conjunction with with() on a one-to-many relationship. Please remove the with() call, or the limit() call.');
            }

            if ($this->isWithOneToMany()) {
                $this->joinedCollections = new WeakMap();
            }
            foreach ($dataFetcher as $row) {
                $result = $this->getAllObjectsFromRow($row);
            }
        } finally {
            $this->objects = [];
            $this->joinedCollections = null;
            $this->hydrationAdders = [];
            $dataFetcher->close();
        }

        return $result;
    }

    /**
     * @return bool
     */
    public function isObjectFormatter(): bool
    {
        return true;
    }

    /**
     * @throws \Propel\Runtime\Exception\LogicException
     *
     * @return string
     */
    private function rootKey(ActiveRecordInterface $object): string
    {
        if (!method_exists($object, 'getPrimaryKey')) {
            throw new LogicException($object::class . ' must provide getPrimaryKey() for joined results.');
        }

        return serialize($object->getPrimaryKey());
    }

    /**
     * Override this hook to hydrate fresh objects while retaining the formatter's join handling.
     *
     * @param array<int|string, mixed> $row
     *
     * @throws \Propel\Runtime\Exception\LogicException
     *
     * @return array{?\Propel\Runtime\ActiveRecord\ActiveRecordInterface, int}
     */
    protected function populateRow(TableMap $map, array $row, int $offset, string $indexType): array
    {
        if (!method_exists($map, 'populateObject')) {
            throw new LogicException($map::class . ' must provide populateObject().');
        }
        [$record, $next] = $map->populateObject($row, $offset, $indexType);
        if (($record !== null && !$record instanceof ActiveRecordInterface) || !is_int($next)) {
            throw new LogicException($map::class . '::populateObject() must return a record or null and the next column offset.');
        }

        return [$record, $next];
    }

    /**
     * Hydrates a series of objects from a result row
     * The first object to hydrate is the model of the Criteria
     * The following objects (the ones added by way of ModelCriteria::with()) are linked to the first one
     *
     * @param array<int|string, mixed> $row Data fetched for the root and joined objects.
     *
     * @throws \Propel\Runtime\Exception\LogicException
     *
     * @return \Propel\Runtime\ActiveRecord\ActiveRecordInterface
     */
    public function getAllObjectsFromRow(array $row): ActiveRecordInterface
    {
        $indexType = $this->getDataFetcher()->getIndexType();
        [$obj, $col] = $this->populateRow($this->getTableMap(), $row, 0, $indexType);
        if ($obj === null) {
            throw new LogicException($this->getTableMap()::class . ' did not hydrate a root object.');
        }

        // Only a one-to-many with() fills the map, so a plain query skips the key: with pooling off, a later row of the same record must attach to the object already fetched.
        if ($this->objects !== []) {
            $obj = $this->objects[$this->rootKey($obj)] ?? $obj;
        }

        $hydrationChain = [];

        // related objects added using with()
        foreach ($this->getWith() as $modelWith) {
            [$endObject, $col] = $this->populateRow($modelWith->getTableMap(), $row, $col, $indexType);

            if ($modelWith->getLeftPhpName() !== null && !isset($hydrationChain[$modelWith->getLeftPhpName()])) {
                continue;
            }

            if ($modelWith->isPrimary()) {
                $startObject = $obj;
            } elseif ($hydrationChain && !empty($hydrationChain[$modelWith->getLeftPhpName()])) {
                $startObject = $hydrationChain[$modelWith->getLeftPhpName()];
            } else {
                continue;
            }

            // as we may be in a left join, the endObject may be empty
            // in which case it should not be related to the previous object
            if ($endObject === null || $endObject->isPrimaryKeyNull()) {
                if ($modelWith->isAdd()) {
                    $initMethod = $modelWith->getInitMethod();
                    $startObject->$initMethod(false);
                }

                continue;
            }

            $hydrationChain[$modelWith->getRightPhpName()] = $endObject;

            $relationMethod = $modelWith->getRelationMethod();
            $useIndexedAdder = $modelWith->isAdd() && $this->joinedCollections !== null
                && ($this->hydrationAdders[$startObject::class][$relationMethod] ??= $this->hasHydrationAdder($startObject, $relationMethod, $modelWith->getInitMethod()));
            if ($useIndexedAdder) {
                $startObject->{$relationMethod . 'FromHydration'}($endObject, $this->canAppend(...));
            } else {
                $startObject->$relationMethod($endObject);
            }

            if ($modelWith->isAdd()) {
                $resetPartialMethod = $modelWith->getResetPartialMethod();
                $startObject->$resetPartialMethod(false);
            }
        }

        // columns added using withColumn()
        foreach ($this->getAsColumns() as $alias => $clause) {
            if (!method_exists($obj, 'setVirtualColumn')) {
                throw new LogicException($obj::class . ' must provide setVirtualColumn() for withColumn().');
            }
            $obj->setVirtualColumn($alias, $row[$col]);
            $col++;
        }

        return $obj;
    }
}
