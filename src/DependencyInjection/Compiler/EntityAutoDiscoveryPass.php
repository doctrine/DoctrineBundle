<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

use function array_filter;
use function array_keys;
use function array_values;
use function assert;
use function count;
use function implode;
use function is_array;
use function is_string;
use function method_exists;
use function sprintf;
use function str_starts_with;
use function strlen;
use function uksort;

/**
 * Fills the ClassNames locators of the auto-discovery metadata drivers with the
 * entity classes owned by each entity manager, and excludes the classes
 * explicitly mapped by another manager.
 *
 * @internal
 */
final class EntityAutoDiscoveryPass implements CompilerPassInterface
{
    public const string TAG = 'doctrine.orm.auto_discover_class_locator';

    private const string ENTITY_TAG = 'doctrine.orm.entity';

    public function process(ContainerBuilder $container): void
    {
        // findTaggedResourceIds() was added in symfony/dependency-injection 7.3.
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists($container, 'findTaggedResourceIds')) {
            return;
        }

        $classes = [];
        // The second argument is ignored before Symfony 8.0, where abstract
        // resources are returned anyway.
        // The tag is always consumed, even without locator, so that UnusedTagsPass
        // does not report it when the auto-discovery option is not enabled.
        foreach ($container->findTaggedResourceIds(self::ENTITY_TAG, false) as $id => $tags) {
            $class = $container->getDefinition($id)->getClass();
            assert($class !== null);

            $classes[] = $class;
        }

        $locators = [];
        foreach ($container->findTaggedServiceIds(self::TAG) as $locatorId => $tags) {
            $attributes  = $tags[0] ?? [];
            $managerName = $attributes['entity_manager'] ?? null;
            $prefixes    = $attributes['prefixes'] ?? [];

            if (! is_string($managerName) || ! is_array($prefixes)) {
                continue;
            }

            $locators[$locatorId] = [
                'manager' => $managerName,
                'prefixes' => array_values(array_filter($prefixes, static fn (mixed $prefix): bool => is_string($prefix))),
            ];
        }

        $explicitPrefixes = $this->getExplicitMappingPrefixes($container);

        $ownerByPrefix = [];
        foreach ($explicitPrefixes as $managerName => $prefixes) {
            foreach ($prefixes as $prefix) {
                $ownerByPrefix[$prefix] ??= $managerName;
            }
        }

        foreach ($locators as $locator) {
            foreach ($locator['prefixes'] as $prefix) {
                if (isset($ownerByPrefix[$prefix]) && $ownerByPrefix[$prefix] !== $locator['manager']) {
                    throw new LogicException(sprintf('The discovery prefix "%s" of the "%s" entity manager is already mapped by the "%s" entity manager.', $prefix, $locator['manager'], $ownerByPrefix[$prefix]));
                }

                foreach ($explicitPrefixes as $otherManager => $otherPrefixes) {
                    if ($otherManager === $locator['manager']) {
                        continue;
                    }

                    foreach ($otherPrefixes as $otherPrefix) {
                        if (str_starts_with($prefix, $otherPrefix)) {
                            throw new LogicException(sprintf('The discovery prefix "%s" of the "%s" entity manager is nested in the "%s" prefix of the "%s" entity manager.', $prefix, $locator['manager'], $otherPrefix, $otherManager));
                        }
                    }
                }

                $ownerByPrefix[$prefix] = $locator['manager'];
            }
        }

        $catchAllManagers = [];
        foreach ($locators as $locator) {
            if ($locator['prefixes'] !== []) {
                continue;
            }

            $catchAllManagers[] = $locator['manager'];
        }

        if (count($catchAllManagers) > 1) {
            throw new LogicException(sprintf('You cannot enable "auto_discover_entities" without a discovery prefix on more than one manager (found in "%s").', implode('", "', $catchAllManagers)));
        }

        foreach ($locators as $locatorId => $locator) {
            $ownership = [];
            foreach ($ownerByPrefix as $prefix => $owner) {
                $ownership[$prefix] = $owner === $locator['manager'];
            }

            uksort($ownership, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

            $catchAll = $locator['prefixes'] === [];

            $container->getDefinition($locatorId)->replaceArgument(0, array_values(array_filter(
                $classes,
                static fn (string $class): bool => self::isOwned($class, $ownership, $catchAll),
            )));
        }
    }

    /** @return array<string, list<string>> The explicit mapping prefixes of each entity manager. */
    private function getExplicitMappingPrefixes(ContainerBuilder $container): array
    {
        if (! $container->hasParameter('doctrine.entity_managers')) {
            return [];
        }

        /** @var array<string, string> $managers */
        $managers = $container->getParameter('doctrine.entity_managers');

        $prefixesByManager = [];
        foreach (array_keys($managers) as $name) {
            $chainId = sprintf('doctrine.orm.%s_metadata_driver', $name);
            if (! $container->hasDefinition($chainId)) {
                continue;
            }

            foreach ($container->getDefinition($chainId)->getMethodCalls() as [$method, $arguments]) {
                $prefix = $arguments[1] ?? null;
                if ($method !== 'addDriver' || ! is_string($prefix)) {
                    continue;
                }

                $prefix = $container->getParameterBag()->resolveValue($prefix);
                if (! is_string($prefix) || $prefix === '') {
                    continue;
                }

                $prefixesByManager[$name][] = $prefix;
            }
        }

        return $prefixesByManager;
    }

    /** @param array<string, bool> $ownership */
    private static function isOwned(string $class, array $ownership, bool $catchAll): bool
    {
        foreach ($ownership as $prefix => $owned) {
            if (str_starts_with($class, $prefix)) {
                return $owned;
            }
        }

        return $catchAll;
    }
}
