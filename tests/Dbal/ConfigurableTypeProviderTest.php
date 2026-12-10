<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Dbal;

use Doctrine\Bundle\DoctrineBundle\Dbal\ConfigurableTypeFactory;
use Doctrine\Bundle\DoctrineBundle\Dbal\ConfigurableTypeProvider;
use Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType\PrefixCodec;
use Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType\PrefixedType;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Types\Exception\UnknownColumnType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\TypeRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

use function iterator_to_array;
use function method_exists;

class ConfigurableTypeProviderTest extends TestCase
{
    private ConfigurableTypeProvider $provider;

    protected function setUp(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType (kept for DBAL < 4.6 compatibility) */
        if (! method_exists(DbalConfiguration::class, 'setTypeProvider')) {
            self::markTestSkipped('This test requires DBAL >= 4.6 with type provider support.');
        }

        $factory = new ConfigurableTypeFactory(PrefixedType::class, ['codec' => new PrefixCodec()]);

        $this->provider = new ConfigurableTypeProvider(
            new TypeRegistry(['integer' => new IntegerType()]),
            new ServiceLocator(['prefixed' => static fn (): ConfigurableTypeFactory => $factory]),
            ['prefixed' => ['prefix' => true, 'separator' => false]],
        );
    }

    public function testTheSameOptionsGiveTheSameName(): void
    {
        self::assertSame(
            'prefixed{"prefix":"user","separator":"/"}',
            $this->provider->getConfiguredTypeName('prefixed', ['separator' => '/', 'prefix' => 'user', 'default' => 'x'], 'App\Entity::$field'),
        );
        self::assertSame(
            'prefixed{"prefix":"user","separator":"/"}',
            $this->provider->getConfiguredTypeName('prefixed', ['prefix' => 'user', 'separator' => '/'], 'App\Entity::$field'),
        );
    }

    public function testCreatesOneInstancePerName(): void
    {
        $user = $this->provider->get('prefixed{"prefix":"user"}');

        self::assertInstanceOf(PrefixedType::class, $user);
        self::assertSame('user', $user->prefix);
        self::assertSame($user, $this->provider->get('prefixed{"prefix":"user"}'));
        self::assertNotSame($user, $this->provider->get('prefixed{"prefix":"group"}'));
        self::assertTrue($this->provider->has('prefixed{"prefix":"admin"}'));
    }

    public function testListsTheInstancesCreatedSoFar(): void
    {
        $user = $this->provider->get('prefixed{"prefix":"user"}');

        $types = iterator_to_array($this->provider);

        self::assertInstanceOf(IntegerType::class, $types['integer']);
        self::assertSame($user, $types['prefixed{"prefix":"user"}']);
        self::assertArrayNotHasKey('prefixed{"prefix":"group"}', $types);
    }

    public function testFallsBackToTheOtherTypes(): void
    {
        self::assertInstanceOf(IntegerType::class, $this->provider->get('integer'));
        self::assertFalse($this->provider->has('prefixed{oops'));

        $this->expectException(UnknownColumnType::class);

        $this->provider->get('prefixed{oops');
    }
}
