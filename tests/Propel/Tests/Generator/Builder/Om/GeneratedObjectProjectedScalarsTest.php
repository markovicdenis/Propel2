<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Tests\Generator\Builder\Om;

use PHPUnit\Framework\TestCase;
use Propel\Generator\Util\QuickBuilder;

use function preg_match;
use function preg_match_all;

class GeneratedObjectProjectedScalarsTest extends TestCase
{
    /**
     * @return void
     */
    public function testKeysTypeBoundsThePositionsTheMatchCovers(): void
    {
        $builder = new QuickBuilder();
        $builder->setSchema(<<<'XML'
<database name="projected_scalars_test">
    <table name="projected_scalars_item">
        <column name="id" type="INTEGER" primaryKey="true" autoIncrement="true"/>
        <column name="name" type="VARCHAR" size="40"/>
        <column name="active" type="BOOLEAN"/>
        <column name="rank" type="INTEGER"/>
    </table>
</database>
XML);
        $classes = $builder->getClasses();

        // A plain int key type left the match without a default arm open to every int, which PHPStan reports as match.unhandled in projects that analyse their models.
        $this->assertSame(1, preg_match('/@param array<int<0, (\d+)>, int> \$keys\s+\*\/\s+protected function hydrateProjectedScalars\(array \$row, array \$keys\): void\s+\{(.*?)\n    \}/s', $classes, $method));
        $this->assertSame('3', $method[1]);
        $this->assertSame(4, preg_match_all('/^\s+(\d+) => \$this->/m', $method[2], $arms));
        $this->assertSame(['0', '1', '2', '3'], $arms[1]);
    }
}
