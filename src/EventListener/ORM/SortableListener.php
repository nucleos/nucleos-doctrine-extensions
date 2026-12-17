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
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping\MappingException;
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

    private ManagedStateSync $sync;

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
        $this->sync             = new ManagedStateSync($propertyAccessor);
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

    public function postFlush(PostFlushEventArgs $args): void
    {
        $this->sync->flush($args->getObjectManager());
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
            $position = max($this->getNextPosition($em, $entity), $this->nextPendingPosition($em->getUnitOfWork(), $entity));
            $entity->setPosition($position);
        } elseif (null !== $oldPosition && $oldPosition !== $entity->getPosition()) {
            $this->shiftBetween($em, $entity, $oldPosition);
        }
    }

    private function closeGap(EntityManagerInterface $em, PositionAware $entity): void
    {
        $position = $entity->getPosition();

        if (null !== $position) {
            $this->shiftRange($em, $entity, -1, $position, null);
        }
    }

    private function shiftBetween(EntityManagerInterface $em, PositionAware $entity, int $oldPosition): void
    {
        $newPosition = $entity->getPosition();

        if (null === $newPosition) {
            return;
        }

        if ($newPosition > $oldPosition) {
            $this->shiftRange($em, $entity, -1, $oldPosition + 1, $newPosition);

            return;
        }

        $this->shiftRange($em, $entity, 1, $newPosition, $oldPosition - 1);
    }

    /**
     * Shifts all positions within the inclusive range by $delta in the database and in already managed entities.
     */
    private function shiftRange(EntityManagerInterface $em, PositionAware $entity, int $delta, int $from, ?int $to): void
    {
        $uow  = $em->getUnitOfWork();
        $meta = $em->getClassMetadata(\get_class($entity));

        $qb = $em->createQueryBuilder()
            ->update($meta->getName(), 'e')
            ->set('e.position', 'e.position '.($delta > 0 ? '+' : '-').' 1')
            ->andWhere('e.position >= :from')
            ->setParameter('from', $from)
        ;

        if (null !== $to) {
            $qb->andWhere('e.position <= :to')->setParameter('to', $to);
        }

        $this->addGroupFilter($qb, $entity, $uow);

        $qb->getQuery()->execute();

        $this->recordShift($uow, $meta->getName(), $entity, $delta, $from, $to);
    }

    /**
     * @param class-string $class
     */
    private function recordShift(UnitOfWork $uow, string $class, PositionAware $entity, int $delta, int $from, ?int $to): void
    {
        $this->sync->record($uow, $class, $entity->getPositionGroup(), $entity, static function (object $other) use ($uow, $delta, $from, $to): void {
            $current = $other instanceof PositionAware ? $other->getPosition() : null;

            if (null === $current || $current < $from || (null !== $to && $current > $to)) {
                return;
            }

            $other->setPosition($current + $delta);
            $uow->setOriginalEntityProperty(spl_object_id($other), 'position', $current + $delta);
        });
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
