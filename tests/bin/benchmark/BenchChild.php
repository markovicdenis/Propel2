<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Tests\Benchmark;

use Override;

class BenchChild extends Base\BenchChild
{
    public static int $hashes = 0;

    /**
     * @return string|int
     */
    #[Override]
    public function hashCode(): int|string
    {
        ++self::$hashes;

        return parent::hashCode();
    }
}
