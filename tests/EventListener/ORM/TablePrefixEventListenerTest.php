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
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Nucleos\Doctrine\EventListener\ORM\TablePrefixEventListener;
use PHPUnit\Framework\TestCase;
use stdClass;

final class TablePrefixEventListenerTest extends TestCase
{
    public function testTableGetsPrefix(): void
    {
        $metadata = $this->load('app_', 'user');

        self::assertSame('app_user', $metadata->getTableName());
    }

    public function testNullPrefixKeepsTableName(): void
    {
        $metadata = $this->load(null, 'user');

        self::assertSame('user', $metadata->getTableName());
    }

    public function testPrefixIsAppliedOnlyOnceWhenListenerRunsTwice(): void
    {
        $metadata = $this->load('app_', 'user');

        $this->applyListener('app_', $metadata);

        self::assertSame('app_user', $metadata->getTableName());
    }

    public function testTableAlreadyStartingWithPrefixIsLeftUntouched(): void
    {
        // Name alone cannot tell "already prefixed" from "happens to start with the prefix".
        $metadata = $this->load('app_', 'app_user');

        self::assertSame('app_user', $metadata->getTableName());
    }

    public function testQuotedTableNameKeepsQuotingAndGetsPrefixInsideTheQuotes(): void
    {
        $metadata = $this->load('app_', '`user`');

        self::assertSame('app_user', $metadata->getTableName());
        self::assertTrue($metadata->table['quoted'] ?? false);

        $this->applyListener('app_', $metadata);

        self::assertSame('app_user', $metadata->getTableName());
        self::assertTrue($metadata->table['quoted'] ?? false);
    }

    /**
     * @return ClassMetadata<stdClass>
     */
    private function load(?string $prefix, string $table): ClassMetadata
    {
        $metadata = new ClassMetadata(stdClass::class);
        $metadata->setPrimaryTable(['name' => $table]);

        $this->applyListener($prefix, $metadata);

        return $metadata;
    }

    /**
     * @param ClassMetadata<stdClass> $metadata
     */
    private function applyListener(?string $prefix, ClassMetadata $metadata): void
    {
        $listener = new TablePrefixEventListener($prefix);
        $listener->loadClassMetadata(
            new LoadClassMetadataEventArgs($metadata, self::createStub(EntityManagerInterface::class))
        );
    }
}
