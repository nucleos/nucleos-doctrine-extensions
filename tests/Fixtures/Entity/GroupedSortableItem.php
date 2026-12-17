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
use Nucleos\Doctrine\Model\PositionAware;
use Nucleos\Doctrine\Model\Traits\SortableTrait;

#[ORM\Entity]
class GroupedSortableItem implements PositionAware
{
    use SortableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(nullable: true)]
        private ?string $category = null
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function getPositionGroup(): array
    {
        return ['category'];
    }
}
