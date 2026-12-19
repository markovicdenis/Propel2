<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Formatter;

use Propel\Runtime\DataFetcher\PDODataFetcher;

/**
 * Counts close() calls on a real statement.
 */
class CountingDataFetcher extends PDODataFetcher
{
    public int $closeCount = 0;

    /**
     * @return void
     */
    public function close(): void
    {
        $this->closeCount++;
        parent::close();
    }
}
