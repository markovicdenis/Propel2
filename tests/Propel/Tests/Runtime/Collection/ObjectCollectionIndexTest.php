<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Collection;

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Formatter\ObjectFormatter;
use Propel\Tests\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use WeakMap;

use function array_key_last;
use function array_keys;
use function array_pop;
use function array_reverse;
use function array_shift;
use function array_unshift;
use function array_values;
use function count;
use function is_object;

/**
 * Index invariants of ObjectCollection with sparse keys, duplicates and replacements, checked without a database.
 */
class ObjectCollectionIndexTest extends TestCase
{
    /**
     * @return void
     */
    public function testHydrationTrustsOnlyCollectionsWithStandardIdentityChecks(): void
    {
        $owned = new WeakMap();
        $row = new MutableKeyRecord('a');
        $typed = new class () extends ObjectCollection {
        };
        self::assertTrue($typed->canAppendHydrated($row, true, $owned));
        $typed->append($row);
        self::assertFalse($typed->canAppendHydrated(new MutableKeyRecord('a'), false, $owned));
        self::assertFalse($typed->canAppendHydrated(new MutableKeyRecord('b'), false, new WeakMap()));
        $typed->markRecordIndexDirty();
        self::assertFalse($typed->canAppendHydrated(new MutableKeyRecord('b'), false, $owned));

        $custom = new class () extends ObjectCollection {
            /**
             * @return bool
             */
            public function contains(mixed $element): bool
            {
                return true;
            }
        };
        self::assertFalse($custom->canAppendHydrated($row, true, $owned));
    }

    /**
     * @return void
     */
    public function testDifferenceUsesCurrentKeysAndPreservesDuplicates(): void
    {
        $retained = new MutableKeyRecord('a');
        $changed = new MutableKeyRecord('a');
        $right = new ObjectCollection([$changed]);
        $changed->key = 'b';
        $formatter = new ObjectFormatter();
        $left = new ObjectCollection([$retained, $changed, new MutableKeyRecord('b'), $retained], MutableKeyRecord::class, $formatter);
        $diff = $left->diff($right);
        self::assertSame([$retained, $retained], $diff->getArrayCopy());
        self::assertSame($formatter, $diff->getFormatter());
        self::assertSame($left->getFullyQualifiedModel(), $diff->getFullyQualifiedModel());

        $custom = new class () extends ObjectCollection {
            /**
             * @return bool
             */
            public function contains(mixed $element): bool
            {
                return true;
            }
        };
        self::assertCount(0, $left->diff($custom));
        self::assertSame([2], (new ObjectCollection([1, 2]))->diff(new ObjectCollection([1]))->getArrayCopy());
    }

    /**
     * @return void
     */
    public function testDisjointDifferenceHashesEachRecordAtMostTwice(): void
    {
        $left = new ObjectCollection();
        $right = new ObjectCollection();
        for ($i = 0; $i < 100; ++$i) {
            $left[] = new MutableKeyRecord('l' . $i);
            $right[] = new MutableKeyRecord('r' . $i);
        }
        MutableKeyRecord::$hashCodeCalls = 0;
        self::assertCount(100, $left->diff($right));
        self::assertLessThanOrEqual(400, MutableKeyRecord::$hashCodeCalls);
    }

    /**
     * @return void
     */
    public function testAppendAfterASparseOffsetIndexesTheKeyItGets(): void
    {
        $first = new MutableKeyRecord('a');
        $second = new MutableKeyRecord('b');
        $collection = new ObjectCollection();

        $collection[5] = $first;
        $collection[] = $second;

        $this->assertSame([5, 6], array_keys($collection->getData()));
        $this->assertSame(5, $collection->indexOfInstance($first));
        $this->assertSame(6, $collection->indexOfInstance($second));
        $this->assertSame(6, $collection->indexOfSameRecordIndexed(new MutableKeyRecord('b')));
    }

    /**
     * @return void
     */
    public function testReplaceAndRemoveAtASparseKey(): void
    {
        $first = new MutableKeyRecord('a');
        $second = new MutableKeyRecord('b');
        $replacement = new MutableKeyRecord('c');
        $collection = new ObjectCollection();
        $collection[5] = $first;
        $collection[] = $second;

        $collection[5] = $replacement;

        $this->assertFalse($collection->containsInstance($first));
        $this->assertNull($collection->indexOfSameRecordIndexed($first));
        $this->assertSame(5, $collection->indexOfInstance($replacement));

        unset($collection[5]);

        $this->assertSame([$second], $collection->getData());
        $this->assertSame(0, $collection->indexOfInstance($second));
        $this->assertFalse($collection->containsInstance($replacement));

        $collection->removeObject($second);

        $this->assertSame([], $collection->getData());
        $this->assertFalse($collection->containsInstance($second));
    }

