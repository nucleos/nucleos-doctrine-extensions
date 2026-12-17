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
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Nucleos\Doctrine\Model\UniqueActiveAware;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;

final class UniqueActiveListener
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
        $this->uniqueActive($args);
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $this->uniqueActive($args);
    }

    /**
     * @throws MappingException
     */
    public function loadClassMetadata(LoadClassMetadataEventArgs $eventArgs): void
    {
        $meta = $eventArgs->getClassMetadata();

        $reflClass = $meta->getReflectionClass();

        if (null === $reflClass || !$reflClass->implementsInterface(UniqueActiveAware::class)) {
            return;
        }

        if (!$meta->hasField('active')) {
            $meta->mapField([
                'type'      => 'integer',
                'fieldName' => 'active',
            ]);
        }
    }

    /**
     * @param LifecycleEventArgs<EntityManagerInterface> $args
     */
    private function uniqueActive(LifecycleEventArgs $args): void
    {
        $entity = $args->getObject();

        if (!$entity instanceof UniqueActiveAware) {
            return;
        }

        if (!$entity->isActive()) {
            return;
        }

        $em   = $args->getObjectManager();

        $uow  = $em->getUnitOfWork();
        $meta = $em->getClassMetadata(\get_class($entity));

        $qb = $em->createQueryBuilder()
            ->update($meta->getName(), 'e')
            ->set('e.active', 'false')
            ->andWhere('e.active = true')
        ;

        foreach ($meta->getIdentifier() as $key) {
            $value = $this->propertyAccessor->getValue($entity, $key);

            // Generated ids are still null on prePersist and `!= NULL` never matches in SQL.
            if (null === $value) {
                continue;
            }

            $qb->andWhere(\sprintf('e.%s != :%s', $key, $key))->setParameter($key, $value);
        }

        $this->addFieldFilter($qb, $entity, $uow);

        $qb->getQuery()->execute();

        $this->deactivateManagedEntities($uow, $meta->getName(), $entity);
    }

    /**
     * Bulk DQL updates bypass the UnitOfWork, so entities already managed would stay active.
     */
    private function deactivateManagedEntities(UnitOfWork $uow, string $class, UniqueActiveAware $entity): void
    {
        foreach ($uow->getIdentityMap() as $managed) {
            foreach ($managed as $other) {
                if (!$other instanceof $class || !$other instanceof UniqueActiveAware || $other === $entity) {
                    continue;
                }

                if (!$other->isActive() || UnitOfWork::STATE_MANAGED !== $uow->getEntityState($other)) {
                    continue;
                }

                if (!$this->isSameFieldGroup($uow, $entity, $other)) {
                    continue;
                }

                $other->setActive(false);
                $uow->setOriginalEntityProperty(spl_object_id($other), 'active', false);
            }
        }
    }

    private function isSameFieldGroup(UnitOfWork $uow, UniqueActiveAware $entity, UniqueActiveAware $other): bool
    {
        foreach ($entity->getUniqueActiveFields() as $field) {
            $value = $this->propertyAccessor->getValue($entity, $field);

            if (\is_object($value) && null === $uow->getSingleIdentifierValue($value)) {
                continue;
            }

            $otherValue = $this->propertyAccessor->getValue($other, $field);

            if (\is_object($value) && \is_object($otherValue)) {
                if ($value !== $otherValue && $uow->getSingleIdentifierValue($value) !== $uow->getSingleIdentifierValue($otherValue)) {
                    return false;
                }

                continue;
            }

            if ($value !== $otherValue) {
                return false;
            }
        }

        return true;
    }

    private function addFieldFilter(QueryBuilder $qb, UniqueActiveAware $entity, UnitOfWork $uow): void
    {
        foreach ($entity->getUniqueActiveFields() as $field) {
            $value = $this->propertyAccessor->getValue($entity, $field);

            if (\is_object($value) && null === $uow->getSingleIdentifierValue($value)) {
                continue;
            }

            if (null === $value) {
                $qb->andWhere('e.'.$field.' IS NULL');

                continue;
            }

            $qb->andWhere('e.'.$field.' = :field_'.$field)->setParameter('field_'.$field, $value);
        }
    }
}
