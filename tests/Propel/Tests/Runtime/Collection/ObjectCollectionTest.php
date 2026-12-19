<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Tests\Runtime\Collection;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Collection\ObjectCombinationCollection;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Exception\BadMethodCallException;
use Propel\Runtime\Exception\RuntimeException;
use Propel\Runtime\Formatter\ObjectFormatter;
use Propel\Runtime\Propel;
use Propel\Tests\Bookstore\Author;
use Propel\Tests\Bookstore\AuthorQuery;
use Propel\Tests\Bookstore\Book;
use Propel\Tests\Bookstore\Country;
use Propel\Tests\Bookstore\Map\AuthorTableMap;
use Propel\Tests\Bookstore\Map\BookTableMap;
use Propel\Tests\Helpers\Bookstore\BookstoreTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AfterClass;

use function count;

/**
 * Test class for ObjectCollection.
 *
 * @author Francois Zaninotto
 */
#[Group('database')]
class ObjectCollectionTest extends BookstoreTestBase
{
    /**
     * @return void
     */
    public function testContains()
    {
        $col = new ObjectCollection();
        $book1 = new Book();
        $book1->setTitle('Foo');
        $book2 = new Book();
        $book2->setTitle('Bar');
        $col = new ObjectCollection();
        $this->assertFalse($col->contains($book1));
        $this->assertFalse($col->contains($book2));
        $col[] = $book1;
        $this->assertTrue($col->contains($book1));
        $this->assertFalse($col->contains($book2));
    }

    /**
     * @return void
     */
    public function testSaveOnReadOnlyEntityThrowsException()
    {
        $this->expectException(BadMethodCallException::class);

        $col = new ObjectCollection();
        $col->setModel('Propel\Tests\Bookstore\Country');
        $cv = new Country();
        $col[] = $cv;
        $col->save();
    }

    /**
     * @return void
     */
    public function testDeleteOnReadOnlyEntityThrowsException()
    {
        $this->expectException(BadMethodCallException::class);

        $col = new ObjectCollection();
        $col->setModel('Propel\Tests\Bookstore\Country');
        $cv = new Country();
        $cv->setNew(false);
        $col[] = $cv;
        $col->delete();
    }

    /**
     * @return void
     */
    public function testGetPrimaryKeys()
    {
        $books = new ObjectCollection();
        $books->setModel('Propel\Tests\Bookstore\Book');
        for ($i = 0; $i < 4; $i++) {
            $book = new Book();
            $book->setTitle('Title' . $i);
            $book->setISBN($i);
            $book->save($this->con);

            $books[] = $book;
        }

        $pks = $books->getPrimaryKeys();
        $this->assertEquals(4, count($pks));

        $keys = [
            'Book_0',
            'Book_1',
            'Book_2',
            'Book_3',
        ];
        $this->assertEquals($keys, array_keys($pks));

        $pks = $books->getPrimaryKeys(false);
        $keys = [0, 1, 2, 3];
        $this->assertEquals($keys, array_keys($pks));

        foreach ($pks as $key => $value) {
            $this->assertEquals($books[$key]->getPrimaryKey(), $value);
        }
    }

    /**
     * @return void
     */
    public function testToArrayDeep()
    {
        $author = new Author();
        $author->setId(5678);
        $author->setFirstName('George');
        $author->setLastName('Byron');
        $book = new Book();
        $book->setId(9012);
        $book->setTitle('Don Juan');
        $book->setISBN('0140422161');
        $book->setPrice(12.99);
        $book->setAuthor($author);

        $coll = new ObjectCollection();
        $coll->setModel('Propel\Tests\Bookstore\Book');
        $coll[] = $book;
        $expected = [[
            'Id' => 9012,
            'Title' => 'Don Juan',
            'ISBN' => '0140422161',
            'Price' => 12.99,
            'PublisherId' => null,
            'AuthorId' => 5678,
            'Author' => [
                'Id' => 5678,
                'FirstName' => 'George',
                'LastName' => 'Byron',
                'Email' => null,
                'Age' => null,
                'Books' => [
                    0 => ['*RECURSION*'],
                ],
            ],
        ]];
        $this->assertEquals($expected, $coll->toArray());
    }

