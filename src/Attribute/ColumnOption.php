<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Attribute;

use Attribute;

/**
 * Fills a constructor parameter of a DBAL type with the column option of the same name.
 *
 * The container creates the type once per distinct set of column options, so one type class can
 * serve columns that differ only by a setting, like the class their value is converted to:
 *
 *     #[ORM\Column(type: SerializedType::class, options: ['class' => Step::class])]
 *
 * The other parameters of the constructor are autowired as usual. This requires DBAL >= 4.6 and
 * ORM >= 3.8.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class ColumnOption
{
}
