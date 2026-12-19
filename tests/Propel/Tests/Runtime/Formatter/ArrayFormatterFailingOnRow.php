<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Formatter;

use Propel\Runtime\Formatter\ArrayFormatter;
use RuntimeException;

/**
 * Fails on a chosen row.
 */
class ArrayFormatterFailingOnRow extends ArrayFormatter
{
    public ?int $failOnRow = null;

    private int $row = 0;

    /**
     * @param array $row
     *
     * @throws \RuntimeException
     *
     * @return array
     */
    public function &getStructuredArrayFromRow(array $row): array
    {
        $this->row++;
        if ($this->row === $this->failOnRow) {
            $this->row = 0;

            throw new RuntimeException('Row ' . $this->failOnRow);
        }

        return parent::getStructuredArrayFromRow($row);
    }
}
