<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\EventListener\ORM;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Stringable;
use Symfony\Component\PropertyAccess\PropertyAccessor;

/**
 * Replays the effect of bulk DQL updates on already managed entities once per flush.
 *
 * @internal
 */
final class ManagedStateSync
{
    /**
     * @var list<array{class: class-string, scope: array<string, mixed>, origin: object, apply: Closure(object): void}>
     */
    private array $operations = [];

    public function __construct(private readonly PropertyAccessor $propertyAccessor) {}

    /**
     * @param class-string          $class
     * @param string[]              $fields
     * @param Closure(object): void $apply
     */
    public function record(UnitOfWork $uow, string $class, array $fields, object $origin, Closure $apply): void
    {
        $scope = [];

        foreach ($fields as $field) {
            $value = $this->propertyAccessor->getValue($origin, $field);

            if (\is_object($value)) {
                $value = $uow->getSingleIdentifierValue($value);

                if (null === $value) {
                    continue;
                }
            }

            $scope[$field] = $value instanceof Stringable ? (string) $value : $value;
        }

        $this->operations[] = ['class' => $class, 'scope' => $scope, 'origin' => $origin, 'apply' => $apply];
    }

    public function flush(EntityManagerInterface $em): void
    {
        $operations       = $this->operations;
        $this->operations = [];

        $uow     = $em->getUnitOfWork();
        $managed = [];
        $values  = [];

        foreach ($operations as $operation) {
            $managed[$operation['class']] ??= $this->managedOfClass($uow, $operation['class']);

            foreach ($managed[$operation['class']] as $id => $other) {
                if ($other !== $operation['origin'] && $this->inScope($uow, $operation['scope'], $other, $id, $values)) {
                    $operation['apply']($other);
                }
            }
        }
    }

    /**
     * @param class-string $class
     *
     * @return array<int, object>
     */
    private function managedOfClass(UnitOfWork $uow, string $class): array
    {
        $result = [];

        foreach ($uow->getIdentityMap() as $entities) {
            foreach ($entities as $entity) {
                if ($entity instanceof $class && UnitOfWork::STATE_MANAGED === $uow->getEntityState($entity)) {
                    $result[spl_object_id($entity)] = $entity;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed>             $scope
     * @param array<int, array<string, mixed>> $values
     */
    private function inScope(UnitOfWork $uow, array $scope, object $entity, int $id, array &$values): bool
    {
        foreach ($scope as $field => $expected) {
            $values[$id][$field] ??= $this->normalize($uow, $this->propertyAccessor->getValue($entity, $field));

            if ($values[$id][$field] !== $expected) {
                return false;
            }
        }

        return true;
    }

    private function normalize(UnitOfWork $uow, mixed $value): mixed
    {
        if (\is_object($value)) {
            $value = $uow->getSingleIdentifierValue($value);
        }

        return $value instanceof Stringable ? (string) $value : $value;
    }
}
