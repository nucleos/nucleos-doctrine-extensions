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
use Nucleos\Doctrine\Model\Confirmable;
use Nucleos\Doctrine\Model\Deletable;
use Nucleos\Doctrine\Model\LifecycleAware;
use Nucleos\Doctrine\Model\Traits\ConfirmableTrait;
use Nucleos\Doctrine\Model\Traits\DeleteableTrait;
use Nucleos\Doctrine\Model\Traits\LifecycleDateTimeTrait;

#[ORM\Entity]
class TimestampedItem implements LifecycleAware, Confirmable, Deletable
{
    use ConfirmableTrait;
    use DeleteableTrait;
    use LifecycleDateTimeTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function getId(): ?int
    {
        return $this->id;
    }
}
