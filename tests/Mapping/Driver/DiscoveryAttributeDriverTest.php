<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Mapping\Driver;

use Doctrine\Bundle\DoctrineBundle\Mapping\Driver\DiscoveryAttributeDriver;
use Doctrine\Bundle\DoctrineBundle\Tests\Mapping\Driver\Fixtures\EntityFixture;
use Doctrine\Bundle\DoctrineBundle\Tests\Mapping\Driver\Fixtures\MappedSuperclassFixture;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\Driver\ClassNames;
use PHPUnit\Framework\TestCase;
use stdClass;

use function class_exists;

class DiscoveryAttributeDriverTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(AttributeDriver::class)) {
            self::markTestSkipped('This test requires ORM.');
        }
    }

    public function testReturnsFalseForClassesInTheLocator(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([EntityFixture::class]));

        self::assertFalse($driver->isTransient(EntityFixture::class));
    }

    public function testReturnsTrueForUnlistedEntityClasses(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([EntityFixture::class]));

        self::assertTrue($driver->isTransient(stdClass::class));
    }

    public function testReturnsFalseForMappedSuperclassesOutsideTheLocator(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([EntityFixture::class]));

        self::assertFalse($driver->isTransient(MappedSuperclassFixture::class));
    }

    public function testReturnsTheLocatorClasses(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([EntityFixture::class]));

        self::assertSame([EntityFixture::class], $driver->getAllClassNames());
    }
}
