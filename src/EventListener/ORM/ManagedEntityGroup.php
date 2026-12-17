<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\EventListener\ORM;

use Doctrine\ORM\UnitOfWork;
use Symfony\Component\PropertyAccess\PropertyAccessor;

/**
 * @internal
 */
final class ManagedEntityGroup
{
    public function __construct(private readonly PropertyAccessor $propertyAccessor) {}

    /**
     * @param class-string $class
     *
     * @return iterable<object>
     */
    public function managedOthers(UnitOfWork $uow, string $class, object $entity): iterable
    {
        foreach ($uow->getIdentityMap() as $managed) {
            foreach ($managed as $other) {
                if ($other instanceof $class && $other !== $entity && UnitOfWork::STATE_MANAGED === $uow->getEntityState($other)) {
                    yield $other;
                }
            }
        }
    }

    /**
     * @param string[] $fields
     */
    public function matches(UnitOfWork $uow, array $fields, object $entity, object $other): bool
    {
        foreach ($fields as $field) {
            if (!$this->fieldMatches($uow, $field, $entity, $other)) {
                return false;
            }
        }

        return true;
    }

    private function fieldMatches(UnitOfWork $uow, string $field, object $entity, object $other): bool
    {
        $value      = $this->propertyAccessor->getValue($entity, $field);
        $otherValue = $this->propertyAccessor->getValue($other, $field);

        if (!\is_object($value)) {
            return $value === $otherValue;
        }

        if (null === $uow->getSingleIdentifierValue($value)) {
            return true;
        }

        return $value === $otherValue
            || (\is_object($otherValue) && $uow->getSingleIdentifierValue($value) === $uow->getSingleIdentifierValue($otherValue));
    }
}
