<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\Tests\Functional;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Nucleos\Doctrine\EventListener\ORM\ConfirmableListener;
use Nucleos\Doctrine\EventListener\ORM\DeletableListener;
use Nucleos\Doctrine\EventListener\ORM\LifecycleDateListener;
use Nucleos\Doctrine\EventListener\ORM\SortableListener;
use Nucleos\Doctrine\EventListener\ORM\TablePrefixEventListener;
use Nucleos\Doctrine\EventListener\ORM\UniqueActiveListener;
use Nucleos\Doctrine\Tests\Fixtures\Entity\ActiveItem;
use Nucleos\Doctrine\Tests\Fixtures\Entity\GroupedActiveItem;
use Nucleos\Doctrine\Tests\Fixtures\Entity\GroupedSortableItem;
use Nucleos\Doctrine\Tests\Fixtures\Entity\LinkedItem;
use Nucleos\Doctrine\Tests\Fixtures\Entity\SortableItem;
use Nucleos\Doctrine\Tests\Fixtures\Entity\TimestampedItem;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Boots the real kernel, so the listeners are wired through the
 * doctrine.event_listener tags and not through getSubscribedEvents().
 */
final class ListenerFunctionalTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        $em = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $this->em = $em;

        $tool    = new SchemaTool($em);
        $classes = $em->getMetadataFactory()->getAllMetadata();

        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    protected function tearDown(): void
    {
        (new SchemaTool($this->em))->dropSchema($this->em->getMetadataFactory()->getAllMetadata());

        parent::tearDown();
    }

    /**
     * @param class-string $listener
     * @param list<string> $events
     */
    #[DataProvider('provideListenerIsRegisteredForEventsCases')]
    public function testListenerIsRegisteredForEvents(string $listener, array $events): void
    {
        $eventManager = $this->em->getEventManager();

        foreach ($events as $event) {
            $found = false;
            foreach ($eventManager->getListeners($event) as $registered) {
                $found = $found || $registered instanceof $listener;
            }

            self::assertTrue($found, \sprintf('%s is not registered for "%s"', $listener, $event));
        }
    }

    /**
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function provideListenerIsRegisteredForEventsCases(): iterable
    {
        yield 'confirmable' => [ConfirmableListener::class, [Events::loadClassMetadata]];

        yield 'deletable' => [DeletableListener::class, [Events::loadClassMetadata]];

        yield 'lifecycle' => [LifecycleDateListener::class, [Events::prePersist, Events::preUpdate, Events::loadClassMetadata]];

        yield 'sortable' => [SortableListener::class, [Events::prePersist, Events::preUpdate, Events::preRemove, Events::loadClassMetadata]];

        yield 'unique active' => [UniqueActiveListener::class, [Events::prePersist, Events::preUpdate, Events::loadClassMetadata]];

        yield 'table prefix' => [TablePrefixEventListener::class, [Events::loadClassMetadata]];
    }

    public function testTablePrefixIsApplied(): void
    {
        self::assertSame('acme_timestamped_item', $this->em->getClassMetadata(TimestampedItem::class)->getTableName());
    }

    public function testTablePrefixIsAppliedToManyToManyJoinTable(): void
    {
        $mapping = $this->em->getClassMetadata(LinkedItem::class)->getAssociationMapping('links');

        self::assertSame('acme_linked_item_link', $mapping['joinTable']['name']);

        $first  = new LinkedItem();
        $second = new LinkedItem();
        $first->addLink($second);

        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();
        $this->em->clear();

        $loaded = $this->em->find(LinkedItem::class, $first->getId());

        self::assertInstanceOf(LinkedItem::class, $loaded);
        self::assertCount(1, $loaded->getLinks());
        self::assertSame(1, $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM acme_linked_item_link'));
    }

    public function testSortableAssignsDistinctPositionsWithinOneFlush(): void
    {
        $items = [new SortableItem(), new SortableItem(), new SortableItem()];

        foreach ($items as $item) {
            $this->em->persist($item);
        }

        $this->em->flush();

        $more = [new SortableItem(), new SortableItem()];

        foreach ($more as $item) {
            $this->em->persist($item);
        }

        $this->em->flush();

        self::assertSame([0, 1, 2, 3, 4], array_map(static fn (SortableItem $i): ?int => $i->getPosition(), [...$items, ...$more]));
    }

    public function testSortableAssignsPositionsPerGroupWithinOneFlush(): void
    {
        $items = [
            new GroupedSortableItem('a'),
            new GroupedSortableItem('b'),
            new GroupedSortableItem('a'),
            new GroupedSortableItem(),
            new GroupedSortableItem('a'),
        ];

        foreach ($items as $item) {
            $this->em->persist($item);
        }

        $this->em->flush();

        self::assertSame([0, 0, 1, 0, 2], array_map(static fn (GroupedSortableItem $i): ?int => $i->getPosition(), $items));
    }

    public function testSortableContinuesAfterExplicitPositionWithinOneFlush(): void
    {
        $explicit = new SortableItem();
        $explicit->setPosition(5);
        $next = new SortableItem();

        $this->em->persist($explicit);
        $this->em->persist($next);
        $this->em->flush();

        self::assertSame(6, $next->getPosition());
    }

    public function testLifecycleFieldsAreMappedAndSet(): void
    {
        $item = new TimestampedItem();

        $this->em->persist($item);
        $this->em->flush();
        $this->em->clear();

        $loaded = $this->em->find(TimestampedItem::class, $item->getId());

        self::assertInstanceOf(TimestampedItem::class, $loaded);
        self::assertInstanceOf(DateTimeImmutable::class, $loaded->getCreatedAt());
        self::assertInstanceOf(DateTimeImmutable::class, $loaded->getUpdatedAt());
        self::assertFalse($loaded->isConfirmed());
        self::assertFalse($loaded->isDeleted());
    }

    public function testConfirmedAndDeletedAreMapped(): void
    {
        $item = new TimestampedItem();
        $item->setConfirmed(true);
        $item->setDeleted(true);

        $this->em->persist($item);
        $this->em->flush();
        $this->em->clear();

        $loaded = $this->em->find(TimestampedItem::class, $item->getId());

        self::assertInstanceOf(TimestampedItem::class, $loaded);
        self::assertTrue($loaded->isConfirmed());
        self::assertTrue($loaded->isDeleted());
    }

    public function testUpdatedAtChangesOnUpdate(): void
    {
        $item = new TimestampedItem();

        $this->em->persist($item);
        $this->em->flush();

        $item->setUpdatedAt(new DateTimeImmutable('2000-01-01'));
        $item->setConfirmed(true);
        $this->em->flush();

        self::assertGreaterThan(new DateTimeImmutable('2000-01-01'), $item->getUpdatedAt());
    }

    public function testUpdatedAtIsWrittenWhenOnlyOtherFieldChanges(): void
    {
        $item = new TimestampedItem();

        $this->em->persist($item);
        $this->em->flush();

        $this->em->getConnection()->executeStatement(
            'UPDATE acme_timestamped_item SET updated_at = :date',
            ['date' => '2000-01-01 00:00:00']
        );
        $this->em->clear();

        $loaded = $this->em->find(TimestampedItem::class, $item->getId());
        self::assertInstanceOf(TimestampedItem::class, $loaded);

        $loaded->setConfirmed(true);
        $this->em->flush();
        $this->em->clear();

        $reloaded = $this->em->find(TimestampedItem::class, $item->getId());

        self::assertInstanceOf(TimestampedItem::class, $reloaded);
        self::assertGreaterThan(new DateTimeImmutable('2000-01-01'), $reloaded->getUpdatedAt());
    }

    public function testSortableAssignsIncreasingPositions(): void
    {
        $items = [new SortableItem(), new SortableItem(), new SortableItem()];

        foreach ($items as $item) {
            $this->em->persist($item);
            $this->em->flush();
        }

        self::assertSame([0, 1, 2], array_map(static fn (SortableItem $i): ?int => $i->getPosition(), $items));
    }

    public function testSortableCompactsPositionsOnRemove(): void
    {
        $items = [new SortableItem(), new SortableItem(), new SortableItem()];

        foreach ($items as $item) {
            $this->em->persist($item);
            $this->em->flush();
        }

        $this->em->remove($items[0]);
        $this->em->flush();
        $this->em->clear();

        $positions = array_map(
            static fn (SortableItem $i): ?int => $i->getPosition(),
            $this->em->getRepository(SortableItem::class)->findBy([], ['position' => 'ASC'])
        );

        self::assertSame([0, 1], $positions);
    }

    public function testSortableMovesItemDownWithoutDuplicatePositions(): void
    {
        $items = $this->persistSortableItems(4);

        $items[0]->setPosition(2);
        $this->em->flush();

        self::assertSame([2, 0, 1, 3], $this->reloadSortablePositions($items));
    }

    public function testSortableMovesItemUpWithoutDuplicatePositions(): void
    {
        $items = $this->persistSortableItems(4);

        $items[3]->setPosition(1);
        $this->em->flush();

        self::assertSame([0, 2, 3, 1], $this->reloadSortablePositions($items));
    }

    public function testUniqueActiveDeactivatesOthers(): void
    {
        $first = new ActiveItem();
        $first->setActive(true);
        $this->em->persist($first);
        $this->em->flush();

        $second = new ActiveItem();
        $second->setActive(true);
        $this->em->persist($second);
        $this->em->flush();
        $this->em->clear();

        $repository = $this->em->getRepository(ActiveItem::class);

        $reloadedFirst  = $repository->find($first->getId());
        $reloadedSecond = $repository->find($second->getId());

        self::assertInstanceOf(ActiveItem::class, $reloadedFirst);
        self::assertInstanceOf(ActiveItem::class, $reloadedSecond);
        self::assertFalse($reloadedFirst->isActive());
        self::assertTrue($reloadedSecond->isActive());
    }

    public function testSortableGroupsByNullableField(): void
    {
        $items = [
            new GroupedSortableItem(),
            new GroupedSortableItem(),
            new GroupedSortableItem('a'),
            new GroupedSortableItem(),
            new GroupedSortableItem('a'),
        ];

        foreach ($items as $item) {
            $this->em->persist($item);
            $this->em->flush();
        }

        self::assertSame([0, 1, 0, 2, 1], array_map(static fn (GroupedSortableItem $i): ?int => $i->getPosition(), $items));
    }

    public function testSortableCompactsNullGroupOnRemove(): void
    {
        $items = [new GroupedSortableItem(), new GroupedSortableItem(), new GroupedSortableItem(), new GroupedSortableItem('a')];

        foreach ($items as $item) {
            $this->em->persist($item);
            $this->em->flush();
        }

        $this->em->remove($items[0]);
        $this->em->flush();
        $this->em->clear();

        $positions = [];
        foreach ($this->em->getRepository(GroupedSortableItem::class)->findBy([], ['id' => 'ASC']) as $item) {
            $positions[(string) $item->getCategory()][] = $item->getPosition();
        }

        self::assertSame(['' => [0, 1], 'a' => [0]], $positions);
    }

    public function testUniqueActiveGroupsByNullableField(): void
    {
        $nullA = new GroupedActiveItem();
        $nullA->setActive(true);
        $other = new GroupedActiveItem('x');
        $other->setActive(true);

        foreach ([$nullA, $other] as $item) {
            $this->em->persist($item);
            $this->em->flush();
        }

        $nullB = new GroupedActiveItem();
        $nullB->setActive(true);
        $this->em->persist($nullB);
        $this->em->flush();
        $this->em->clear();

        $repository = $this->em->getRepository(GroupedActiveItem::class);

        self::assertFalse($repository->find($nullA->getId())?->isActive());
        self::assertTrue($repository->find($nullB->getId())?->isActive());
        self::assertTrue($repository->find($other->getId())?->isActive());
    }

    public function testSortableRefreshesManagedEntitiesOnRemove(): void
    {
        $items = [new SortableItem(), new SortableItem(), new SortableItem()];

        foreach ($items as $item) {
            $this->em->persist($item);
            $this->em->flush();
        }

        $this->em->remove($items[0]);
        $this->em->flush();

        self::assertSame(0, $items[1]->getPosition());
        self::assertSame(1, $items[2]->getPosition());
    }

    public function testUniqueActiveRefreshesManagedEntities(): void
    {
        $first = new ActiveItem();
        $first->setActive(true);
        $this->em->persist($first);
        $this->em->flush();

        $second = new ActiveItem();
        $second->setActive(true);
        $this->em->persist($second);
        $this->em->flush();

        self::assertFalse($first->isActive());
        self::assertTrue($second->isActive());
    }

    public function testUniqueActiveIgnoresUpdatesWithoutRelevantChange(): void
    {
        $first = new GroupedActiveItem('x');
        $first->setActive(true);
        $this->em->persist($first);
        $this->em->flush();

        // Simulate inconsistent data: a second active row in the same group.
        $this->em->getConnection()->insert($this->em->getClassMetadata(GroupedActiveItem::class)->getTableName(), [
            'id'     => Uuid::v4()->toBinary(),
            'scope'  => 'x',
            'active' => 1,
        ]);

        $first->setPayload('changed');
        $this->em->flush();
        $this->em->clear();

        $table = $this->em->getClassMetadata(GroupedActiveItem::class)->getTableName();

        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE active = 1'));
    }

    public function testUniqueActiveDeactivatesOthersOnActivation(): void
    {
        $first = new ActiveItem();
        $first->setActive(true);
        $second = new ActiveItem();
        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();

        $second->setActive(true);
        $this->em->flush();
        $this->em->clear();

        $repository = $this->em->getRepository(ActiveItem::class);

        self::assertFalse($repository->find($first->getId())?->isActive());
        self::assertTrue($repository->find($second->getId())?->isActive());
    }

    public function testUniqueActiveDeactivatesOthersOnGroupChange(): void
    {
        $inX = new GroupedActiveItem('x');
        $inX->setActive(true);
        $inY = new GroupedActiveItem('y');
        $inY->setActive(true);
        $this->em->persist($inX);
        $this->em->persist($inY);
        $this->em->flush();

        $inY->setScope('x');
        $this->em->flush();
        $this->em->clear();

        $repository = $this->em->getRepository(GroupedActiveItem::class);

        self::assertFalse($repository->find($inX->getId())?->isActive());
        self::assertTrue($repository->find($inY->getId())?->isActive());
    }

    /**
     * @return list<SortableItem>
     */
    private function persistSortableItems(int $count): array
    {
        $items = [];

        for ($i = 0; $i < $count; ++$i) {
            $item = new SortableItem();
            $this->em->persist($item);
            $this->em->flush();
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param list<SortableItem> $items
     *
     * @return list<int|null>
     */
    private function reloadSortablePositions(array $items): array
    {
        $ids = array_map(static fn (SortableItem $i): ?int => $i->getId(), $items);
        $this->em->clear();

        return array_map(
            fn (?int $id): ?int => $this->em->find(SortableItem::class, $id)?->getPosition(),
            $ids
        );
    }
}
