<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Formatter;

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Formatter\ObjectFormatter;
use RuntimeException;

use function serialize;

/**
 * Fails on a chosen row, records whether each row's root object was already in the identity map, and exposes that map.
 */
class ObjectFormatterFailingOnRow extends ObjectFormatter
{
    public ?int $failOnRow = null;

    /**
     * @var list<bool>
     */
    public array $rootSeen = [];

    private int $row = 0;

    /**
     * @param array $row
     *
     * @throws \RuntimeException
     *
     * @return \Propel\Runtime\ActiveRecord\ActiveRecordInterface
     */
    public function getAllObjectsFromRow(array $row): ActiveRecordInterface
    {
        $this->row++;
        if ($this->row === $this->failOnRow) {
            $this->row = 0;

            throw new RuntimeException('Row ' . $this->failOnRow);
        }
        $object = parent::getAllObjectsFromRow($row);
        $this->rootSeen[] = isset($this->objects[serialize($object->getPrimaryKey())]);

        return $object;
    }

    /**
     * @return array
     */
    public function identityMap(): array
    {
        return $this->objects;
    }
}
