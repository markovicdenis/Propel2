<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Propel\Tests\Generator\Builder\Om;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Propel\Generator\Platform\PgsqlPlatform;
use Propel\Generator\Util\QuickBuilder;
use Propel\Runtime\Adapter\Pdo\PgsqlAdapter;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use ZonedOffer;

/**
 * A PostgreSQL `timestamptz` column keeps the moment of a date, whatever zone the date comes with. The generated code runs against SQLite, which stores the text it is sent: what PostgreSQL would read.
 */
class GeneratedTimestampWithTimeZoneTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        if (!class_exists(ZonedOffer::class)) {
            $builder = new QuickBuilder();
            $builder->setPlatform(new PgsqlPlatform());
            $builder->setSchema(<<<'XML'
<database name="zoned_offers" defaultIdMethod="native">
    <table name="zoned_offer" allowPkInsert="true">
        <column name="id" type="INTEGER" primaryKey="true" autoIncrement="true"/>
        <column name="starts_at" type="TIMESTAMP" sqlType="timestamptz"/>
        <column name="noted_at" type="TIMESTAMP"/>
    </table>
</database>
XML);
            $builder->buildClasses();
        }
        Propel::getStandardServiceContainer()->setAdapter('zoned_offers', new PgsqlAdapter());
    }

    /**
     * @return iterable<string, array{DateTimeInterface|string}>
     */
    public static function noonInBerlin(): iterable
    {
        yield 'a date' => [new DateTime('2027-07-01 12:00:00.250000 Europe/Berlin')];
        yield 'a date that cannot change' => [new DateTimeImmutable('2027-07-01T12:00:00.250000+02:00')];
        yield 'text' => ['2027-07-01T12:00:00.250000+02:00'];
    }

    /**
     * @param \DateTimeInterface|string $noon
     *
     * @return void
     */
    #[DataProvider('noonInBerlin')]
    public function testAnInsertStoresTheMoment(DateTimeInterface|string $noon): void
    {
        $offer = new ZonedOffer();
        $offer->setStartsAt($noon);

        self::assertInstanceOf(DateTime::class, $offer->getStartsAt());
        self::assertSame('2027-07-01 10:00:00.250000', $offer->toArray()['StartsAt'], 'the clock time of PHP\'s zone');
        self::assertSame('2027-07-01 10:00:00.250000 +0000', $this->stored($offer)['starts_at']);
    }

    /**
     * @return void
     */
    public function testTheSameClockTimeInAnotherZoneIsAChange(): void
    {
        $offer = new ZonedOffer();
        $offer->setStartsAt('2027-07-01 12:00:00+00:00');
        $connection = $this->connection();
        $offer->save($connection);

        $offer->setStartsAt(new DateTime('2027-07-01 14:00:00 Europe/Berlin'));
        self::assertFalse($offer->isModified(), 'the same moment');

        $offer->setStartsAt(new DateTime('2027-07-01 12:00:00 Europe/Berlin'));
        self::assertTrue($offer->isModified());
        $offer->save($connection);
        self::assertSame('2027-07-01 10:00:00.000000 +0000', $this->row($connection)['starts_at']);

        $offer->setStartsAt(null);
        $offer->save($connection);
        self::assertNull($this->row($connection)['starts_at']);
    }

    /**
     * @return void
     */
    public function testTheDateOfTheCallerStaysAsItIs(): void
    {
        $noon = new DateTime('2027-07-01 12:00:00 Europe/Berlin');
        (new ZonedOffer())->setStartsAt($noon);

        self::assertSame('2027-07-01T12:00:00+02:00', $noon->format(DateTimeInterface::ATOM));
    }

    /**
     * A plain `timestamp` has no zone: it keeps the clock time it is given, as before.
     *
     * @return void
     */
    public function testAColumnWithoutAZoneKeepsTheClockTime(): void
    {
        $offer = new ZonedOffer();
        $offer->setNotedAt(new DateTime('2027-07-01 12:00:00 Europe/Berlin'));

        self::assertSame('2027-07-01 12:00:00.000000', $this->stored($offer)['noted_at']);
    }

    /**
     * @return void
     */
    public function testARowIsFoundByTheMomentInItsKey(): void
    {
        $builder = new QuickBuilder();
        $builder->setPlatform(new PgsqlPlatform());
        $builder->setSchema('<database name="zoned_keys"><table name="zoned_key"><column name="received_at" type="TIMESTAMP" sqlType="timestamp(3) with time zone" primaryKey="true" required="true"/><column name="local_at" type="TIMESTAMP" primaryKey="true" required="true"/></table></database>');
        $classes = $builder->getClasses();

        self::assertStringContainsString("\$key[0]->format('Y-m-d H:i:s.u O')", $classes);
        self::assertStringContainsString("\$key[1]->format('Y-m-d H:i:s.u')", $classes);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(ZonedOffer $offer): array
    {
        $connection = $this->connection();
        $offer->save($connection);

        return $this->row($connection);
    }

    private function connection(): ConnectionWrapper
    {
        $connection = new ConnectionWrapper(new PdoConnection('sqlite::memory:'));
        $connection->exec('CREATE TABLE zoned_offer (id INTEGER PRIMARY KEY, starts_at TEXT, noted_at TEXT)');

        return $connection;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ConnectionWrapper $connection): array
    {
        $statement = $connection->query('SELECT starts_at, noted_at FROM zoned_offer');
        self::assertNotFalse($statement);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }
}
