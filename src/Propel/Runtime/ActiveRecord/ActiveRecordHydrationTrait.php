<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\ActiveRecord;

use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\TableMap;

use function sprintf;

trait ActiveRecordHydrationTrait
{
    /** True when this object was hydrated from a column projection. */
    private bool $partialObject = false;

    /** @var array<string, true> PHP column names present in the projection. */
    private array $loadedColumns = [];

    /**
     * @param array<int|string, mixed> $row
     * @param list<string> $columnNames PHP column names in SELECT order
     */
    public function hydrateProjection(array $row, array $columnNames, string $indexType = TableMap::TYPE_NUM): void
    {
        $this->hydratePlannedProjection($row, new ProjectionPlan(static::class, $columnNames, $indexType));
    }

    /**
     * @internal
     *
     * @param array<int|string, mixed> $row
     */
    public function hydratePlannedProjection(array $row, ProjectionPlan $plan): void
    {
        if ($plan->model !== static::class) {
            throw new PropelException(sprintf('Cannot hydrate %s with a projection for %s.', static::class, $plan->model));
        }
        $plan->validate($row);
        if ($plan->compact && method_exists($this, 'beforeCompactProjectionHydration')) {
            $this->beforeCompactProjectionHydration();
        }
        if ($plan->compact && method_exists($this, 'hydrateProjectedSubset')) {
            $this->hydrateProjectedSubset($row, $plan->keys);
        } elseif ($plan->compact && method_exists($this, 'hydrateProjectedScalars')) {
            $this->hydrateProjectedScalars($row, $plan->keys);
        } else {
            $fullRow = array_fill(0, $plan->width, null);
            foreach ($plan->keys as $position => $key) {
                $fullRow[$position] = $row[$key];
            }
            $this->hydrate($fullRow);
        }
        $this->partialObject = true;
        $this->loadedColumns = $plan->loaded;
    }

    public function isPartial(): bool
    {
        return $this->partialObject;
    }

    /** @return list<string> */
    public function getLoadedColumns(): array
    {
        return array_keys($this->loadedColumns);
    }

    public function isColumnLoaded(string $columnName): bool
    {
        return !$this->partialObject || isset($this->loadedColumns[$columnName]);
    }

    /**
     * Generated scalar getters call this before reading their backing property.
     * A missing value is never indistinguishable from a stored NULL.
     */
    protected function assertColumnLoaded(string $columnName): void
    {
        if (!$this->isColumnLoaded($columnName)) {
            throw new PropelException(sprintf(
                'Column "%s" was not selected for partial %s. Reload the object before accessing it.',
                $columnName,
                static::class
            ));
        }
    }

    /** Restores full-object semantics after a generated hydrate() call. */
    protected function resetProjectionState(): void
    {
        $this->partialObject = false;
        $this->loadedColumns = [];
    }

    /**
     * Resolves and optionally transforms a hydrated row value.
     */
    protected function resolveFromRow(
        array $row,
        int $position,
        int $startcol = 0,
        string $indexType = TableMap::TYPE_NUM,
        ?callable $transformer = null
    ): mixed {
        $value = $this->getRowValue($row, $position, $startcol, $indexType);

        if ($value === null) {
            return null;
        }

        return $transformer ? $transformer($value) : $value;
    }

    /**
     * Gets a row value by schema position and index type.
     *
     * @throws PropelException
     */
    protected function getRowValue(array $row, int $position, int $offset = 0, string $indexType = TableMap::TYPE_NUM): mixed
    {
        $key = $indexType === TableMap::TYPE_NUM
            ? $position + $offset
            : ((static::TABLE_MAP)::getFieldNames($indexType)[$position] ?? null);

        if ($key === null) {
            throw new PropelException("'$position' could not be found in the field names of type '$indexType'.");
        }

        return $row[$key];
    }
}
