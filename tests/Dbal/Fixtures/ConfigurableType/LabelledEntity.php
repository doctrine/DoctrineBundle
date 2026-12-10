<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class LabelledEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER)]
    public int $id = 1;

    #[ORM\Column(type: 'prefixed', options: ['prefix' => 'user'])]
    public string $owner = '';

    // The "comment" option belongs to the schema, not to the type
    #[ORM\Column(type: 'prefixed', options: ['separator' => '/', 'comment' => 'Owning group', 'prefix' => 'group'])]
    public string $team = '';
}
