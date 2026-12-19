<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Connection;

use Propel\Runtime\Connection\Exception\ConnectionException;
use Throwable;

/**
 * Transaction helper trait
 */
trait TransactionTrait
{
    /**
     * Executes the given callable within a transaction.
     * This helper method takes care to commit or rollback the transaction.
     *
     * In case you want the transaction to rollback just throw an Throwable of any type.
     *
     * The callable runs only once the transaction has begun. A failed rollback does not replace the callable's error.
     *
     * @param callable $callable A callable to be wrapped in a transaction
     *
     * @throws \Propel\Runtime\Connection\Exception\ConnectionException When the transaction cannot begin or commit.
     * @throws Throwable Re-throws a possible <code>Throwable</code> triggered by the callable.
     *
     * @return mixed Returns the result of the callable.
     */
    public function transaction(callable $callable)
    {
        if (!$this->beginTransaction()) {
            throw new ConnectionException('Could not begin a transaction.');
        }

        try {
            $result = $callable();

            if (!$this->commit()) {
                throw new ConnectionException('Could not commit the transaction.');
            }

            return $result;
        } catch (Throwable $e) {
            try {
                $this->rollBack();
            } catch (Throwable) {
                // The first error explains the failure. The rollback can fail after it, for example because a failed commit already ended the transaction.
            }

            throw $e;
        }
    }

    /**
     * @return bool
     */
    abstract public function beginTransaction(): bool;

    /**
     * @return bool
     */
    abstract public function commit(): bool;

    /**
     * @return bool
     */
    abstract public function rollBack(): bool;
}
