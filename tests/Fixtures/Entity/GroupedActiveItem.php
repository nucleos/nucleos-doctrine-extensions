<?php

declare(strict_types=1);

/*
 * (c) Christian Gripp <mail@core23.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Nucleos\Doctrine\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;
use Nucleos\Doctrine\Model\UniqueActiveAware;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
class GroupedActiveItem implements UniqueActiveAware
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    private bool $active = false;

    #[ORM\Column(nullable: true)]
    private ?string $payload = null;

    public function __construct(
        #[ORM\Column(nullable: true)]
        private ?string $scope = null
    ) {
        $this->id = Uuid::v4();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getScope(): ?string
    {
        return $this->scope;
    }

    public function setScope(?string $scope): void
    {
        $this->scope = $scope;
    }

    public function setPayload(?string $payload): void
    {
        $this->payload = $payload;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getUniqueActiveFields(): array
    {
        return ['scope'];
    }
}
