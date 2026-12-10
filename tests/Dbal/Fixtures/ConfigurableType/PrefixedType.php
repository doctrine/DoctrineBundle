<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDbalType;
use Doctrine\Bundle\DoctrineBundle\Attribute\ColumnOption;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

#[AsDbalType(name: 'prefixed')]
final class PrefixedType extends StringType
{
    public function __construct(
        // A column option before an autowired argument: both are passed by name
        #[ColumnOption]
        public readonly string $prefix,
        public readonly PrefixCodec $codec,
        #[ColumnOption]
        public readonly string $separator = ':',
    ) {
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): string|null
    {
        return $value === null ? null : $this->codec->encode($this->prefix, $this->separator, $value);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): string|null
    {
        return $value === null ? null : $this->codec->decode($this->prefix, $this->separator, $value);
    }
}