    /**
     * @return void
     */
    public function testKeysOutOfOrder(): void
    {
        $first = new MutableKeyRecord('a');
        $second = new MutableKeyRecord('b');
        $third = new MutableKeyRecord('c');
        $collection = new ObjectCollection();

        $collection[5] = $first;
        $collection[2] = $second;
        $collection[] = $third;

        $this->assertSame([5, 2, 6], array_keys($collection->getData()));
        $this->assertSame(2, $collection->indexOfInstance($second));
        $this->assertSame(6, $collection->indexOfInstance($third));

        $collection->removeObject($first);

        $this->assertSame([$second, $third], $collection->getData());
        $this->assertSame(0, $collection->indexOfInstance($second));
        $this->assertSame(1, $collection->indexOfInstance($third));
    }

    /**
     * @return void
     */
    public function testShiftRemovesTheFirstEntryOfASparseCollection(): void
    {
        $first = new MutableKeyRecord('a');
        $second = new MutableKeyRecord('b');
        $collection = new ObjectCollection();
        $collection[5] = $first;
        $collection[] = $second;

        $this->assertSame($first, $collection->shift());
        $this->assertSame([$second], $collection->getData());
        $this->assertSame(0, $collection->indexOfInstance($second));
        $this->assertFalse($collection->containsInstance($first));
    }

    /**
     * @return void
     */
    public function testAnInstanceAddedTwiceSurvivesOnePop(): void
    {
        $record = new MutableKeyRecord('a');
        $collection = new ObjectCollection();
        $collection[] = $record;
        $collection[] = $record;

        $collection->pop();

        $this->assertTrue($collection->containsInstance($record));
        $this->assertSame(0, $collection->indexOfInstance($record));
        $this->assertSame(0, $collection->indexOfSameRecordIndexed($record));
    }

    /**
     * @return void
     */
    public function testTwoInstancesOfOneRecordIndexTheFirstSurvivor(): void
    {
        $other = new MutableKeyRecord('x');
        $first = new MutableKeyRecord('k');
        $second = new MutableKeyRecord('k');
        $collection = new ObjectCollection([$other, $first, $second]);

        $this->assertSame(1, $collection->indexOfSameRecordIndexed($second));
        $this->assertSame(2, $collection->search($second), 'search() prefers the exact instance');

        $collection->removeObject($first);

        $this->assertSame([$other, $second], $collection->getData());
        $this->assertSame(1, $collection->indexOfSameRecordIndexed(new MutableKeyRecord('k')));
        $this->assertSame(1, $collection->indexOfInstance($second));
    }

    /**
     * @return void
     */
    public function testAnObjectReplacedByAScalarLeavesNoIndex(): void
    {
        $record = new MutableKeyRecord('a');
        $collection = new ObjectCollection([$record]);

        $collection[0] = 'scalar';

        $this->assertFalse($collection->containsInstance($record));
        $this->assertNull($collection->indexOfSameRecordIndexed($record));

        $collection[0] = $record;

        $this->assertSame(0, $collection->indexOfInstance($record));
        $this->assertSame(0, $collection->indexOfSameRecordIndexed($record));
    }

