<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Mapping\Driver;

use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\MappedSuperclass;
use Doctrine\Persistence\Mapping\Driver\ClassNames;
use ReflectionClass;

use function array_fill_keys;
use function array_keys;
use function is_a;

/**
 * Attribute driver that only claims the classes listed in the locator, and
 * keeps mapped superclasses shareable.
 *
 * @internal
 */
final class DiscoveryAttributeDriver extends AttributeDriver
{
    /** @var array<class-string, true> */
    private readonly array $locatorClasses;

    public function __construct(ClassNames $locator)
    {
        parent::__construct([]);

        $this->locatorClasses = array_fill_keys($locator->getClassNames(), true);
    }

    /** @return list<class-string> */
    public function getAllClassNames(): array
    {
        return array_keys($this->locatorClasses);
    }

    /** @param class-string $className */
    public function isTransient(string $className): bool
    {
        if (isset($this->locatorClasses[$className])) {
            return false;
        }

        return ! $this->isShared($className);
    }

    /** @param class-string $className */
    private function isShared(string $className): bool
    {
        foreach ((new ReflectionClass($className))->getAttributes() as $attribute) {
            if (is_a($attribute->getName(), MappedSuperclass::class, true)) {
                return true;
            }
        }

        return false;
    }
}
