<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Mapping;

use Doctrine\Bundle\DoctrineBundle\Dbal\ConfigurableTypeProvider;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;

use function sprintf;

/**
 * Points each column mapped to a type that takes column options to the type configured with them.
 *
 * @internal
 *
 * @see ConfigurableTypeProvider
 */
final class ConfigureColumnTypesListener
{
    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        $typeProvider = $args->getObjectManager()->getConnection()->getConfiguration()->getTypeProvider();
        if (! $typeProvider instanceof ConfigurableTypeProvider) {
            return;
        }

        $metadata = $args->getClassMetadata();

        // The fields inherited from a parent class or inlined from an embeddable already have
        // the name of their configured type, which is not configurable itself.
        foreach ($metadata->fieldMappings as $fieldName => $mapping) {
            if (! $typeProvider->isConfigurable($mapping->type)) {
                continue;
            }

            $mapping->type = $typeProvider->getConfiguredTypeName(
                $mapping->type,
                $mapping->options ?? [],
                sprintf('%s::$%s', $metadata->name, $fieldName),
            );
        }
    }
}