    /**
     * @return void
     */
    public function testAppendingDistinctRecordsHashesEachOnce(): void
    {
        MutableKeyRecord::$hashCodeCalls = 0;
        $collection = new ObjectCollection();

        for ($i = 0; $i < 1000; $i++) {
            $collection[] = new MutableKeyRecord('k' . $i);
        }

        $this->assertSame(1000, MutableKeyRecord::$hashCodeCalls);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function seeds(): array
    {
        return [
            'seed 1' => [1],
            'seed 7' => [7],
            'seed 42' => [42],
            'seed 2026' => [2026],
        ];
    }

    /**
     * @param int $seed
     *
     * @return void
     */
    #[DataProvider('seeds')]
    public function testRandomOperationsMatchAPlainArray(int $seed): void
    {
        $random = new Randomizer(new Xoshiro256StarStar($seed));
        $pool = [];
        for ($i = 0; $i < 6; $i++) {
            $pool[] = new MutableKeyRecord('k' . ($i % 4));
        }
        $collection = new ObjectCollection();
        $reference = [];

        for ($step = 0; $step < 500; $step++) {
            $object = $pool[$random->getInt(0, count($pool) - 1)];
            $existingKeys = array_keys($reference);
            $existingKey = $existingKeys === [] ? null : $existingKeys[$random->getInt(0, count($existingKeys) - 1)];
            $operation = $random->getInt(0, 15);
            $message = "seed $seed, step $step, operation $operation";

            switch ($operation) {
                case 0:
                case 1:
                    $collection[] = $object;
                    $reference[] = $object;

                    break;
                case 2:
                    if ($existingKey !== null) {
                        $collection[$existingKey] = $object;
                        $reference[$existingKey] = $object;
                    }

                    break;
                case 3:
                    $key = $random->getInt(0, 12);
                    $collection[$key] = $object;
                    $reference[$key] = $object;

                    break;
                case 4:
                    if ($existingKey !== null) {
                        unset($collection[$existingKey]);
                        unset($reference[$existingKey]);
                        $reference = array_values($reference);
                    }

                    break;
                case 5:
                    $this->assertSame(array_pop($reference), $collection->pop(), $message);

                    break;
                case 6:
                    $this->assertSame(array_shift($reference), $collection->shift(), $message);

                    break;
                case 7:
                    $this->assertSame(array_unshift($reference, $object), $collection->prepend($object), $message);

                    break;
                case 8:
                    $collection->removeObject($object);
                    $key = self::position($reference, $object);
                    if ($key !== null) {
                        unset($reference[$key]);
                        $reference = array_values($reference);
                    }

                    break;
                case 9:
                    $key = self::position($reference, $object);
                    $this->assertSame($key !== null, $collection->removeObjectFast($object), $message);
                    if ($key !== null) {
                        $lastKey = array_key_last($reference);
                        $last = array_pop($reference);
                        if ($key !== $lastKey) {
                            $reference[$key] = $last;
                        }
                    }

                    break;
                case 10:
                    $other = $pool[$random->getInt(0, count($pool) - 1)];
                    $positions = [];
                    foreach ([$object, $other] as $candidate) {
                        $key = self::position($reference, $candidate);
                        if ($key !== null) {
                            $positions[$key] = true;
                        }
                    }
                    $this->assertSame(count($positions), $collection->removeObjects([$object, $other]), $message);
                    if ($positions !== []) {
                        $kept = [];
                        foreach ($reference as $key => $value) {
                            if (!isset($positions[$key])) {
                                $kept[] = $value;
                            }
                        }
                        $reference = $kept;
                    }

                    break;
                case 11:
                    if ($existingKey !== null) {
                        $collection[$existingKey] = 'scalar';
                        $reference[$existingKey] = 'scalar';
                    }

                    break;
                case 12:
                    $object->key = 'k' . $random->getInt(0, 4);
                    $collection->markRecordIndexDirty();

                    break;
                case 13:
                    $spread = [];
                    foreach ($reference as $key => $value) {
                        $spread[$key * 2 + 1] = $value;
                    }
                    $collection->setData($spread);
                    $reference = $spread;

                    break;
                case 14:
                    $reference = array_values(array_reverse($reference));
                    $collection->exchangeArray(array_reverse($collection->getData()));

                    break;
                default:
                    if ($random->getInt(0, 3) === 0) {
                        $collection->clear();
                        $reference = [];
                    }
            }

            $this->assertMatchesReference($reference, $collection, $pool, $message);
        }
    }

    /**
     * @param array<int, mixed> $reference
     * @param \Propel\Runtime\Collection\ObjectCollection $collection
     * @param list<\Propel\Tests\Runtime\Collection\MutableKeyRecord> $pool
     * @param string $message
     *
     * @return void
     */
    private function assertMatchesReference(array $reference, ObjectCollection $collection, array $pool, string $message): void
    {
        $this->assertSame($reference, $collection->getData(), $message);
        foreach ($pool as $i => $object) {
            $instanceKey = self::instancePosition($reference, $object);
            $this->assertSame($instanceKey, $collection->indexOfInstance($object), "$message, instance $i");
            $this->assertSame($instanceKey !== null, $collection->containsInstance($object), "$message, instance $i");
        }
        foreach ($pool as $i => $object) {
            $this->assertSame(self::recordPosition($reference, $object), $collection->indexOfSameRecord($object), "$message, record $i");
        }
        foreach ($pool as $i => $object) {
            $instanceKey = self::instancePosition($reference, $object);
            $recordKey = self::recordPosition($reference, $object);
            $this->assertSame($recordKey, $collection->indexOfSameRecordIndexed($object), "$message, indexed record $i");
            $this->assertSame($instanceKey ?? $recordKey ?? false, $collection->search($object), "$message, search $i");
        }
    }

    /**
     * @param array<int, mixed> $reference
     * @param \Propel\Tests\Runtime\Collection\MutableKeyRecord $object
     *
     * @return int|null
     */
    private static function position(array $reference, MutableKeyRecord $object): ?int
    {
        return self::instancePosition($reference, $object) ?? self::recordPosition($reference, $object);
    }

    /**
     * @param array<int, mixed> $reference
     * @param \Propel\Tests\Runtime\Collection\MutableKeyRecord $object
     *
     * @return int|null
     */
    private static function instancePosition(array $reference, MutableKeyRecord $object): ?int
    {
        foreach ($reference as $key => $value) {
            if ($value === $object) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed> $reference
     * @param \Propel\Tests\Runtime\Collection\MutableKeyRecord $object
     *
     * @return int|null
     */
    private static function recordPosition(array $reference, MutableKeyRecord $object): ?int
    {
        foreach ($reference as $key => $value) {
            if (is_object($value) && $value->key === $object->key) {
                return $key;
            }
        }

        return null;
    }
}
