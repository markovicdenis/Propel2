<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Connection;

use Closure;
use Propel\Runtime\Connection\PdoConnection;

/**
 * An in-memory SQLite connection whose transaction calls a test can script.
 *
 * Each script receives the real operation and decides whether to run it, return false or throw. The connection counts every call, scripted or not.
 */
class ScriptedPdoConnection extends PdoConnection
{
    /**
     * @var (\Closure(\Closure(): bool): bool)|null
     */
    public ?Closure $onBegin = null;

    /**
     * @var (\Closure(\Closure(): bool): bool)|null
     */
    public ?Closure $onCommit = null;

    /**
     * @var (\Closure(\Closure(): bool): bool)|null
     */
    public ?Closure $onRollBack = null;

    /**
     * @var (\Closure(\Closure(): bool): bool)|null
     */
    public ?Closure $onProbe = null;

    /**
     * @var array<string, int>
     */
    public array $calls = ['begin' => 0, 'commit' => 0, 'rollBack' => 0];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->exec('CREATE TABLE item (id INTEGER PRIMARY KEY)');
    }

    /**
     * Begins the transaction, or runs the begin script with the real begin.
     *
     * @return bool
     */
    public function beginTransaction(): bool
    {
        $this->calls['begin']++;

        return $this->onBegin === null ? parent::beginTransaction() : ($this->onBegin)(parent::beginTransaction(...));
    }

    /**
     * Commits, or runs the commit script with the real commit.
     *
     * @return bool
     */
    public function commit(): bool
    {
        $this->calls['commit']++;

        return $this->onCommit === null ? parent::commit() : ($this->onCommit)(parent::commit(...));
    }

    /**
     * Rolls back, or runs the rollback script with the real rollback.
     *
     * @return bool
     */
    public function rollBack(): bool
    {
        $this->calls['rollBack']++;

        return $this->onRollBack === null ? parent::rollBack() : ($this->onRollBack)(parent::rollBack(...));
    }

    /**
     * Reports the driver state, or runs the probe script with the real probe.
     *
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->onProbe === null ? parent::inTransaction() : ($this->onProbe)(parent::inTransaction(...));
    }

    /**
     * Ends the physical transaction behind the wrapper's back, as a server does after a deadlock or when the session drops.
     *
     * @return void
     */
    public function loseTransaction(): void
    {
        $this->exec('ROLLBACK');
    }

    /**
     * @return void
     */
    public function insertItem(): void
    {
        $this->exec('INSERT INTO item DEFAULT VALUES');
    }

    /**
     * Counts the committed and the pending rows the connection sees.
     *
     * @return int
     */
    public function countItems(): int
    {
        $statement = $this->query('SELECT COUNT(*) FROM item');
        if ($statement === false) {
            return -1;
        }

        return (int)$statement->fetchColumn();
    }
}
