<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\DependencyInjection\Compiler;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\EntityAutoDiscoveryPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;

use function method_exists;
use function sprintf;

class EntityAutoDiscoveryPassTest extends TestCase
{
    public function testPopulatesAutoDiscoverLocatorsWithTaggedEntityClasses(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('default');
        $this->addEntity($container, 'App\Entity\Book');
        $this->addEntity($container, 'App\Entity\AbstractContent');

        (new EntityAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Entity\Book', 'App\Entity\AbstractContent'],
            $container->getDefinition('doctrine.orm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testIgnoresExcludedClassesWithoutTheEntityTag(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('default');

        $stub = new Definition('App\Entity\Legacy');
        $stub->addTag('container.excluded');
        $container->setDefinition('App\Entity\Legacy', $stub);

        (new EntityAutoDiscoveryPass())->process($container);

        self::assertSame(
            [],
            $container->getDefinition('doctrine.orm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testExcludesClassesMappedByAnotherEntityManager(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('default');
        $container->setParameter('doctrine.entity_managers', [
            'default' => 'doctrine.orm.default_entity_manager',
            'reporting' => 'doctrine.orm.reporting_entity_manager',
        ]);

        $reportingChain = new Definition();
        $reportingChain->addMethodCall('addDriver', [new Definition(), 'App\\Reporting\\']);
        $container->setDefinition('doctrine.orm.reporting_metadata_driver', $reportingChain);
        $container->setDefinition('doctrine.orm.default_metadata_driver', new Definition());

        $this->addEntity($container, 'App\Entity\Book');
        $this->addEntity($container, 'App\Reporting\Report');

        (new EntityAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Entity\Book'],
            $container->getDefinition('doctrine.orm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testFiltersClassesWithTheDiscoveryMappingPrefixes(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('legacy', ['App\\Legacy\\']);
        $this->addEntity($container, 'App\Legacy\Book');
        $this->addEntity($container, 'App\Other\Thing');

        (new EntityAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Legacy\Book'],
            $container->getDefinition('doctrine.orm.legacy_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testRejectsIdenticalDiscoveryPrefixes(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('legacy', ['App\\Legacy\\']);
        $this->addLocator($container, 'reporting', ['App\\Legacy\\']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/already mapped by the "legacy" entity manager/');

        (new EntityAutoDiscoveryPass())->process($container);
    }

    public function testRejectsDiscoveryPrefixNestedInForeignExplicitPrefix(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('legacy', ['App\\Legacy\\']);
        $container->setParameter('doctrine.entity_managers', [
            'legacy' => 'doctrine.orm.legacy_entity_manager',
            'main' => 'doctrine.orm.main_entity_manager',
        ]);

        $mainChain = new Definition();
        $mainChain->addMethodCall('addDriver', [new Definition(), 'App\\']);
        $container->setDefinition('doctrine.orm.main_metadata_driver', $mainChain);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/is nested in the "App\\\\" prefix of the "main" entity manager/');

        (new EntityAutoDiscoveryPass())->process($container);
    }

    public function testRejectsSeveralCatchAllManagers(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('em1');
        $this->addLocator($container, 'em2');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('without a discovery prefix on more than one manager (found in "em1", "em2")');

        (new EntityAutoDiscoveryPass())->process($container);
    }

    public function testNoOpWithoutAutoDiscoverLocators(): void
    {
        $container = new ContainerBuilder();
        $this->addEntity($container, 'App\Entity\Book');

        (new EntityAutoDiscoveryPass())->process($container);

        self::assertTrue($container->hasDefinition('App\Entity\Book'));
    }

    public function testConsumesTheEntityTagWithoutAutoDiscoverLocators(): void
    {
        $this->requireResourceTags();

        $container = new ContainerBuilder();
        $this->addEntity($container, 'App\Entity\Book');

        (new EntityAutoDiscoveryPass())->process($container);

        self::assertNotContains('doctrine.orm.entity', $container->findUnusedTags());
    }

    /** @param list<string> $prefixes */
    private function addLocator(ContainerBuilder $container, string $managerName, array $prefixes = []): void
    {
        $locator = new Definition('ClassNames', [[]]);
        $locator->addTag(EntityAutoDiscoveryPass::TAG, [
            'entity_manager' => $managerName,
            'prefixes' => $prefixes,
        ]);
        $container->setDefinition(sprintf('doctrine.orm.%s_auto_discover_class_locator', $managerName), $locator);
    }

    /** @param list<string> $prefixes */
    private function createContainerWithLocator(string $managerName, array $prefixes = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $this->addLocator($container, $managerName, $prefixes);

        return $container;
    }

    private function addEntity(ContainerBuilder $container, string $class): void
    {
        $stub = new Definition($class);
        $stub->addTag('container.excluded');
        $stub->addTag('doctrine.orm.entity');
        $container->setDefinition($class, $stub);
    }

    private function requireResourceTags(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            return;
        }

        self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
    }
}
