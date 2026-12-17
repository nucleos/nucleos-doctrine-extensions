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

#[ORM\Entity]
class GeneratedActiveItem implements UniqueActiveAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    private bool $active = false;

    public function getId(): ?int
    {
        return $this->id;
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
        return [];
    }
}
