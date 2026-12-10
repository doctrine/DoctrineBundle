<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType;

use function strlen;
use function substr;

final class PrefixCodec
{
    public function encode(string $prefix, string $separator, string $value): string
    {
        return $prefix . $separator . $value;
    }

    public function decode(string $prefix, string $separator, string $value): string
    {
        return substr($value, strlen($prefix . $separator));
    }
}
