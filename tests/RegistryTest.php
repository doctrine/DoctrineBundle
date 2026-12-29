<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests;

use Closure;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\Bundle\DoctrineBundle\Tests\DependencyInjection\Fixtures\TestEntityManagerDecorator;
use Doctrine\Bundle\DoctrineBundle\Tests\DependencyInjection\Fixtures\TestKernel;
use Doctrine\Bundle\DoctrineBundle\Tests\DependencyInjection\TestFilter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;
use Fixtures\Bundles\RepositoryServiceBundle\Entity\TestCustomClassRepoEntity;
use Fixtures\Bundles\RepositoryServiceBundle\Repository\TestCustomClassRepoRepository;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhp;
use ProxyManager\Proxy\ProxyInterface;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\VarExporter\LazyObjectInterface;

use function array_keys;
use function assert;
use function interface_exists;
use function restore_exception_handler;

use const PHP_VERSION_ID;

class RegistryTest extends TestCase
{
    public function testGetDefaultConnectionName(): void
    {
        $registry = new Registry(new Container(), [], [], 'default', 'default');

        $this->assertEquals('default', $registry->getDefaultConnectionName());
    }

    public function testGetDefaultEntityManagerName(): void
    {
        $registry = new Registry(new Container(), [], [], 'default', 'default');

        $this->assertEquals('default', $registry->getDefaultManagerName());
    }

    public function testGetDefaultConnection(): void
    {
        $conn      = $this->createStub(Connection::class);
        $container = new Container();
        $container->set('doctrine.dbal.default_connection', $conn);

        $registry = new Registry($container, ['default' => 'doctrine.dbal.default_connection'], [], 'default', 'default');

        $this->assertSame($conn, $registry->getConnection());
    }

    public function testGetConnection(): void
    {
        $conn      = $this->createStub(Connection::class);
        $container = new Container();
        $container->set('doctrine.dbal.default_connection', $conn);

        $registry = new Registry($container, ['default' => 'doctrine.dbal.default_connection'], [], 'default', 'default');

        $this->assertSame($conn, $registry->getConnection('default'));
    }

    public function testGetUnknownConnection(): void
    {
        $registry = new Registry(new Container(), [], [], 'default', 'default');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Doctrine ORM Connection named "default" does not exist.');
        $registry->getConnection('default');
    }

    public function testGetConnectionNames(): void
    {
        $registry = new Registry(new Container(), ['default' => 'doctrine.dbal.default_connection'], [], 'default', 'default');

        $this->assertEquals(['default' => 'doctrine.dbal.default_connection'], $registry->getConnectionNames());
    }

    public function testGetDefaultEntityManager(): void
    {
        $em        = $this->createStub(ObjectManager::class);
        $container = new Container();
        $container->set('doctrine.orm.default_entity_manager', $em);

        $registry = new Registry($container, [], ['default' => 'doctrine.orm.default_entity_manager'], 'default', 'default');

        $this->assertSame($em, $registry->getManager());
    }

    public function testGetEntityManager(): void
    {
        $em        = $this->createStub(ObjectManager::class);
        $container = new Container();
        $container->set('doctrine.orm.default_entity_manager', $em);

        $registry = new Registry($container, [], ['default' => 'doctrine.orm.default_entity_manager'], 'default', 'default');

        $this->assertSame($em, $registry->getManager('default'));
    }

