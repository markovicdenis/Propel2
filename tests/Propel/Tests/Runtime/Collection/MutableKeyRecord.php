<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Collection;

/**
 * A record whose identity is its public key, which tests may change while the record sits in a collection.
 */
final class MutableKeyRecord
{
    public static int $hashCodeCalls = 0;

    /**
     * @param string $key
     */
    public function __construct(public string $key)
    {
    }

    /**
     * @return string
     */
    public function hashCode(): string
    {
        self::$hashCodeCalls++;

        return $this->key;
    }
}
