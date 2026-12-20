<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Runtime\Connection;

use Throwable;

use function hrtime;

/**
 * @internal
 */
final readonly class QueryTimer
{
    /**
     * @param int $started Monotonic time in nanoseconds.
     */
    public function __construct(private QueryProfile $profile, private int $started)
    {
    }

    /**
     * @return void
     */
    public function finish(string $sql): void
    {
        try {
            $this->profile->record($sql, hrtime(true) - $this->started);
        } catch (Throwable) {
            // Diagnostics must never replace a driver exception or change a transaction outcome.
        }
    }
}
