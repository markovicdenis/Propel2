<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Formatter;

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\DataFetcher\ArrayDataFetcher;
use Propel\Runtime\Exception\LogicException;
use Propel\Runtime\Formatter\ObjectFormatter;
use Propel\Tests\TestCase;
use stdClass;

/**
 * AbstractFormatter::getSingleObjectFromRow() checks the class it hydrates instead of trusting it.
 */
class SingleObjectFromRowTest extends TestCase
{
    /**
     * @return void
     */
    public function testClassThatIsNotAModelThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('stdClass is not a Propel model');

        (new ObjectFormatter())->getSingleObjectFromRow([], stdClass::class);
    }

    /**
     * @return void
     */
    public function testModelWithoutHydrateThrows(): void
    {
        $class = (new class implements ActiveRecordInterface {
            public function isPrimaryKeyNull(): bool
            {
                return true;
            }
        })::class;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('it must implement ActiveRecordInterface and have a hydrate() method');

        (new ObjectFormatter())->getSingleObjectFromRow([], $class);
    }

    /**
     * @return void
     */
    public function testHydrateMovesTheColumnIndex(): void
    {
        $formatter = new ObjectFormatter();
        $formatter->setDataFetcher(new ArrayDataFetcher([]));
        $col = 1;

        $object = $formatter->getSingleObjectFromRow(['skipped', 'a', 'b', 'next'], HydratesTwoColumns::class, $col);

        $this->assertInstanceOf(HydratesTwoColumns::class, $object);
        $this->assertSame(['a', 'b'], $object->values);
        $this->assertSame(3, $col);
    }

    /**
     * @return void
     */
    public function testHydrateThatReturnsNoColumnIndexThrows(): void
    {
        $class = (new class implements ActiveRecordInterface {
            public function isPrimaryKeyNull(): bool
            {
                return true;
            }

            public function hydrate(array $row, int $startcol = 0, bool $rehydrate = false, string $indexType = 'num'): void
            {
            }
        })::class;
        $formatter = new ObjectFormatter();
        $formatter->setDataFetcher(new ArrayDataFetcher([]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('::hydrate() must return the next column index as an int');

        $formatter->getSingleObjectFromRow([], $class);
    }
}

class HydratesTwoColumns implements ActiveRecordInterface
{
    /**
     * @var list<mixed>
     */
    public array $values = [];

    public function isPrimaryKeyNull(): bool
    {
        return true;
    }

    /**
     * @param array<int, mixed> $row
     * @param int $startcol
     * @param bool $rehydrate
     * @param string $indexType
     *
     * @return int
     */
    public function hydrate(array $row, int $startcol = 0, bool $rehydrate = false, string $indexType = 'num'): int
    {
        $this->values = [$row[$startcol], $row[$startcol + 1]];

        return $startcol + 2;
    }
}
