<?php

/**
 * MIT License. This file is part of the Propel package.
 * See the LICENSE file distributed with this source code.
 */

namespace Propel\Runtime\Formatter;

use Override;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\ActiveRecord\ProjectionPlan;
use Propel\Runtime\DataFetcher\DataFetcherInterface;
use Propel\Runtime\Exception\LogicException;
use ReflectionMethod;

use function sprintf;

/**
 * Formats selected root-table columns as partial model objects.
 *
 * It deliberately bypasses TableMap::populateObject(), preventing projected
 * data from entering or overwriting Propel's normal instance pool. Joins and
 * virtual columns need a multi-model projection plan and are rejected in v1.
 */
class ProjectionObjectFormatter extends ObjectFormatter
{
    private ?ProjectionPlan $plan = null;

    /**
     * @return void
     */
    #[Override]
    public function setDataFetcher(DataFetcherInterface $dataFetcher): void
    {
        $this->plan = null;
        parent::setDataFetcher($dataFetcher);
    }

    /** @var list<string> */
    private array $projectionColumns = [];

    /** @param list<string> $projectionColumns PHP column names in SELECT order */
    public function setProjectionColumns(array $projectionColumns): self
    {
        $this->plan = null;
        $this->projectionColumns = $projectionColumns;

        return $this;
    }

    /** @return list<string> */
    public function getProjectionColumns(): array
    {
        return $this->projectionColumns;
    }

    public function getAllObjectsFromRow(array $row): ActiveRecordInterface
    {
        if ($this->getWith() || $this->getAsColumns()) {
            throw new LogicException('Projection queries do not support with(), joinWith(), or withColumn().');
        }

        $class = $this->getClass();
        if ($class === null) {
            throw new LogicException('Projection formatter requires a model class.');
        }

        $object = new $class();
        if (!$object instanceof ActiveRecordInterface || !method_exists($object, 'hydrateProjection')) {
            throw new LogicException(sprintf('%s must implement ActiveRecordInterface and provide hydrateProjection().', $class));
        }

        $indexType = $this->getDataFetcher()->getIndexType();
        if (!method_exists($object, 'hydratePlannedProjection')) {
            $object->hydrateProjection($row, $this->projectionColumns, $indexType);

            return $object;
        }

        if ($this->plan?->model !== $object::class || $this->plan->indexType !== $indexType) {
            $projection = new ReflectionMethod($object, 'hydrateProjection');
            $planned = new ReflectionMethod($object, 'hydratePlannedProjection');
            if ($projection->getDeclaringClass()->name !== $planned->getDeclaringClass()->name) {
                $object->hydrateProjection($row, $this->projectionColumns, $indexType);

                return $object;
            }
            $this->plan = new ProjectionPlan($object::class, $this->projectionColumns, $indexType);
        }
        $object->hydratePlannedProjection($row, $this->plan);

        return $object;
    }
}