    /**
     * @return void
     */
    public function testPopulateRelationOneToManyWithEmptyCollection()
    {
        $author = new Author();
        $author->setFirstName('Chuck');
        $author->setLastName('Norris');
        $author->save($this->con);
        AuthorTableMap::clearInstancePool();
        BookTableMap::clearInstancePool();
        $coll = new ObjectCollection();
        $coll->setFormatter(new ObjectFormatter(new ModelCriteria(null, '\Propel\Tests\Bookstore\Author')));
        $coll[] = $author;
        $books = $coll->populateRelation('Book', null, $this->con);
        $this->assertEquals(0, $books->count());
        $count = $this->con->getQueryCount();
        $this->assertEquals(0, $author->countBooks());
        $this->assertEquals($count, $this->con->getQueryCount());
    }

    /**
     * @return void
     */
    public function testPopulateRelationWhenInstancePoolingIsDisabled()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Propel\Runtime\Collection\ObjectCollection::populateRelation needs instance pooling to be enabled prior to populating the collection');

        $coll = new ObjectCollection();

        Propel::disableInstancePooling();
        $coll->populateRelation('Book');
    }

    /**
     * @return void
     */
    public function testPopulateRelationResetsPartialFlag()
    {
        Propel::enableInstancePooling();
        $partialAccessor = new class () extends Author {
            public static function getIsPartial(Author $a)
            {
                return $a->collBooksPartial;
            }
        };
        $authors = AuthorQuery::create()->limit(1)->find($this->con);

        $author = $authors[0];
        $author->resetPartialBooks(true);
        $isPartial = $partialAccessor::getIsPartial($author);
        $this->assertTrue($isPartial);

        $authors->populateRelation('Book', null, $this->con);
        $isPartial = $partialAccessor::getIsPartial($author);
        $this->assertFalse($isPartial, 'Populating a relation should reset it');
    }

    /**
     * @return void
     */
    public function testContainsWithClassicBehavior()
    {
        $col = new ObjectCollection();
        $b1 = new Book();
        $b1->setTitle('Bar');
        $b2 = new Book();
        $b2->setTitle('Foo');

        $this->assertFalse($col->contains($b1), 'contains() returns false on an empty collection');

        $col = new ObjectCollection([$b1]);

        $this->assertTrue($col->contains($b1), 'contains() returns true when the key exists');
        $this->assertFalse($col->contains($b2), 'contains() returns false when the key does not exist');
    }

    /**
     * @return void
     */
    public function testSearchWithClassicBehavior()
    {
        $col = new ObjectCollection();
        $b1 = new Book();
        $b1->setTitle('Bar');
        $b2 = new Book();
        $b2->setTitle('Foo');

        $this->assertFalse($col->search($b1), 'search() returns false on an empty collection');

        $col = new ObjectCollection([$b1]);
        $this->assertEquals(0, $col->search($b1), 'search() returns the key when the element exists');
        $this->assertFalse($col->search($b2), 'search() returns false when the element does not exist');
    }

    /**
     * @return void
     */
    public function testContainsMatchesSimilarObjects()
    {
        $col = new ObjectCollection();
        $b1 = new Book();
        $b1->setTitle('Bar');
        $b1->setISBN('012345');
        $b1->save();

        $b2 = clone $b1;

        $this->assertFalse($col->contains($b1), 'contains() returns false on an empty collection');

        $col = new ObjectCollection([$b1]);

        $this->assertTrue($col->contains($b1));
        $this->assertTrue($col->contains($b2));
    }

    /**
     * @return void
     */
    public function testSearchMatchesSimilarObjects()
    {
        $col = new ObjectCollection();
        $b1 = new Book();
        $b1->setTitle('Bar');
        $b1->setISBN('012345');
        $b1->save();

        $b2 = clone $b1;

        $this->assertFalse($col->search($b1), 'search() returns false on an empty collection');

        $col = new ObjectCollection([$b1]);
        $this->assertTrue(0 === $col->search($b1));
        $this->assertTrue(0 === $col->search($b2));
    }

    /**
     * @return void
     */
    public function testContainsMatchesNotSimilarNewObjects()
    {
        $col = new ObjectCollection();
        $b1 = new Book();
        $b1->setTitle('Bar');
        $b1->setISBN('012345');
        $b2 = clone $b1;

        $this->assertFalse($col->contains($b1), 'contains() returns false on an empty collection');

        $col = new ObjectCollection([$b1]);

        $this->assertTrue($col->contains($b1));
        $this->assertFalse($col->contains($b2));
    }

    /**
     * @return void
     */
    public function testSearchMatchesNotSimilarNewObjects()
    {
        $col = new ObjectCollection();
        $b1 = new Book();
        $b1->setTitle('Bar');
        $b1->setISBN('012345');
        $b2 = clone $b1;

        $this->assertFalse($col->search($b1), 'search() returns false on an empty collection');

        $col = new ObjectCollection([$b1]);
        $this->assertTrue(0 === $col->search($b1));
        $this->assertFalse(0 === $col->search($b2));
    }

    /**
     * @return void
     */
    public function testContainsInstanceAndContainsSameRecord()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');
        $book1->save();

        $book2 = clone $book1;

        $col = new ObjectCollection([$book1]);

        $this->assertTrue($col->containsInstance($book1));
        $this->assertFalse($col->containsInstance($book2));
        $this->assertTrue($col->containsSameRecord($book1));
        $this->assertTrue($col->containsSameRecord($book2));
    }

    /**
     * @return void
     */
    public function testIndexOfInstanceAndIndexOfSameRecord()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');
        $book1->save();

        $book2 = clone $book1;

        $col = new ObjectCollection([$book1]);

        $this->assertSame(0, $col->indexOfInstance($book1));
        $this->assertNull($col->indexOfInstance($book2));
        $this->assertSame(0, $col->indexOfSameRecord($book1));
        $this->assertSame(0, $col->indexOfSameRecord($book2));
    }

    /**
     * @return void
     */
    public function testContainsSameRecordRepairsMutableRecordIdentityImplicitly()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');

        $col = new ObjectCollection([$book1]);

        $book1->save();
        $book2 = clone $book1;

        $this->assertTrue($col->containsSameRecord($book2));
        $this->assertSame(0, $col->indexOfSameRecord($book2));
    }

    /**
     * @return void
     */
    public function testIndexOfSameRecordIndexedDoesNotRepairMutableRecordIdentityImplicitly()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');

        $col = new ObjectCollection([$book1]);

        $book1->save();
        $book2 = clone $book1;

        $this->assertFalse($col->containsSameRecordIndexed($book2));
        $this->assertNull($col->indexOfSameRecordIndexed($book2));
    }

    /**
     * @return void
     */
    public function testContainsSameRecordDoesNotRebuildOnCleanNegativeMiss()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');
        $book1->save();

        $otherBook = new Book();
        $otherBook->setTitle('Foo');
        $otherBook->setISBN('678901');
        $otherBook->save();

        $col = new class ([$book1]) extends ObjectCollection {
            public int $rebuildCount = 0;

            protected function rebuildIndex(): void
            {
                $this->rebuildCount++;

                parent::rebuildIndex();
            }
        };
        $col->rebuildCount = 0;

        $this->assertFalse($col->containsSameRecord($otherBook));
        $this->assertNull($col->indexOfSameRecord($otherBook));
        $this->assertSame(0, $col->rebuildCount);
    }

    /**
     * @return void
     */
    public function testMarkRecordIndexDirtyRepairsSameRecordLookups()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');

        $col = new ObjectCollection([$book1]);

        $book1->save();
        $book2 = clone $book1;

        $col->markRecordIndexDirty();

        $this->assertTrue($col->containsSameRecord($book2));
        $this->assertSame(0, $col->indexOfSameRecord($book2));
    }

    /**
     * @return void
     */
    public function testRepairRecordIndexRestoresStrictSameRecordLookups()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');

        $col = new ObjectCollection([$book1]);

        $book1->save();
        $book2 = clone $book1;

        $this->assertNull($col->indexOfSameRecordIndexed($book2));

        $col->repairRecordIndex();

        $this->assertTrue($col->containsSameRecordIndexed($book2));
        $this->assertSame(0, $col->indexOfSameRecordIndexed($book2));
    }

    /**
     * @return void
     */
    public function testSaveRepairsRecordIndex()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');

        $col = new ObjectCollection([$book1]);
        $col->setModel('Propel\Tests\Bookstore\Book');

        $col->save($this->con);
        $book2 = clone $book1;

        $this->assertTrue($col->containsSameRecord($book2));
        $this->assertTrue($col->containsSameRecordIndexed($book2));
        $this->assertSame(0, $col->indexOfSameRecordIndexed($book2));
    }

    /**
     * @return void
     */
    public function testRemoveObjectFastSwapsLastElementIntoRemovedSlot()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');

        $book2 = new Book();
        $book2->setTitle('Foo');
        $book2->setISBN('678901');

        $book3 = new Book();
        $book3->setTitle('Baz');
        $book3->setISBN('246810');

        $col = new ObjectCollection([$book1, $book2, $book3]);

        $this->assertTrue($col->removeObjectFast($book1));
        $this->assertCount(2, $col);
        $this->assertSame($book3, $col[0]);
        $this->assertSame($book2, $col[1]);
        $this->assertFalse($col->containsInstance($book1));
        $this->assertSame(0, $col->indexOfInstance($book3));
        $this->assertSame(1, $col->indexOfInstance($book2));
    }

    /**
     * @return void
     */
    public function testRemoveObjectsPreservesRelativeOrder()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');

        $book2 = new Book();
        $book2->setTitle('Foo');
        $book2->setISBN('678901');
        $book2->save();
        $book2Clone = clone $book2;

        $book3 = new Book();
        $book3->setTitle('Baz');
        $book3->setISBN('246810');

        $book4 = new Book();
        $book4->setTitle('Qux');
        $book4->setISBN('135791');

        $col = new ObjectCollection([$book1, $book2, $book3, $book4]);

        $this->assertSame(2, $col->removeObjects([$book2Clone, $book4]));
        $this->assertCount(2, $col);
        $this->assertSame($book1, $col[0]);
        $this->assertSame($book3, $col[1]);
        $this->assertSame(0, $col->indexOfInstance($book1));
        $this->assertSame(1, $col->indexOfInstance($book3));
        $this->assertNull($col->indexOfInstance($book2));
        $this->assertNull($col->indexOfInstance($book4));
    }

    /**
     * @return void
     */
    public function testCombinationCollectionContainsInstanceMatchesEntireTuple()
    {
        $book1 = new Book();
        $book1->setTitle('Bar');
        $book1->setISBN('012345');
        $author1 = new Author();
        $author1->setFirstName('George');
        $author1->setLastName('Byron');

        $book2 = new Book();
        $book2->setTitle('Foo');
        $book2->setISBN('678901');
        $author2 = new Author();
        $author2->setFirstName('Ada');
        $author2->setLastName('Lovelace');

        $col = new ObjectCombinationCollection();
        $col->push($book1, $author1);

        $this->assertTrue($col->containsInstance($book1, $author1));
        $this->assertFalse($col->containsInstance($book1, $author2));
        $this->assertFalse($col->containsInstance($book2, $author1));
    }

    /**
     * @return void
     */
    public function testObjectCollectionOfObjectCollections()
    {
        $col1 = new ObjectCollection();
        $b1 = new Book();
        $b1->setTitle('Bar');
        $b1->setISBN('012345');
        $col2 = clone $b1;

        $col = new ObjectCollection([$col1]);

        $this->assertTrue($col->contains($col1));
        $this->assertFalse($col->contains($col2));
    }

    /**
     * @return void
     */
    #[AfterClass]
    public static function enableInstancePooling()
    {
        Propel::enableInstancePooling(); //Enable it for the other tests
    }
}
