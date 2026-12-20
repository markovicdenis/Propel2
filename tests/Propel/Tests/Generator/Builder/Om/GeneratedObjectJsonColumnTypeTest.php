<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Generator\Builder\Om;

use ComplexColumnTypeJsonEntity;
use ComplexColumnTypeJsonEntityQuery;
use JsonException;
use Map\ComplexColumnTypeJsonEntityTableMap;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Generator\Util\QuickBuilder;
use Propel\Runtime\Exception\PropelException;
use Propel\Tests\TestCase;
use PublicComplexColumnTypeJsonEntity;
use stdClass;

use function str_repeat;

/**
 * Tests generated JSON accessors and mutators.
 *
 * @author Francois Zaninotto
 */
class GeneratedObjectJsonColumnTypeTest extends TestCase
{
    /**
     * @return void
     */
    public function setUp(): void
    {
        if (!class_exists('ComplexColumnTypeJsonEntity')) {
            $schema = <<<EOF
<database name="generated_object_complex_type_test_json">
    <table name="complex_column_type_json_entity">
        <column name="id" primaryKey="true" type="INTEGER" autoIncrement="true"/>
        <column name="bar" type="JSON" sqlType="json" default='{"defaultKey":"defaultValue"}'/>
    </table>
</database>
EOF;
            QuickBuilder::buildSchema($schema);
            // ok this is hackish but it makes testing of getter and setter independent of each other
            $publicAccessorCode = <<<EOF
class PublicComplexColumnTypeJsonEntity extends ComplexColumnTypeJsonEntity
{
    public \$bar;
}
EOF;
            eval($publicAccessorCode);
        }
    }

    /**
     * @return void
     */
    public function testGetter()
    {
        $this->assertTrue(method_exists('ComplexColumnTypeJsonEntity', 'getBar'));
        $e = new ComplexColumnTypeJsonEntity();
        $this->assertInstanceOf('stdClass', $e->getBar(false));
        $e = new PublicComplexColumnTypeJsonEntity();
        $e->bar = '{"key":"value"}';
        $this->assertInstanceOf('stdClass', $e->getBar(false));
        $this->assertEquals('value', $e->getBar(false)->key);
        $this->assertEquals('value', $e->getBar()['key']);
    }

    /**
     * @return void
     */
    public function testSetter()
    {
        $this->assertTrue(method_exists('ComplexColumnTypeJsonEntity', 'setBar'));
        $e = new PublicComplexColumnTypeJsonEntity();
        $e->setBar([
            'key' => 'value',
        ]);
        $this->assertEquals('{"key":"value"}', $e->bar);
        $e->setBar(null);
        $this->assertNull($e->getBar());
    }

    /**
     * @return void
     */
    public function testIsModified()
    {
        $this->assertTrue(method_exists('ComplexColumnTypeJsonEntity', 'setBar'));
        $e = new PublicComplexColumnTypeJsonEntity();
        $e->setBar([
          'key' => 'value',
        ]);
        $this->assertTrue($e->isModified());

        $e = new PublicComplexColumnTypeJsonEntity();
        $e->setBar([
          'defaultKey' => 'defaultValue',
        ]);
        $this->assertFalse($e->isModified());

        $e->setBar('{"defaultKey":"defaultValue"}');
        $this->assertFalse($e->isModified());

        $e->setBar('{"defaultKey"  :  "defaultValue"}');
        $this->assertFalse($e->isModified());

        $e->setBar((object)[
          'defaultKey' => 'defaultValue',
        ]);
        $this->assertFalse($e->isModified());

        $e->setBar((object)[
          'key' => 'value',
        ]);
        $this->assertTrue($e->isModified());
    }

    /**
     * @return void
     */
    public function testValueIsPersisted()
    {
        $e = new ComplexColumnTypeJsonEntity();
        $e->setBar([
            'key' => 'value',
        ]);
        $e->save();
        ComplexColumnTypeJsonEntityTableMap::clearInstancePool();
        $e = ComplexColumnTypeJsonEntityQuery::create()->findOne();
        $this->assertEquals('value', $e->getBar(false)->key);
        $this->assertEquals('value', $e->getBar()['key']);
    }

    /**
     * @return void
     */
    public function testValueIsCopied()
    {
        $e1 = new ComplexColumnTypeJsonEntity();
        $e1->setBar([
            'key' => 'value',
        ]);
        $e2 = new ComplexColumnTypeJsonEntity();
        $e1->copyInto($e2);
        $this->assertEquals('value', $e2->getBar()['key']);
        $this->assertEquals('value', $e2->getBar(false)->key);
    }

