<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Tests\Benchmark;

use ArrayAccess;
use Closure;
use Countable;
use Propel\Generator\Util\QuickBuilder;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Propel;
use Propel\Tests\Benchmark\Map\BenchChildTableMap;
use Propel\Tests\Benchmark\Map\BenchParentTableMap;
use Propel\Tests\Benchmark\Map\BenchWideTableMap;
use RuntimeException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$columns = '';
for ($i = 1; $i <= 99; ++$i) {
    $columns .= '<column name="field' . $i . '" type="VARCHAR"/>';
}
$builder = new QuickBuilder();
$builder->setSchema(<<<XML
<database name="bench" namespace="Propel\\Tests\\Benchmark">
    <table name="bench_parent">
        <column name="id" type="INTEGER" primaryKey="true"/>
    </table>
    <table name="bench_child">
        <column name="id" type="INTEGER" primaryKey="true"/>
        <column name="parent_id" type="INTEGER"/>
        <foreign-key foreignTable="bench_parent">
            <reference local="parent_id" foreign="id"/>
        </foreign-key>
    </table>
    <table name="bench_wide">
        <column name="id" type="INTEGER" primaryKey="true"/>
        $columns
    </table>
</database>
XML);
$con = $builder->build(classTargets: ['tablemap', 'object', 'query', 'querystub']);

require __DIR__ . '/benchmark/BenchParent.php';
require __DIR__ . '/benchmark/BenchChild.php';
require __DIR__ . '/benchmark/BenchWide.php';

function measure(ConnectionWrapper $con, string $name, int $size, Closure $run, Closure $verify): int
{
    $samples = [];
    $peak = 0;
    for ($i = 0; $i <= 5; ++$i) {
        BenchParentTableMap::clearInstancePool();
        BenchChildTableMap::clearInstancePool();
        BenchWideTableMap::clearInstancePool();
        gc_collect_cycles();
        BenchChild::$hashes = 0;
        $con->useDebug($i === 0);
        $before = $con->getQueryCount();
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $start = hrtime(true);
        $result = $run();
        $elapsed = hrtime(true) - $start;
        $hashes = BenchChild::$hashes;
        if ($i > 0) {
            $samples[] = $elapsed;
            $peak = max($peak, memory_get_peak_usage() - $memory);
        }
        if (!$verify($result)) {
            throw new RuntimeException("Invalid result for $name");
        }
        if ($i === 0) {
            $queries = $con->getQueryCount() - $before;
            if ($queries !== ($name === 'disjoint-diff' ? 0 : 1)) {
                throw new RuntimeException("Unexpected query count for $name");
            }
        }
        unset($result);
    }
    sort($samples);
    printf("%-16s %5d %9.3f %9d %10d %5d\n", $name, $size, $samples[2] / 1e6, $peak, $hashes, $queries);

    return $hashes;
}

echo "case              rows median_ms peak_bytes   hashes   SQL\n";
$con->exec('INSERT INTO bench_parent VALUES (1)');
$con->exec('WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<2000) INSERT INTO bench_child SELECT i,1 FROM n');
foreach ([false, true] as $pool) {
    $pool ? Propel::enableInstancePooling() : Propel::disableInstancePooling();
    $work = [];
    foreach ([250, 500, 1000, 2000] as $size) {
        $query = BenchParentQuery::create()->joinWith('BenchParent.BenchChild')->where('BenchChild.Id <= ?', $size);
        $work[$size] = measure(
            $con,
            $pool ? 'joined-pool' : 'joined',
            $size,
            fn () => $query->find($con),
            fn (ObjectCollection $rows): bool => count($rows) === 1 && count($rows[0]->getBenchChildren()) === $size,
        );
    }
    if (in_array('--check', $argv, true) && $work[1000] > 2.5 * $work[500]) {
        throw new RuntimeException('Joined relationship work grew faster than expected.');
    }
}

Propel::disableInstancePooling();
$left = new ObjectCollection();
$right = new ObjectCollection();
foreach (range(1, 2000) as $id) {
    $left[] = (new BenchChild())->setId($id);
    $right[] = (new BenchChild())->setId($id + 2000);
}
measure($con, 'disjoint-diff', 2000, fn () => $left->diff($right), fn (ObjectCollection $rows): bool => count($rows) === 2000);

$values = str_repeat(", 'sample'", 99);
$con->exec("INSERT INTO bench_wide SELECT id$values FROM bench_child");
$selected = ['Field99', 'Id', 'Field1', 'Field20'];
foreach (['full', 'project', 'select'] as $mode) {
    $query = BenchWideQuery::create();
    if ($mode !== 'full') {
        $query->$mode($selected);
    }
    measure($con, $mode, 2000, fn () => $query->find($con), fn (Countable&ArrayAccess $rows): bool => count($rows) === 2000
        && ($mode === 'select' ? $rows[0]['Field99'] : $rows[0]->getField99()) === 'sample');
}
