<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\EventListener\ORM;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Nucleos\Doctrine\Model\PositionAware;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;

final class SortableListener
{
    private PropertyAccessor $propertyAccessor;

    private ManagedEntityGroup $group;

    public function __construct(?PropertyAccessor $propertyAccessor = null)
    {
        if (null === $propertyAccessor) {
            $propertyAccessor = PropertyAccess::createPropertyAccessor();
        }

        $this->propertyAccessor = $propertyAccessor;
        $this->group            = new ManagedEntityGroup($propertyAccessor);
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        if (!$args->getObject() instanceof PositionAware) {
            return;
        }

        $this->uniquePosition($args);
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        if (!$args->getObject() instanceof PositionAware) {
            return;
        }

        $position = $args->getObject()->getPosition();

        if ($args->hasChangedField('position')) {
            $position = $args->getOldValue('position');
        }

        $this->uniquePosition($args, $position);
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();

        if ($entity instanceof PositionAware) {
            $this->movePosition($args->getObjectManager(), $entity, -1);
        }
    }

    /**
     * @throws MappingException
     */
    public function loadClassMetadata(LoadClassMetadataEventArgs $eventArgs): void
    {
        $meta = $eventArgs->getClassMetadata();

        $reflClass = $meta->getReflectionClass();

        if (null === $reflClass || !$reflClass->implementsInterface(PositionAware::class)) {
            return;
        }

        if (!$meta->hasField('position')) {
            $meta->mapField(
                [
                    'type'      => 'integer',
                    'fieldName' => 'position',
                ]
            );
        }
    }

    /**
     * @param LifecycleEventArgs<EntityManagerInterface> $args
     */
    private function uniquePosition(LifecycleEventArgs $args, ?int $oldPosition = null): void
    {
        $entity = $args->getObject();

        if (!$entity instanceof PositionAware) {
            return;
        }

        $em = $args->getObjectManager();

        if (null === $entity->getPosition()) {
            $position = $this->getNextPosition($em, $entity);
            $entity->setPosition($position);
        } elseif (null !== $oldPosition && $oldPosition !== $entity->getPosition()) {
            $this->movePosition($em, $entity);
        }
    }

    private function movePosition(EntityManagerInterface $em, PositionAware $entity, int $direction = 1): void
    {
        $uow  = $em->getUnitOfWork();
        $meta = $em->getClassMetadata(\get_class($entity));

        $qb = $em->createQueryBuilder()
            ->update($meta->getName(), 'e')
            ->set('e.position', 'e.position + '.$direction)
        ;

        if ($direction > 0) {
            $qb->andWhere('e.position <= :position')->setParameter('position', $entity->getPosition());
        } elseif ($direction < 0) {
            $qb->andWhere('e.position >= :position')->setParameter('position', $entity->getPosition());
        } else {
            return;
        }

        $this->addGroupFilter($qb, $entity, $uow);

        $qb->getQuery()->execute();

        $this->syncManagedEntities($uow, $meta->getName(), $entity, $direction);
    }

    /**
     * Bulk DQL updates bypass the UnitOfWork, so entities already managed would keep their old position.
     *
     * @param class-string $class
     */
    private function syncManagedEntities(UnitOfWork $uow, string $class, PositionAware $entity, int $direction): void
    {
        foreach ($this->group->managedOthers($uow, $class, $entity) as $other) {
            if ($other instanceof PositionAware && $this->isShifted($uow, $entity, $other, $direction)) {
                $newPosition = (int) $other->getPosition() + $direction;

                $other->setPosition($newPosition);
                $uow->setOriginalEntityProperty(spl_object_id($other), 'position', $newPosition);
            }
        }
    }

    private function isShifted(UnitOfWork $uow, PositionAware $entity, PositionAware $other, int $direction): bool
    {
        $position      = $entity->getPosition();
        $otherPosition = $other->getPosition();

        if (null === $position || null === $otherPosition) {
            return false;
        }

        if ($direction > 0 ? $otherPosition > $position : $otherPosition < $position) {
            return false;
        }

        return $this->group->matches($uow, $entity->getPositionGroup(), $entity, $other);
    }

    private function getNextPosition(EntityManagerInterface $em, PositionAware $entity): int
    {
        $meta = $em->getClassMetadata(\get_class($entity));

        $qb = $em->createQueryBuilder()
            ->select('e')
            ->from($meta->getName(), 'e')
            ->addOrderBy('e.position', 'DESC')
            ->setMaxResults(1)
        ;

        $this->addGroupFilter($qb, $entity);

        $result = $qb->getQuery()->getOneOrNullResult();

        if ($result instanceof PositionAware && null !== $result->getPosition()) {
            return $result->getPosition() + 1;
        }

        return 0;
    }

    private function addGroupFilter(QueryBuilder $qb, PositionAware $entity, ?UnitOfWork $uow = null): void
    {
        foreach ($entity->getPositionGroup() as $field) {
            $value = $this->propertyAccessor->getValue($entity, $field);

            if (\is_object($value) && (null === $uow || null === $uow->getSingleIdentifierValue($value))) {
                continue;
            }

            if (null === $value) {
                $qb->andWhere('e.'.$field.' IS NULL');

                continue;
            }

            $qb->andWhere('e.'.$field.' = :group_'.$field)->setParameter('group_'.$field, $value);
        }
    }
}
