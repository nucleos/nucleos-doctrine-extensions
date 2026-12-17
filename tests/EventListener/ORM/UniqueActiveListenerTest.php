<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\Tests\EventListener\ORM;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Nucleos\Doctrine\EventListener\ORM\UniqueActiveListener;
use Nucleos\Doctrine\Tests\Fixtures\ClassWithAllProperties;
use Nucleos\Doctrine\Tests\Fixtures\EmptyClass;
use Nucleos\Doctrine\Tests\Fixtures\Entity\GeneratedActiveItem;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use Symfony\Component\VarExporter\LazyGhostTrait;

final class UniqueActiveListenerTest extends TestCase
{
    public function testPrePersistForInvalidClass(): void
    {
        $object = $this->createMock(stdClass::class);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('createQueryBuilder');

        $listener = new UniqueActiveListener();
        $listener->prePersist(new PrePersistEventArgs($object, $entityManager));
    }

    public function testPreUpdateForInvalidClass(): void
    {
        $object = $this->createMock(stdClass::class);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('createQueryBuilder');

        $changeSet = [];

        $listener = new UniqueActiveListener();
        $listener->preUpdate(new PreUpdateEventArgs($object, $entityManager, $changeSet));
    }

    public function testLoadClassMetadataWithEmptyClass(): void
    {
        if (!class_exists('Doctrine\Persistence\Reflection\RuntimePublicReflectionProperty')) {
            self::markTestSkipped('Legacy test for doctrine/persistence < 4');
        }

        $metadata = $this->createMock(ClassMetadata::class);
        $metadata->method('getReflectionClass')
            ->willReturn(null)
        ;
        $metadata->expects(self::never())->method('mapField');

        $eventArgs = $this->createMock(LoadClassMetadataEventArgs::class);
        $eventArgs->method('getClassMetadata')
            ->willReturn($metadata)
        ;

        $listener = new UniqueActiveListener();
        $listener->loadClassMetadata($eventArgs);
    }

    public function testLoadClassMetadataWithInvalidClass(): void
    {
        $reflection = new ReflectionClass(EmptyClass::class);

        $metadata = $this->createMock(ClassMetadata::class);
        $metadata->method('getReflectionClass')
            ->willReturn($reflection)
        ;
        $metadata->expects(self::never())->method('mapField');

        $eventArgs = $this->createMock(LoadClassMetadataEventArgs::class);
        $eventArgs->method('getClassMetadata')
            ->willReturn($metadata)
        ;

        $listener = new UniqueActiveListener();
        $listener->loadClassMetadata($eventArgs);
    }

    public function testLoadClassMetadataWithValidClass(): void
    {
        $reflection = new ReflectionClass(ClassWithAllProperties::class);

        $metadata = $this->createMock(ClassMetadata::class);
        $metadata->method('getReflectionClass')
            ->willReturn($reflection)
        ;
        $metadata->expects(self::once())->method('hasField')
            ->with('active')
            ->willReturn(false)
        ;
        $metadata->expects(self::once())->method('mapField')->with([
            'type'      => 'integer',
            'fieldName' => 'active',
        ]);

        $eventArgs = $this->createMock(LoadClassMetadataEventArgs::class);
        $eventArgs->method('getClassMetadata')
            ->willReturn($metadata)
        ;

        $listener = new UniqueActiveListener();
        $listener->loadClassMetadata($eventArgs);
    }

    public function testLoadClassMetadataWithExistingProperty(): void
    {
        $reflection = new ReflectionClass(ClassWithAllProperties::class);

        $metadata = $this->createMock(ClassMetadata::class);
        $metadata->method('getReflectionClass')
            ->willReturn($reflection)
        ;
        $metadata->expects(self::once())->method('hasField')
            ->with('active')
            ->willReturn(true)
        ;
        $metadata->expects(self::never())->method('mapField');

        $eventArgs = $this->createMock(LoadClassMetadataEventArgs::class);
        $eventArgs->method('getClassMetadata')
            ->willReturn($metadata)
        ;

        $listener = new UniqueActiveListener();
        $listener->loadClassMetadata($eventArgs);
    }

    public function testPrePersistWithGeneratedIdDeactivatesOthers(): void
    {
        $listener     = new UniqueActiveListener();
        $eventManager = new EventManager();
        $eventManager->addEventListener([Events::prePersist, Events::preUpdate, Events::loadClassMetadata], $listener);

        $config = ORMSetup::createAttributeMetadataConfiguration([\dirname(__DIR__, 2).'/Fixtures/Entity'], true);
        if (!trait_exists(LazyGhostTrait::class)) {
            $config->enableNativeLazyObjects(true);
        }

        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config, $eventManager);

        (new SchemaTool($em))->createSchema([$em->getClassMetadata(GeneratedActiveItem::class)]);

        $first = new GeneratedActiveItem();
        $first->setActive(true);
        $em->persist($first);
        $em->flush();

        $second = new GeneratedActiveItem();
        $second->setActive(true);
        $em->persist($second);
        $em->flush();
        $em->clear();

        $repository = $em->getRepository(GeneratedActiveItem::class);

        $reloadedFirst  = $repository->find($first->getId());
        $reloadedSecond = $repository->find($second->getId());

        self::assertInstanceOf(GeneratedActiveItem::class, $reloadedFirst);
        self::assertInstanceOf(GeneratedActiveItem::class, $reloadedSecond);
        self::assertFalse($reloadedFirst->isActive());
        self::assertTrue($reloadedSecond->isActive());
    }
}
