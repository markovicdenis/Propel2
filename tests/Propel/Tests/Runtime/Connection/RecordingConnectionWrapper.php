<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Connection;

use Propel\Runtime\Connection\ConnectionWrapper;

/**
 * Records each call of the transaction-loss hook with the depth the hook saw.
 */
class RecordingConnectionWrapper extends ConnectionWrapper
{
    /**
     * @var list<int>
     */
    public array $depthsSeenOnLoss = [];

    /**
     * @return void
     */
    protected function onTransactionStateLost(): void
    {
        $this->depthsSeenOnLoss[] = $this->getNestedTransactionCount();
    }
}
