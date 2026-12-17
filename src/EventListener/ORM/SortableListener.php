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
use Stringable;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use WeakReference;

final class SortableListener
{
    private PropertyAccessor $propertyAccessor;

    /**
     * @var array<string, array{WeakReference<object>, int}>
     */
    private array $pending = [];

    public function __construct(?PropertyAccessor $propertyAccessor = null)
    {
        if (null === $propertyAccessor) {
            $propertyAccessor = PropertyAccess::createPropertyAccessor();
        }

        $this->propertyAccessor = $propertyAccessor;
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        $entity = $args->getObject();

        if (!$entity instanceof PositionAware) {
            return;
        }

        $this->uniquePosition($args);
        $this->rememberPosition($args->getObjectManager()->getUnitOfWork(), $entity);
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
            $position = max($this->getNextPosition($em, $entity), $this->nextPendingPosition($em->getUnitOfWork(), $entity));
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
    }

    /**
     * Entities persisted earlier in the same flush are not in the database yet, so their positions are tracked here.
     */
    private function nextPendingPosition(UnitOfWork $uow, PositionAware $entity): int
    {
        [$reference, $position] = $this->pending[$this->pendingKey($uow, $entity)] ?? [null, -1];
        $last                   = $reference?->get();

        return null !== $last && $uow->isScheduledForInsert($last) ? $position + 1 : 0;
    }

    private function rememberPosition(UnitOfWork $uow, PositionAware $entity): void
    {
        $position = $entity->getPosition();

        if (null === $position) {
            return;
        }

        if (\count($this->pending) > 100) {
            $this->pending = array_filter($this->pending, static fn (array $item): bool => null !== $item[0]->get() && $uow->isScheduledForInsert($item[0]->get()));
        }

        $this->pending[$this->pendingKey($uow, $entity)] = [
            WeakReference::create($entity),
            max($position, $this->nextPendingPosition($uow, $entity) - 1),
        ];
    }

    private function pendingKey(UnitOfWork $uow, PositionAware $entity): string
    {
        $values = [];

        foreach ($entity->getPositionGroup() as $field) {
            $value = $this->propertyAccessor->getValue($entity, $field);
            $value = \is_object($value) ? $uow->getSingleIdentifierValue($value) : $value;

            $values[$field] = $value instanceof Stringable ? (string) $value : $value;
        }

        return \get_class($entity).json_encode($values, JSON_THROW_ON_ERROR);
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
