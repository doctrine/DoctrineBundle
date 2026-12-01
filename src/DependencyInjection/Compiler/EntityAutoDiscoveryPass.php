<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_keys;
use function assert;
use function method_exists;

final class EntityAutoDiscoveryPass implements CompilerPassInterface
{
    public const string TAG = 'doctrine.orm.auto_discover_class_locator';

    public function process(ContainerBuilder $container): void
    {
        // findTaggedResourceIds() was added in symfony/dependency-injection 7.3.
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists($container, 'findTaggedResourceIds')) {
            return;
        }

        $classes = [];
        // The second argument is ignored before Symfony 8.0. The tag is always
        // consumed, even without locator, so that UnusedTagsPass does not report
        // it when the auto-discovery option is not enabled.
        foreach ($container->findTaggedResourceIds('doctrine.orm.entity', false) as $id => $tags) {
            $class = $container->getDefinition($id)->getClass();
            assert($class !== null);

            $classes[$class] = true;
        }

        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $locatorId) {
            $container->getDefinition($locatorId)->replaceArgument(0, array_keys($classes));
        }
    }
}
