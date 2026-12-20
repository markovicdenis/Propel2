<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Runtime\ActiveRecord;

use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\TableMap;
use ReflectionMethod;

use function array_is_list;
use function array_key_exists;
use function count;
use function defined;
use function in_array;
use function is_array;
use function is_string;
use function method_exists;
use function sprintf;

/**
 * @internal Column mapping for one projection result.
 */
final readonly class ProjectionPlan
{
    /**
     * @var array<int, string|int> Full hydration position to input key.
     */
    public array $keys;

    /**
     * @var array<string, true>
     */
    public array $loaded;

    /**
     * @var list<string>
     */
    private array $names;

    public int $width;

    public bool $compact;

    /**
     * @param class-string $model
     * @param list<string> $columns
     *
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function __construct(
        public string $model,
        array $columns,
        public string $indexType,
    ) {
        $tableMap = $model::TABLE_MAP;
        if (!defined($tableMap . '::HYDRATE_COLUMN_NAMES')) {
            throw new PropelException(sprintf('%s is missing HYDRATE_COLUMN_NAMES. Regenerate models before using projections.', $tableMap));
        }
        $names = $tableMap::HYDRATE_COLUMN_NAMES;
        if (!is_array($names) || !array_is_list($names)) {
            throw new PropelException(sprintf('%s::HYDRATE_COLUMN_NAMES must be a list of PHP column names.', $tableMap));
        }
        $positions = [];
        foreach ($names as $offset => $name) {
            if (!is_string($name)) {
                throw new PropelException(sprintf('%s::HYDRATE_COLUMN_NAMES contains a non-string name.', $tableMap));
            }
            $positions[$name] = $offset;
        }
        $keys = [];
        $loaded = [];
        foreach ($columns as $index => $column) {
            if (!isset($positions[$column])) {
                if (in_array($column, $tableMap::getFieldNames(TableMap::TYPE_PHPNAME), true)) {
                    throw new PropelException(sprintf('Lazy-loaded column "%s" cannot be used in a projection for %s.', $column, $model));
                }

                throw new PropelException(sprintf('Unknown projection column "%s" for %s.', $column, $model));
            }
            $keys[$positions[$column]] = $indexType === TableMap::TYPE_NUM
                ? $index
                : $tableMap::translateFieldName($column, TableMap::TYPE_PHPNAME, $indexType);
            $loaded[$column] = true;
        }

        $this->keys = $keys;
        $this->loaded = $loaded;
        $this->names = $names;
        $this->width = count($names);
        $this->compact = $indexType === TableMap::TYPE_NUM && $this->supportsCompactHydration();
    }

    /**
     * @return bool
     */
    private function supportsCompactHydration(): bool
    {
        $model = $this->model;
        $method = 'hydrateProjectedScalars';
        if (method_exists($model, 'hydrateProjectedSubset')) {
            if (!defined($model . '::FULL_HYDRATION_POSITIONS') || !is_array($model::FULL_HYDRATION_POSITIONS)) {
                return false;
            }
            foreach ($model::FULL_HYDRATION_POSITIONS as $position) {
                if (isset($this->keys[$position])) {
                    return false;
                }
            }
            $method = 'hydrateProjectedSubset';
        } elseif (!method_exists($model, $method)) {
            return false;
        }
        $base = (new ReflectionMethod($model, $method))->getDeclaringClass()->name;
        $hydrate = (new ReflectionMethod($model, 'hydrate'))->getDeclaringClass()->name;
        if ($hydrate !== $base) {
            // An overridden hydrate() must explicitly provide its equivalent compact hook.
            if (!method_exists($model, 'beforeCompactProjectionHydration')) {
                return false;
            }
            $hook = new ReflectionMethod($model, 'beforeCompactProjectionHydration');
            if ($hook->isPrivate() || $hook->getDeclaringClass()->name !== $hydrate) {
                return false;
            }
        }
        foreach (['resolveFromRow', 'getRowValue'] as $method) {
            if ((new ReflectionMethod($this->model, $method))->getDeclaringClass()->name !== $base) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int|string, mixed> $row
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return void
     */
    public function validate(array $row): void
    {
        foreach ($this->keys as $position => $key) {
            if (!array_key_exists($key, $row)) {
                $name = $this->names[$position];

                throw new PropelException(sprintf('Projection result is missing column "%s" for %s.', $name, $this->model));
            }
        }
    }
}
