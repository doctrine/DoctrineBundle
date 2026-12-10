<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Dbal\Exception;

use Doctrine\DBAL\Types\Exception\TypesException;
use InvalidArgumentException;

use function sprintf;

final class MissingColumnOptions extends InvalidArgumentException implements TypesException
{
    public static function forType(string $typeName): self
    {
        return new self(sprintf(
            'The DBAL type "%s" takes column options, so it has no instance of its own: use the type of a mapped field instead, as given by ClassMetadata::getTypeOfField().',
            $typeName,
        ));
    }

    public static function forColumn(string $column, string $typeName, string $option): self
    {
        return new self(sprintf('The column %s has no "%s" option, which its DBAL type "%s" requires.', $column, $option, $typeName));
    }
}
