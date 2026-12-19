<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Generator\Manager;

use Propel\Generator\Exception\LogicException;

use function get_debug_type;
use function is_array;
use function is_string;
use function method_exists;
use function property_exists;
use function sprintf;

/**
 * A migration class from the migrations directory, behind typed methods.
 *
 * Migration classes implement no interface, so that the ones already written keep working: each method checks that the class has what it calls and that the answer has the type the migrate commands need.
 */
final class Migration
{
    /**
     * @param object $migration An instance of a class from the migrations directory.
     */
    public function __construct(private readonly object $migration)
    {
    }

    /**
     * The comment given when the migration was generated, or null when it has none.
     *
     * @return string|null
     */
    public function getComment(): ?string
    {
        if (!property_exists($this->migration, 'comment')) {
            return null;
        }
        $comment = $this->migration->comment;

        return is_string($comment) && $comment !== '' ? $comment : null;
    }

    /**
     * Runs the migration's preUp() hook: false means it asks not to migrate.
     *
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @throws \Propel\Generator\Exception\LogicException When the class has no preUp() method.
     *
     * @return bool
     */
    public function preUp(MigrationManager $manager): bool
    {
        if (!method_exists($this->migration, 'preUp')) {
            throw $this->missing('preUp');
        }

        return $this->migration->preUp($manager) !== false;
    }

    /**
     * Runs the migration's postUp() hook.
     *
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @throws \Propel\Generator\Exception\LogicException When the class has no postUp() method.
     *
     * @return void
     */
    public function postUp(MigrationManager $manager): void
    {
        if (!method_exists($this->migration, 'postUp')) {
            throw $this->missing('postUp');
        }
        $this->migration->postUp($manager);
    }

    /**
     * Runs the migration's preDown() hook: false means it asks not to roll back.
     *
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @throws \Propel\Generator\Exception\LogicException When the class has no preDown() method.
     *
     * @return bool
     */
    public function preDown(MigrationManager $manager): bool
    {
        if (!method_exists($this->migration, 'preDown')) {
            throw $this->missing('preDown');
        }

        return $this->migration->preDown($manager) !== false;
    }

    /**
     * Runs the migration's postDown() hook.
     *
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @throws \Propel\Generator\Exception\LogicException When the class has no postDown() method.
     *
     * @return void
     */
    public function postDown(MigrationManager $manager): void
    {
        if (!method_exists($this->migration, 'postDown')) {
            throw $this->missing('postDown');
        }
        $this->migration->postDown($manager);
    }

    /**
     * @throws \Propel\Generator\Exception\LogicException When the class has no getUpSQL() method.
     *
     * @return array<string, string> The SQL to run, by datasource name.
     */
    public function getUpSQL(): array
    {
        if (!method_exists($this->migration, 'getUpSQL')) {
            throw $this->missing('getUpSQL');
        }

        return $this->sqlByDatasource($this->migration->getUpSQL(), 'getUpSQL');
    }

    /**
     * @throws \Propel\Generator\Exception\LogicException When the class has no getDownSQL() method.
     *
     * @return array<string, string> The SQL to run, by datasource name.
     */
    public function getDownSQL(): array
    {
        if (!method_exists($this->migration, 'getDownSQL')) {
            throw $this->missing('getDownSQL');
        }

        return $this->sqlByDatasource($this->migration->getDownSQL(), 'getDownSQL');
    }

    /**
     * @param mixed $sql What the migration's getUpSQL() or getDownSQL() answered.
     * @param string $method
     *
     * @throws \Propel\Generator\Exception\LogicException When it is not SQL strings by datasource name.
     *
     * @return array<string, string>
     */
    private function sqlByDatasource(mixed $sql, string $method): array
    {
        if (!is_array($sql)) {
            throw new LogicException(sprintf('%s::%s() must return an array of SQL strings by datasource name.', get_debug_type($this->migration), $method));
        }
        $checked = [];
        foreach ($sql as $datasource => $statements) {
            if (!is_string($datasource) || !is_string($statements)) {
                throw new LogicException(sprintf('%s::%s() must return an array of SQL strings by datasource name.', get_debug_type($this->migration), $method));
            }
            $checked[$datasource] = $statements;
        }

        return $checked;
    }

    /**
     * @param string $method The method the migrate commands need.
     *
     * @return \Propel\Generator\Exception\LogicException
     */
    private function missing(string $method): LogicException
    {
        return new LogicException(sprintf('The migration class %s has no %s() method.', get_debug_type($this->migration), $method));
    }
}
