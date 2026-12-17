<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\Tests\EventListener\ORM;

use Doctrine\ORM\UnitOfWork;
use Nucleos\Doctrine\EventListener\ORM\ManagedEntityGroup;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\PropertyAccess\PropertyAccess;

final class ManagedEntityGroupTest extends TestCase
{
    public function testMatchesComparesScalarFields(): void
    {
        $group = new ManagedEntityGroup(PropertyAccess::createPropertyAccessor());
        $uow   = $this->createMock(UnitOfWork::class);

        self::assertTrue($group->matches($uow, ['scope'], $this->item('a'), $this->item('a')));
        self::assertFalse($group->matches($uow, ['scope'], $this->item('a'), $this->item('b')));
        self::assertTrue($group->matches($uow, [], $this->item('a'), $this->item('b')));
    }

    public function testMatchesTreatsObjectWithoutIdentifierAsWildcard(): void
    {
        $group = new ManagedEntityGroup(PropertyAccess::createPropertyAccessor());
        $uow   = $this->createMock(UnitOfWork::class);
        $uow->method('getSingleIdentifierValue')->willReturn(null);

        self::assertTrue($group->matches($uow, ['scope'], $this->item(new stdClass()), $this->item(new stdClass())));
    }

    public function testMatchesComparesObjectsByIdentity(): void
    {
        $group = new ManagedEntityGroup(PropertyAccess::createPropertyAccessor());
        $uow   = $this->createMock(UnitOfWork::class);
        $uow->method('getSingleIdentifierValue')->willReturnCallback(static fn (object $object) => $object->id ?? null);

        $first  = $this->parent(1);
        $second = $this->parent(2);

        self::assertTrue($group->matches($uow, ['scope'], $this->item($first), $this->item($first)));
        self::assertTrue($group->matches($uow, ['scope'], $this->item($first), $this->item($this->parent(1))));
        self::assertFalse($group->matches($uow, ['scope'], $this->item($first), $this->item($second)));
        self::assertFalse($group->matches($uow, ['scope'], $this->item($first), $this->item(null)));
    }

    public function testManagedOthersYieldsOnlyManagedEntitiesOfTheClass(): void
    {
        $group = new ManagedEntityGroup(PropertyAccess::createPropertyAccessor());

        $entity  = $this->item('a');
        $managed = $this->item('a');
        $removed = $this->item('a');
        $other   = new stdClass();

        $uow = $this->createMock(UnitOfWork::class);
        $uow->method('getIdentityMap')->willReturn([[$entity, $managed, $removed, $other]]);
        $uow->method('getEntityState')->willReturnCallback(
            static fn (object $object): int => $object === $removed ? UnitOfWork::STATE_REMOVED : UnitOfWork::STATE_MANAGED
        );

        self::assertSame([$managed], iterator_to_array($group->managedOthers($uow, $entity::class, $entity), false));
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