    public function testGetUnknownEntityManager(): void
    {
        $registry = new Registry(new Container(), [], [], 'default', 'default');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Doctrine ORM Manager named "default" does not exist.',
        );
        $registry->getManager('default');
    }

    public function testResetUnknownEntityManager(): void
    {
        $registry = new Registry(new Container(), [], [], 'default', 'default');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Doctrine ORM Manager named "default" does not exist.',
        );
        $registry->resetManager('default');
    }

    #[IgnoreDeprecations]
    #[RequiresPhp('<8.4.0')]
    public function testReset(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $noProxyManager = $this->getMockBuilder(EntityManagerInterface::class)->getMock();
        $noProxyManager->expects($this->once())
            ->method('clear');

        $proxyManager = $this->createMock(LazyLoadingEntityManagerInterface::class);
        $proxyManager->expects($this->once())
            ->method('setProxyInitializer')
            ->with($this->isInstanceOf(Closure::class));

        $container = new Container();
        $container->set('doctrine.orm.noproxy_entity_manager', $noProxyManager);
        $container->set('doctrine.orm.proxy_entity_manager', $proxyManager);

        $entityManagers = [
            'uninitialized' => 'doctrine.orm.uninitialized_entity_manager',
            'noproxy' => 'doctrine.orm.noproxy_entity_manager',
            'proxy' => 'doctrine.orm.proxy_entity_manager',
        ];

        $registry = new Registry($container, [], $entityManagers, 'default', 'default');
        $registry->reset();
    }

    #[RequiresPhp('>= 8.4.0')]
    public function testResetLazyObject(): void
    {
        if (! interface_exists(EntityManagerInterface::class) || ! interface_exists(LazyObjectInterface::class)) {
            self::markTestSkipped('This test requires ORM and VarExporter 6.2+');
        }

        $ghostManager = $this->createMock(LazyObjectEntityManagerInterface::class);
        $ghostManager->expects($this->once())->method('resetLazyObject')->willReturn(true);

        $container = new Container();
        $container->set('doctrine.orm.ghost_entity_manager', $ghostManager);

        $entityManagers = [
            'uninitialized' => 'doctrine.orm.uninitialized_entity_manager',
            'ghost' => 'doctrine.orm.ghost_entity_manager',
        ];

        (new Registry($container, [], $entityManagers, 'default', 'default'))->reset();
    }

    public function testIdentityMapsStayConsistentAfterReset(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $kernel = new TestKernel();
        $kernel->boot();

        $container     = $kernel->getContainer();
        $registry      = $container->get('doctrine');
        $entityManager = $container->get('doctrine.orm.default_entity_manager');

        if (PHP_VERSION_ID < 80400) {
            $this->assertInstanceOf(interface_exists(LazyObjectInterface::class) ? LazyObjectInterface::class : ProxyInterface::class, $entityManager);
        }

        assert($entityManager instanceof EntityManagerInterface);
        assert($registry instanceof Registry);

        $repository = $entityManager->getRepository(TestCustomClassRepoEntity::class);
        assert($repository instanceof TestCustomClassRepoRepository);

        $entity = new TestCustomClassRepoEntity();
        $repository->getEntityManager()->persist($entity);

        $this->assertTrue($entityManager->getUnitOfWork()->isEntityScheduled($entity));
        $this->assertTrue($repository->getEntityManager()->getUnitOfWork()->isEntityScheduled($entity));

        $registry->reset();

        $this->assertFalse($entityManager->getUnitOfWork()->isEntityScheduled($entity));
        $this->assertFalse($repository->getEntityManager()->getUnitOfWork()->isEntityScheduled($entity));

        $entityManager->flush();

        restore_exception_handler();
    }

    /** @param Closure(Registry): ObjectManager $reset */
    #[DataProvider('resetProvider')]
    public function testResetClosedDecoratedEntityManager(Closure $reset): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $kernel = $this->createKernelWithDecoratedEntityManager();
        $kernel->boot();

        $registry = $kernel->getContainer()->get('doctrine');
        assert($registry instanceof Registry);

        $entityManager = $registry->getManager();
        $this->assertInstanceOf(TestEntityManagerDecorator::class, $entityManager);

        $entityManager->close();

        $this->assertSame($entityManager, $reset($registry));
        $this->assertTrue($entityManager->isOpen());

        restore_exception_handler();
    }

    /** @return array<string, array{Closure(Registry): ObjectManager}> */
    public static function resetProvider(): array
    {
        return [
            'resetManager()' => [static fn (Registry $registry): ObjectManager => $registry->resetManager()],
            'kernel.reset' => [
                static function (Registry $registry): ObjectManager {
                    $registry->reset();

                    return $registry->getManager();
                },
            ],
        ];
    }

    #[RequiresPhp('>= 8.4.0')]
    public function testResetClearsDecoratedEntityManagerWhoseInnerManagerIsUnused(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        // A decorator can work on another entity manager than the one it decorates, which then stays uninitialized
        $decorator = $this->createMock(EntityManagerInterface::class);
        $decorator->method('isOpen')->willReturn(true);
        $decorator->expects($this->once())->method('clear');

        $innerManager = (new ReflectionClass(EntityManager::class))->newLazyGhost(static function (): void {
        });

        $container = new Container();
        $container->set('doctrine.orm.default_entity_manager', $decorator);
        $container->set('decorator.inner', $innerManager);

        $registry = new Registry($container, [], ['default' => 'doctrine.orm.default_entity_manager'], 'default', 'default', ['doctrine.orm.default_entity_manager' => 'decorator.inner']);
        $registry->reset();
    }

    public function testResetRestoresTheConfiguredFilters(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $container = self::bootKernel([
            'filters' => [
                'enabled_filter' => ['class' => TestFilter::class, 'enabled' => true, 'parameters' => ['tenant' => 'a']],
                'disabled_filter' => ['class' => TestFilter::class],
            ],
        ]);
        $registry  = $container->get('doctrine');
        $filters   = $container->get('doctrine.orm.default_entity_manager')->getFilters();

        $filters->disable('enabled_filter');
        $filters->enable('disabled_filter');

        $registry->reset();

        $this->assertTrue($filters->isEnabled('enabled_filter'));
        $this->assertFalse($filters->isEnabled('disabled_filter'));

        $filters->getFilter('enabled_filter')->setParameter('tenant', 'b');

        $registry->reset();

        $this->assertSame("'a'", $filters->getFilter('enabled_filter')->getParameter('tenant'));

        restore_exception_handler();
    }

    public function testResetDropsSuspendedFilters(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $container = self::bootKernel([
            'filters' => [
                'enabled_filter' => ['class' => TestFilter::class, 'enabled' => true],
                'disabled_filter' => ['class' => TestFilter::class],
            ],
        ]);
        $registry  = $container->get('doctrine');
        $filters   = $container->get('doctrine.orm.default_entity_manager')->getFilters();

        $filters->suspend('enabled_filter');
        $filters->enable('disabled_filter');
        $filters->suspend('disabled_filter');

        $registry->reset();

        $this->assertSame([], $filters->getSuspendedFilters());
        $this->assertSame(['enabled_filter'], array_keys($filters->getEnabledFilters()));

        restore_exception_handler();
    }

    public function testResetRestoresTheConfiguredFiltersOfEachManager(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $mappings  = [
            'RepositoryServiceBundle' => [
                'type' => 'attribute',
                'dir' => __DIR__ . '/DependencyInjection/Fixtures/Bundles/RepositoryServiceBundle/Entity',
                'prefix' => 'Fixtures\Bundles\RepositoryServiceBundle\Entity',
            ],
        ];
        $container = self::bootKernel([
            'default_entity_manager' => 'first',
            'entity_managers' => [
                'first' => [
                    'connection' => 'default',
                    'mappings' => $mappings,
                    'filters' => [
                        'first_filter' => ['class' => TestFilter::class, 'enabled' => true],
                        'second_filter' => ['class' => TestFilter::class],
                    ],
                ],
                'second' => [
                    'connection' => 'default',
                    'mappings' => $mappings,
                    'filters' => [
                        'first_filter' => ['class' => TestFilter::class],
                        'second_filter' => ['class' => TestFilter::class, 'enabled' => true],
                    ],
                ],
            ],
        ]);
        $registry  = $container->get('doctrine');
        $first     = $container->get('doctrine.orm.first_entity_manager');
        $second    = $container->get('doctrine.orm.second_entity_manager');
        assert($first instanceof EntityManagerInterface && $second instanceof EntityManagerInterface);

        $first  = $first->getFilters();
        $second = $second->getFilters();

        $this->assertSame(['first_filter'], array_keys($first->getEnabledFilters()));
        $this->assertSame(['second_filter'], array_keys($second->getEnabledFilters()));

        $first->disable('first_filter');
        $first->enable('second_filter');
        $second->disable('second_filter');
        $second->enable('first_filter');

        $registry->reset();

        $this->assertSame(['first_filter'], array_keys($first->getEnabledFilters()));
        $this->assertSame(['second_filter'], array_keys($second->getEnabledFilters()));

        restore_exception_handler();
    }

    public function testResetRestoresTheConfiguredFiltersOfADecoratedEntityManager(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $kernel = $this->createKernelWithDecoratedEntityManager([
            'filters' => [
                'enabled_filter' => ['class' => TestFilter::class, 'enabled' => true],
                'disabled_filter' => ['class' => TestFilter::class],
            ],
        ]);
        $kernel->boot();

        $registry = $kernel->getContainer()->get('doctrine');
        assert($registry instanceof Registry);

        $entityManager = $registry->getManager();
        $this->assertInstanceOf(TestEntityManagerDecorator::class, $entityManager);

        $filters = $entityManager->getFilters();
        $filters->disable('enabled_filter');
        $filters->enable('disabled_filter');

        $registry->reset();

        $this->assertSame(['enabled_filter'], array_keys($filters->getEnabledFilters()));

        restore_exception_handler();
    }

    public function testResetDoesNotCreateAFilterCollectionWithoutFilters(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $container     = self::bootKernel([]);
        $entityManager = $container->get('doctrine.orm.default_entity_manager');

        $this->assertFalse($entityManager->hasFilters());

        $container->get('doctrine')->reset();

        $this->assertFalse($entityManager->hasFilters());

        restore_exception_handler();
    }

    public function testResetKeepsAnEntityManagerWhoseConfiguratorCannotResetFilters(): void
    {
        if (! interface_exists(EntityManagerInterface::class)) {
            self::markTestSkipped('This test requires ORM');
        }

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('isOpen')->willReturn(true);
        $manager->expects($this->once())->method('clear');
        $manager->expects($this->never())->method('getFilters');

        $configurator = new class () {
            public function configure(EntityManagerInterface $entityManager): void
            {
            }
        };

        $container = new Container();
        $container->set('doctrine.orm.default_entity_manager', $manager);

        $registry = new Registry(
            $container,
            [],
            ['default' => 'doctrine.orm.default_entity_manager'],
            'default',
            'default',
            [],
            new ServiceLocator(['default' => static fn (): object => $configurator]),
        );
        $registry->reset();
    }

    /** @param array<string, mixed> $orm */
    private function createKernelWithDecoratedEntityManager(array $orm = []): TestKernel
    {
        return new class ($orm) extends TestKernel {
            /** @param array<string, mixed> $orm */
            public function __construct(private array $orm)
            {
                parent::__construct();
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                parent::registerContainerConfiguration($loader);

                $loader->load(function (ContainerBuilder $container): void {
                    if ($this->orm !== []) {
                        $container->loadFromExtension('doctrine', ['orm' => $this->orm]);
                    }

                    $container->register(TestEntityManagerDecorator::class, TestEntityManagerDecorator::class)
                        ->setDecoratedService('doctrine.orm.default_entity_manager')
                        ->setArguments([new Reference('.inner')]);
                });
            }
        };
    }

    /** @param array<string, mixed> $orm */
    private static function bootKernel(array $orm): ContainerInterface
    {
        $kernel = new class ($orm) extends TestKernel {
            /** @param array<string, mixed> $orm */
            public function __construct(private array $orm)
            {
                parent::__construct();
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                parent::registerContainerConfiguration($loader);

                $loader->load(function (ContainerBuilder $container): void {
                    $container->loadFromExtension('doctrine', ['orm' => $this->orm]);
                });
            }
        };
        $kernel->boot();

        return $kernel->getContainer();
    }
}
