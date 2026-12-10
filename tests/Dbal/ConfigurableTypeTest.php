<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Dbal;

use Doctrine\Bundle\DoctrineBundle\Dbal\ConfigurableTypeProvider;
use Doctrine\Bundle\DoctrineBundle\Dbal\Exception\MissingColumnOptions;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType\LabelledEntity;
use Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType\PrefixCodec;
use Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType\PrefixedType;
use Doctrine\Bundle\DoctrineBundle\Tests\TestCaseAllPublicCompilerPass;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Internal\TypeProviderLocator;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Symfony\Component\HttpKernel\Kernel;

use function class_exists;
use function interface_exists;
use function md5;
use function method_exists;
use function set_exception_handler;
use function sys_get_temp_dir;

class ConfigurableTypeTest extends TestCase
{
    private ConfigurableTypeTestKernel $kernel;

    /** @var callable|null */
    private $exceptionHandler;

    protected function setUp(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType (kept for DBAL < 4.6 compatibility) */
        if (! interface_exists(EntityManagerInterface::class) || ! class_exists(TypeProviderLocator::class) || ! method_exists(DbalConfiguration::class, 'setTypeProvider')) {
            self::markTestSkipped('Types that take column options require doctrine/orm 3.8 and doctrine/dbal 4.6.');
        }

        $this->exceptionHandler = set_exception_handler(null);

        $this->kernel = new ConfigurableTypeTestKernel();
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        if (! isset($this->kernel)) {
            return;
        }

        $this->kernel->shutdown();
        // The kernel registers Symfony's debug exception handler on boot but does not restore it
        set_exception_handler($this->exceptionHandler);
    }

    public function testEachColumnGetsTheTypeConfiguredWithItsOptions(): void
    {
        $em       = $this->getEntityManager();
        $metadata = $em->getClassMetadata(LabelledEntity::class);

        self::assertSame('prefixed{"prefix":"user"}', $metadata->getTypeOfField('owner'));
        // Sorted, and without the options of the schema
        self::assertSame('prefixed{"prefix":"group","separator":"/"}', $metadata->getTypeOfField('team'));

        $typeProvider = $em->getConnection()->getConfiguration()->getTypeProvider();
        self::assertInstanceOf(ConfigurableTypeProvider::class, $typeProvider);

        $ownerType = $typeProvider->get('prefixed{"prefix":"user"}');
        self::assertInstanceOf(PrefixedType::class, $ownerType);
        self::assertSame('user', $ownerType->prefix);
        self::assertSame(':', $ownerType->separator);
        self::assertInstanceOf(PrefixCodec::class, $ownerType->codec);
        self::assertSame($ownerType, $typeProvider->get('prefixed{"prefix":"user"}'));

        $teamType = $typeProvider->get('prefixed{"prefix":"group","separator":"/"}');
        self::assertInstanceOf(PrefixedType::class, $teamType);
        self::assertSame('/', $teamType->separator);
        self::assertSame($ownerType->codec, $teamType->codec);
    }

    public function testRoundTrip(): void
    {
        $em = $this->getEntityManager();
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(LabelledEntity::class)]);

        $entity        = new LabelledEntity();
        $entity->owner = 'alice';
        $entity->team  = 'admins';
        $em->persist($entity);
        $em->flush();
        $em->clear();

        self::assertSame(
            ['owner' => 'user:alice', 'team' => 'group/admins'],
            $em->getConnection()->fetchAssociative('SELECT owner, team FROM LabelledEntity'),
        );

        $found = $em->find(LabelledEntity::class, 1);
        self::assertInstanceOf(LabelledEntity::class, $found);
        self::assertSame('alice', $found->owner);
        self::assertSame('admins', $found->team);

        // getScalarResult() would not convert the value, whatever its type
        self::assertSame(
            [['owner' => 'alice']],
            $em->createQuery('SELECT e.owner FROM ' . LabelledEntity::class . ' e')->getResult(),
        );
    }

    public function testTheTypeHasNoInstanceOfItsOwn(): void
    {
        self::assertFalse($this->kernel->getContainer()->has(PrefixedType::class));

        $typeProvider = $this->getEntityManager()->getConnection()->getConfiguration()->getTypeProvider();
        self::assertFalse($typeProvider->has('prefixed'));

        $this->expectException(MissingColumnOptions::class);
        $this->expectExceptionMessage('The DBAL type "prefixed" takes column options, so it has no instance of its own: use the type of a mapped field instead, as given by ClassMetadata::getTypeOfField().');

        $typeProvider->get('prefixed');
    }

    public function testARequiredColumnOptionMustBeSet(): void
    {
        $typeProvider = $this->getEntityManager()->getConnection()->getConfiguration()->getTypeProvider();
        self::assertInstanceOf(ConfigurableTypeProvider::class, $typeProvider);

        $this->expectException(MissingColumnOptions::class);
        $this->expectExceptionMessage('The column App\Entity::$field has no "prefix" option, which its DBAL type "prefixed" requires.');

        $typeProvider->getConfiguredTypeName('prefixed', ['separator' => '/'], 'App\Entity::$field');
    }

    private function getEntityManager(): EntityManagerInterface
    {
        $em = $this->kernel->getContainer()->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}

class ConfigurableTypeTestKernel extends Kernel
{
    public function __construct()
    {
        parent::__construct('test', true);
    }

    /** @return iterable<Bundle> */
    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new DoctrineBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'F00',
                'http_method_override' => false,
                'php_errors' => ['log' => true],
                'handle_all_throwables' => true,
            ]);
            $container->loadFromExtension('doctrine', [
                'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true],
                'orm' => [
                    'mappings' => [
                        'ConfigurableType' => [
                            'type' => 'attribute',
                            'dir' => __DIR__ . '/Fixtures/ConfigurableType',
                            'prefix' => 'Doctrine\Bundle\DoctrineBundle\Tests\Dbal\Fixtures\ConfigurableType',
                            'is_bundle' => false,
                        ],
                    ],
                ],
            ]);
            $container->register(PrefixCodec::class);
            $container->register(PrefixedType::class)
                ->setAutowired(true)
                ->setAutoconfigured(true);
            $container->register('logger', NullLogger::class);
            $container->getCompilerPassConfig()->addPass(new TestCaseAllPublicCompilerPass());
        });
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir() . '/sf_kernel_' . md5(static::class);
    }
}
