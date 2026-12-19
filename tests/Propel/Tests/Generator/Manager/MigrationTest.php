<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Generator\Manager;

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Generator\Exception\LogicException;
use Propel\Generator\Manager\Migration;
use Propel\Generator\Manager\MigrationManager;
use Propel\Tests\TestCase;
use stdClass;

class MigrationTest extends TestCase
{
    /**
     * @return void
     */
    public function testHooksAndSqlComeFromTheMigrationClass(): void
    {
        $class = new class {
            public string $comment = 'add the score column';

            /** @var list<string> */
            public array $calls = [];

            public function preUp(MigrationManager $manager)
            {
                $this->calls[] = 'preUp';
            }

            public function postUp(MigrationManager $manager): void
            {
                $this->calls[] = 'postUp';
            }

            public function preDown(MigrationManager $manager): bool
            {
                $this->calls[] = 'preDown';

                return false;
            }

            public function postDown(MigrationManager $manager): void
            {
                $this->calls[] = 'postDown';
            }

            public function getUpSQL(): array
            {
                return ['bookstore' => 'ALTER TABLE book ADD score INT;'];
            }

            public function getDownSQL(): array
            {
                return ['bookstore' => 'ALTER TABLE book DROP score;'];
            }
        };
        $migration = new Migration($class);
        $manager = new MigrationManager();

        $this->assertSame('add the score column', $migration->getComment());
        $this->assertTrue($migration->preUp($manager), 'a preUp() that returns nothing lets the migration run');
        $migration->postUp($manager);
        $this->assertFalse($migration->preDown($manager), 'a preDown() that returns false stops the rollback');
        $migration->postDown($manager);
        $this->assertSame(['preUp', 'postUp', 'preDown', 'postDown'], $class->calls);
        $this->assertSame(['bookstore' => 'ALTER TABLE book ADD score INT;'], $migration->getUpSQL());
        $this->assertSame(['bookstore' => 'ALTER TABLE book DROP score;'], $migration->getDownSQL());
    }

    /**
     * @return void
     */
    public function testCommentIsNullWhenMissingOrEmpty(): void
    {
        $this->assertNull((new Migration(new stdClass()))->getComment());
        $this->assertNull((new Migration(new class {
            public string $comment = '';
        }))->getComment());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hookNames(): array
    {
        return [
            'preUp' => ['preUp'],
            'postUp' => ['postUp'],
            'preDown' => ['preDown'],
            'postDown' => ['postDown'],
            'getUpSQL' => ['getUpSQL'],
            'getDownSQL' => ['getDownSQL'],
        ];
    }

    /**
     * @param string $method
     *
     * @return void
     */
    #[DataProvider('hookNames')]
    public function testMissingMethodThrows(string $method): void
    {
        $migration = new Migration(new stdClass());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("has no $method() method");

        match ($method) {
            'getUpSQL' => $migration->getUpSQL(),
            'getDownSQL' => $migration->getDownSQL(),
            default => $migration->$method(new MigrationManager()),
        };
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidSql(): array
    {
        return [
            'a string' => ['ALTER TABLE book ADD score INT;'],
            'a list' => [['ALTER TABLE book ADD score INT;']],
            'a non-string statement' => [['bookstore' => null]],
        ];
    }

    /**
     * @param mixed $sql
     *
     * @return void
     */
    #[DataProvider('invalidSql')]
    public function testSqlThatIsNotStringsByDatasourceThrows(mixed $sql): void
    {
        $migration = new Migration(new class ($sql) {
            public function __construct(private mixed $sql)
            {
            }

            public function getUpSQL(): mixed
            {
                return $this->sql;
            }
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('getUpSQL() must return an array of SQL strings by datasource name');

        $migration->getUpSQL();
    }
}