    /**
     * @return void
     */
    public function testCopyPreservesEncodedJsonAndSqlNull(): void
    {
        $source = new PublicComplexColumnTypeJsonEntity();
        foreach (['{"id":9223372036854775809,"amount":0.1234567890123456789}', '"hello"', '{}', 'null', null] as $raw) {
            $source->bar = $raw;
            $target = new PublicComplexColumnTypeJsonEntity();
            $source->copyInto($target);
            $this->assertSame($raw, $target->bar);
            $this->assertTrue($target->isModified());
            $target->resetModified();
            $source->copyInto($target);
            $this->assertFalse($target->isModified());
            $this->assertSame($source->getBar(), $source->copy()->getBar());
        }
    }

    /**
     * @return void
     */
    public function testCopyRejectsAnUnloadedJsonColumn(): void
    {
        $source = new ComplexColumnTypeJsonEntity();
        $source->hydrateProjection([7], ['Id']);
        $this->expectException(PropelException::class);
        $this->expectExceptionMessage('Column "Bar" was not selected');
        $source->copy();
    }

    /**
     * @return void
     */
    public function testNullValues(): void
    {
        $e = new PublicComplexColumnTypeJsonEntity();

        $e->setBar(null);
        $this->assertSame('null', $e->bar, 'PHP null is stored as JSON null, as before');
        $this->assertNull($e->getBar());

        $e->setBar('null');
        $this->assertSame('null', $e->bar);

        $e->bar = null;
        $this->assertNull($e->getBar(), 'SQL NULL reads as null without decoding');
        $this->assertNull($e->getBar(false));
    }

    /**
     * @return array<string, array{mixed, string, mixed}>
     */
    public static function phpValues(): array
    {
        return [
            'array' => [['a' => 1, 'b' => [true, null]], '{"a":1,"b":[true,null]}', ['a' => 1, 'b' => [true, null]]],
            'list' => [[1, 2], '[1,2]', [1, 2]],
            'true' => [true, 'true', true],
            'false' => [false, 'false', false],
            'integer' => [42, '42', 42],
            'float' => [1.5, '1.5', 1.5],
            'string scalar as JSON' => ['"text"', '"text"', 'text'],
            'number as JSON' => ['12.50', '12.50', 12.5],
        ];
    }

    /**
     * @param mixed $value
     * @param string $stored
     * @param mixed $read
     *
     * @return void
     */
    #[DataProvider('phpValues')]
    public function testValuesRoundTrip(mixed $value, string $stored, mixed $read): void
    {
        $e = new PublicComplexColumnTypeJsonEntity();

        $e->setBar($value);

        $this->assertSame($stored, $e->bar);
        $this->assertSame($read, $e->getBar());
    }

    /**
     * @return void
     */
    public function testRawJsonKeepsItsNumbersAndItsStrings(): void
    {
        $e = new PublicComplexColumnTypeJsonEntity();

        $e->setBar('{"id": 9223372036854775809, "rate": 0.12345678901234567890}');
        $this->assertSame('{"id":9223372036854775809,"rate":0.12345678901234567890}', $e->bar);
        $this->assertSame('9223372036854775809', $e->getBar()['id'], 'an integer past PHP_INT_MAX reads as a string');

        $e->setBar("{ \"a\" : \"x  y\" ,\n \"b\": \"q\\\"  r\", \"c\": [\"\\\\ \", \"\\u00e9 \\/\"]\t}");
        $this->assertSame('{"a":"x  y","b":"q\\"  r","c":["\\\\ ","\\u00e9 \\/"]}', $e->bar);
        $this->assertSame(['a' => 'x  y', 'b' => 'q"  r', 'c' => ['\\ ', 'é /']], $e->getBar());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidValues(): array
    {
        $recursive = new stdClass();
        $recursive->self = $recursive;

        return [
            'malformed JSON' => ['{bad'],
            'text that is not JSON' => ['hello'],
            'empty string' => [''],
            'invalid UTF-8 in raw JSON' => ["\"\xB1\x31\""],
            'invalid UTF-8 in a PHP string' => [['a' => "\xB1\x31"]],
            'infinity' => [[INF]],
            'recursive object' => [$recursive],
            'nesting past 512 levels' => [str_repeat('[', 600) . str_repeat(']', 600)],
        ];
    }

    /**
     * @param mixed $value
     *
     * @return void
     */
    #[DataProvider('invalidValues')]
    public function testInvalidValuesThrowAndChangeNothing(mixed $value): void
    {
        $e = new PublicComplexColumnTypeJsonEntity();
        $e->setBar(['kept' => true]);
        $e->resetModified();

        try {
            $e->setBar($value);
            $this->fail('setBar() accepts no value it cannot store as JSON.');
        } catch (JsonException) {
        }

        $this->assertSame('{"kept":true}', $e->bar);
        $this->assertFalse($e->isModified());
    }

    /**
     * @return void
     */
    public function testMalformedStoredJsonThrowsOnRead(): void
    {
        $e = new PublicComplexColumnTypeJsonEntity();
        $e->bar = '{bad';

        $this->expectException(JsonException::class);

        $e->getBar();
    }
}
