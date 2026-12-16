<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Dbal;

use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\NamedObject;

use function preg_match;

class RegexSchemaAssetFilter
{
    public function __construct(
        private readonly string $filterExpression,
    ) {
    }

    public function __invoke(string|AbstractAsset $assetName): bool
    {
        if ($assetName instanceof AbstractAsset) {
            $assetName = self::getAssetName($assetName);
        }

        return (bool) preg_match($this->filterExpression, $assetName);
    }

    /**
     * Formats the name as DBAL does when it calls the filter with a string: unquoted, with its schema if any.
     */
    private static function getAssetName(AbstractAsset $asset): string
    {
        // DBAL 4.4 deprecated getName(), but versions before 4.3 have no getObjectName()
        $name = $asset instanceof NamedObject ? $asset->getObjectName() : null;
        if (! $name instanceof OptionallyQualifiedName) {
            return $asset->getName();
        }

        $formattedName = $name->getUnqualifiedName()->getValue();
        $qualifier     = $name->getQualifier();

        if ($qualifier !== null) {
            $formattedName = $qualifier->getValue() . '.' . $formattedName;
        }

        return $formattedName;
    }
}
