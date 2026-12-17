<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\Tests\EventListener\ORM;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Nucleos\Doctrine\EventListener\ORM\ManagedStateSync;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\PropertyAccess\PropertyAccess;

final class ManagedStateSyncTest extends TestCase
{
    public function testAppliesOnlyToManagedEntitiesInScope(): void
    {
        $origin  = $this->item('a');
        $same    = $this->item('a');
        $other   = $this->item('b');
        $removed = $this->item('a');

        $uow  = $this->unitOfWork([$origin, $same, $other, $removed, new stdClass()], [$removed]);
        $sync = new ManagedStateSync(PropertyAccess::createPropertyAccessor());

        $applied = [];
        $sync->record($uow, $origin::class, ['scope'], $origin, static function (object $entity) use (&$applied): void {
            $applied[] = $entity;
        });
        $sync->flush($this->entityManager($uow));

        self::assertSame([$same], $applied);
    }

    public function testObjectWithoutIdentifierActsAsWildcard(): void
    {
        $origin = $this->item(new stdClass());
        $first  = $this->item('x');
        $second = $this->item('y');

        $uow  = $this->unitOfWork([$origin, $first, $second]);
        $sync = new ManagedStateSync(PropertyAccess::createPropertyAccessor());

        $applied = [];
        $sync->record($uow, $origin::class, ['scope'], $origin, static function (object $entity) use (&$applied): void {
            $applied[] = $entity;
        });
        $sync->flush($this->entityManager($uow));

        self::assertSame([$first, $second], $applied);
    }

    public function testObjectsAreComparedByIdentifier(): void
    {
        $origin = $this->item($this->parent(1));
        $same   = $this->item($this->parent(1));
        $other  = $this->item($this->parent(2));

        $uow = $this->unitOfWork([$origin, $same, $other]);
        $uow->method('getSingleIdentifierValue')->willReturnCallback(static fn (stdClass $object) => $object->id);
        $sync = new ManagedStateSync(PropertyAccess::createPropertyAccessor());

        $applied = [];
        $sync->record($uow, $origin::class, ['scope'], $origin, static function (object $entity) use (&$applied): void {
            $applied[] = $entity;
        });
        $sync->flush($this->entityManager($uow));

        self::assertSame([$same], $applied);
    }

    public function testOperationsAreAppliedOncePerFlush(): void
    {
        $origin = $this->item('a');
        $other  = $this->item('a');

        $uow  = $this->unitOfWork([$origin, $other]);
        $sync = new ManagedStateSync(PropertyAccess::createPropertyAccessor());

        $count = 0;
        $sync->record($uow, $origin::class, [], $origin, static function () use (&$count): void {
            ++$count;
        });

        $em = $this->entityManager($uow);
        $sync->flush($em);
        $sync->flush($em);

        self::assertSame(1, $count);
    }

    /**
     * @param list<object> $entities
     * @param list<object> $removed
     */
    private function unitOfWork(array $entities, array $removed = []): MockObject&UnitOfWork
    {
        $uow = $this->createMock(UnitOfWork::class);
        $uow->method('getIdentityMap')->willReturn([$entities]);
        $uow->method('getEntityState')->willReturnCallback(
            static fn (object $entity): int => \in_array($entity, $removed, true) ? UnitOfWork::STATE_REMOVED : UnitOfWork::STATE_MANAGED
        );

        return $uow;
    }

    private function entityManager(UnitOfWork $uow): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($uow);

        return $em;
    }

    private function item(mixed $scope): object
    {
        return new class($scope) {
            public function __construct(public mixed $scope) {}
        };
    }

    private function parent(int $id): object
    {
        $parent     = new stdClass();
        $parent->id = $id;

        return $parent;
    }
}
