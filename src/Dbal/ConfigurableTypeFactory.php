<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Dbal;

use Doctrine\DBAL\Types\Type;

/**
 * Creates a type whose constructor takes column options.
 *
 * @internal
 */
final readonly class ConfigurableTypeFactory
{
    /**
     * @param class-string<Type>   $class
     * @param array<string, mixed> $arguments The arguments resolved by the container, keyed by parameter name
     */
    public function __construct(
        private string $class,
        private array $arguments,
    ) {
    }

    /** @param array<string, mixed> $columnOptions Keyed by parameter name */
    public function create(array $columnOptions): Type
    {
        // Both are passed as named arguments, so the column options can be anywhere in the constructor
        return new ($this->class)(...$this->arguments, ...$columnOptions);
    }
}
