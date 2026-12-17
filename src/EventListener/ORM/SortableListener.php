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
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Nucleos\Doctrine\Model\PositionAware;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;

final class SortableListener
{
    private PropertyAccessor $propertyAccessor;

    public function __construct(?PropertyAccessor $propertyAccessor = null)
    {
        if (null === $propertyAccessor) {
            $propertyAccessor = PropertyAccess::createPropertyAccessor();
        }

        $this->propertyAccessor = $propertyAccessor;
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
            $this->closeGap($args->getObjectManager(), $entity);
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
            $this->shiftBetween($em, $entity, $oldPosition);
        }
    }

    private function closeGap(EntityManagerInterface $em, PositionAware $entity): void
    {
        $qb = $em->createQueryBuilder()
            ->update($em->getClassMetadata(\get_class($entity))->getName(), 'e')
            ->set('e.position', 'e.position - 1')
            ->andWhere('e.position >= :position')
            ->setParameter('position', $entity->getPosition())
        ;

        $this->addGroupFilter($qb, $entity, $em->getUnitOfWork());

        $qb->getQuery()->execute();
    }

    private function shiftBetween(EntityManagerInterface $em, PositionAware $entity, int $oldPosition): void
    {
        $newPosition = $entity->getPosition();

        if (null === $newPosition) {
            return;
        }

        if ($newPosition > $oldPosition) {
            $this->shiftRange($em, $entity, '-', 'e.position > :from AND e.position <= :to', $oldPosition, $newPosition);

            return;
        }

        $this->shiftRange($em, $entity, '+', 'e.position >= :from AND e.position < :to', $newPosition, $oldPosition);
    }

    private function shiftRange(EntityManagerInterface $em, PositionAware $entity, string $operator, string $range, int $from, int $to): void
    {
        $qb = $em->createQueryBuilder()
            ->update($em->getClassMetadata(\get_class($entity))->getName(), 'e')
            ->set('e.position', 'e.position '.$operator.' 1')
            ->andWhere($range)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
        ;

        $this->addGroupFilter($qb, $entity, $em->getUnitOfWork());

        $qb->getQuery()->execute();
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

        try {
            $result = $qb->getQuery()->getOneOrNullResult();

            if ($result instanceof PositionAware && null !== $result->getPosition()) {
                return $result->getPosition() + 1;
            }
        } catch (NonUniqueResultException $ignored) {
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
