<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDbalType;
use Doctrine\Bundle\DoctrineBundle\Attribute\ColumnOption;
use Doctrine\Bundle\DoctrineBundle\Dbal\ConfigurableTypeFactory;
use Doctrine\Bundle\DoctrineBundle\Dbal\ConfigurableTypeProvider;
use Doctrine\Bundle\DoctrineBundle\Dbal\TypeProviderGlobalFallback;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Internal\TypeProviderLocator;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\DependencyInjection\Reference;

use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function class_exists;
use function interface_exists;
use function is_string;
use function is_subclass_of;
use function iterator_to_array;
use function method_exists;
use function sprintf;
use function str_starts_with;

/** @internal */
final class RegisterDbalTypePass implements CompilerPassInterface
{
    private const string TAG = 'doctrine.dbal.type';

    public const string CONFIGURABLE_TYPE_FACTORY_TAG = 'doctrine.dbal.configurable_type_factory';

    /** @param ReflectionClass<*> $reflector */
    public static function autoconfigureFromAttribute(ChildDefinition $definition, AsDbalType $type, ReflectionClass $reflector): void
    {
        $definition->addTag(self::TAG, [
            'type_name' => $type->name ?? $reflector->name,
            'connection' => $type->connection,
        ]);
    }

    public function process(ContainerBuilder $container): void
    {
        // Per-connection type providers require DBAL >= 4.6.
        /** @phpstan-ignore function.alreadyNarrowedType (kept for DBAL < 4.6 compatibility) */
        if (method_exists(DbalConfiguration::class, 'setTypeProvider')) {
            $this->registerInTypeRegistry($container);
            // A new registry only holds the built-in types
            $builtinTypes = array_map(static fn (Type $type): string => $type::class, iterator_to_array(new TypeRegistry()));
        } else {
            $this->registerInConfig($container);
            // The global registry may also hold the types of code that ran earlier in this process
            $builtinTypes = array_filter(Type::getTypesMap(), static fn (string $class): bool => str_starts_with($class, 'Doctrine\\DBAL\\Types\\'));
        }

        $this->preloadTypes($container, $builtinTypes);
    }

    /**
     * DBAL cannot hold the same type instance under two names in the global type registry. The
     * locator returns one instance per service, so a service tagged with two different type names
     * would break the registration at runtime.
     *
     * @param array<string, string> $typeNamesByServiceId
     */
    private function assertServiceHasSingleTypeName(array &$typeNamesByServiceId, string $id, string $typeName): void
    {
        if (isset($typeNamesByServiceId[$id]) && $typeNamesByServiceId[$id] !== $typeName) {
            throw new InvalidArgumentException(sprintf(
                'The DBAL type service "%s" is registered under both "%s" and "%s". The global type registry cannot hold the same instance under two names.',
                $id,
                $typeNamesByServiceId[$id],
                $typeName,
            ));
        }

        $typeNamesByServiceId[$id] = $typeName;
    }

    /**
     * DBAL creates the built-in types when they are first used: preload their classes.
     *
     * @param array<string, string> $builtinTypes
     */
    private function preloadTypes(ContainerBuilder $container, array $builtinTypes): void
    {
        if (! $container->hasDefinition('doctrine.dbal.connection_factory')) {
            return;
        }

        $factory = $container->getDefinition('doctrine.dbal.connection_factory');

        foreach ($builtinTypes as $class) {
            $factory->addTag('container.preload', ['class' => $class]);
        }
    }

    /**
     * New approach: inject a per-connection type provider with lazy service resolution (DBAL >= 4.6).
     */
    private function registerInTypeRegistry(ContainerBuilder $container): void
    {
        if (! $container->hasParameter('doctrine.connections')) {
            return;
        }

        // Config-based types (apply to all connections)
        /** @var array<string, array{class: string}> $configTypes */
        $configTypes = $container->getParameter('doctrine.dbal.connection_factory.types');

        /** @var array<string, list<array{type_name?: string, connection?: string|null}>> $taggedServiceIds */
        $taggedServiceIds = $container->findTaggedServiceIds(self::TAG);

        $parameterBag = $container->getParameterBag();

        // The types feed the global registry and the provider of each connection: resolve their
        // class and check it once.
        foreach ($configTypes as $typeName => $typeConfig) {
            $configTypes[$typeName]['class'] = $this->resolveTypeClass($parameterBag, $typeConfig['class'], sprintf('of the type "%s"', $typeName));
        }

        // The types whose constructor takes column options, keyed by service id
        $configurableTypes = [];

        foreach ($taggedServiceIds as $id => $tags) {
            $definition = $container->getDefinition($id);

            // An abstract definition cannot be referenced by a service locator.
            if ($definition->isAbstract()) {
                unset($taggedServiceIds[$id]);

                continue;
            }

            $class = $definition->getClass();
            if ($class === null) {
                continue;
            }

            $class         = $this->resolveTypeClass($parameterBag, $class, sprintf('of the service "%s"', $id));
            $columnOptions = $this->getColumnOptions($class);
            if ($columnOptions === []) {
                continue;
            }

            $configurableTypes[$id] = [
                'tags' => $tags,
                'column_options' => $columnOptions,
                'factory' => $this->registerConfigurableType($container, $id, $definition, $class, $columnOptions),
            ];
            unset($taggedServiceIds[$id]);
        }

        if ($configTypes === [] && $taggedServiceIds === [] && $configurableTypes === []) {
            return;
        }

        if ($configurableTypes !== [] && interface_exists(EntityManagerInterface::class) && ! class_exists(TypeProviderLocator::class)) {
            throw new InvalidArgumentException(sprintf('The DBAL type service "%s" takes column options, which requires doctrine/orm 3.8 or higher.', array_key_first($configurableTypes)));
        }

        $this->registerGlobalTypes($container, $configTypes, $taggedServiceIds);

        // Doctrine ORM before 3.8 resolves the types through the global type registry, which the
        // factory fills. It does not read the type provider of a connection, so injecting one
        // would only register the same types twice.
        if (interface_exists(EntityManagerInterface::class) && ! class_exists(TypeProviderLocator::class)) {
            return;
        }

        foreach (array_keys($container->getParameter('doctrine.connections')) as $name) {
            $services = [];

            // Config-based types become inline definitions in the ServiceLocator
            foreach ($configTypes as $typeName => $typeConfig) {
                $services[$typeName] = new Definition($typeConfig['class']);
            }

            // Service-tagged types: global (no connection restriction) or matching this connection
            foreach ($taggedServiceIds as $id => $tags) {
                foreach ($tags as $tag) {
                    if ($name !== ($tag['connection'] ?? $name)) {
                        continue;
                    }

                    $services[$tag['type_name'] ?? $id] = new Reference($id);
                }
            }

            $factories     = [];
            $columnOptions = [];
            foreach ($configurableTypes as $id => $configurableType) {
                foreach ($configurableType['tags'] as $tag) {
                    if ($name !== ($tag['connection'] ?? $name)) {
                        continue;
                    }

                    $typeName                 = $tag['type_name'] ?? $id;
                    $factories[$typeName]     = new Reference($configurableType['factory']);
                    $columnOptions[$typeName] = $configurableType['column_options'];
                }
            }

            $providerId = sprintf('doctrine.dbal.%s_connection.type_provider', $name);

            // The locator is keyed by type name: the provider falls back to the global registry for
            // the other names, so an override of a built-in type in the global registry applies.
            $locatorRef = ServiceLocatorTagPass::register($container, $services);
            $provider   = new Definition(TypeProviderGlobalFallback::class, [$locatorRef]);

            if ($factories !== []) {
                $provider = new Definition(ConfigurableTypeProvider::class, [
                    $provider,
                    ServiceLocatorTagPass::register($container, $factories),
                    $columnOptions,
                ]);
            }

            $container->setDefinition($providerId, $provider);

            $container
                ->getDefinition(sprintf('doctrine.dbal.%s_connection.configuration', $name))
                ->addMethodCall('setTypeProvider', [new Reference($providerId)]);
        }
    }

    /**
     * Gives the connection factory the types to register in the global type registry.
     *
     * The doctrine.dbal.types option always goes there, so that the code calling Type::getType()
     * keeps finding those types. The tagged services are added for Doctrine ORM before 3.8, which
     * resolves the types through the global registry instead of the type provider of the
     * connection. That registry is shared by every connection, so the types apply to all of them,
     * and two services cannot provide the same type name.
     *
     * The factory registers the instances it reads from a locator, so they keep the dependencies
     * injected by the container, and booting the kernel does not instantiate the types.
     *
     * @param array<string, array{class: string}>                                      $configTypes
     * @param array<string, list<array{type_name?: string, connection?: string|null}>> $taggedServiceIds
     */
    private function registerGlobalTypes(ContainerBuilder $container, array $configTypes, array $taggedServiceIds): void
    {
        $services = [];
        foreach ($configTypes as $typeName => $typeConfig) {
            $services[$typeName] = new Definition($typeConfig['class']);
        }

        // Only Doctrine ORM before 3.8 needs the tagged services in the global registry, because
        // it resolves the types there. ORM 3.8 and DBAL alone resolve them through the type
        // provider of the connection.
        if (interface_exists(EntityManagerInterface::class) && ! class_exists(TypeProviderLocator::class)) {
            $serviceIds           = [];
            $typeNamesByServiceId = [];
            foreach ($taggedServiceIds as $id => $tags) {
                foreach ($tags as $tag) {
                    $typeName = $tag['type_name'] ?? $id;

                    $this->assertServiceHasSingleTypeName($typeNamesByServiceId, $id, $typeName);

                    if (isset($serviceIds[$typeName]) && $serviceIds[$typeName] !== $id) {
                        throw new InvalidArgumentException(sprintf(
                            'The DBAL type "%s" is registered by both "%s" and "%s". The global type registry, which Doctrine ORM before 3.8 reads, cannot hold two implementations of the same type name.',
                            $typeName,
                            $serviceIds[$typeName],
                            $id,
                        ));
                    }

                    $serviceIds[$typeName] = $id;
                    $services[$typeName]   = new Reference($id);
                }
            }
        }

        if ($services === []) {
            return;
        }

        $container->getDefinition('doctrine.dbal.connection_factory')->setArgument(0, ServiceLocatorTagPass::register($container, $services));
    }

    /**
     * Fallback approach for DBAL < 4.6: the connection factory registers the types in the global
     * type registry. Per-connection type restriction is not supported.
     */
    private function registerInConfig(ContainerBuilder $container): void
    {
        $parameterBag = $container->getParameterBag();

        /** @var array<string, array{class: string}> $configTypes */
        $configTypes = $container->getParameter('doctrine.dbal.connection_factory.types');

        $services = [];
        foreach ($configTypes as $typeName => $typeConfig) {
            $class = $this->resolveTypeClass($parameterBag, $typeConfig['class'], sprintf('of the type "%s"', $typeName));

            $services[$typeName] = new Definition($class);
        }

        $typeNamesByServiceId = [];
        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $definition = $container->getDefinition($id);

            $class = $definition->getClass();
            if (! $class) {
                throw new InvalidArgumentException(sprintf('The definition of "%s" must define its class.', $id));
            }

            $class = $this->resolveTypeClass($parameterBag, $class, sprintf('of the service "%s"', $id));

            if ($this->getColumnOptions($class) !== []) {
                throw new InvalidArgumentException(sprintf('The DBAL type service "%s" takes column options, which requires doctrine/dbal 4.6 or higher.', $id));
            }

            foreach ($tags as $tag) {
                $typeName = $tag['type_name'] ?? $id;

                $this->assertServiceHasSingleTypeName($typeNamesByServiceId, $id, $typeName);

                $services[$typeName] = new Reference($id);
            }
        }

        if ($services === [] || ! $container->hasDefinition('doctrine.dbal.connection_factory')) {
            return;
        }

        $container->getDefinition('doctrine.dbal.connection_factory')
            ->setArgument(0, ServiceLocatorTagPass::register($container, $services));
    }

    /**
     * Returns the parameters of the constructor marked with #[ColumnOption], and whether each one
     * is required.
     *
     * @param class-string<Type> $class
     *
     * @return array<string, bool>
     */
    private function getColumnOptions(string $class): array
    {
        $columnOptions = [];
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->getAttributes(ColumnOption::class) === []) {
                continue;
            }

            $columnOptions[$parameter->name] = ! $parameter->isOptional();
        }

        return $columnOptions;
    }

    /**
     * A type that takes column options has no instance of its own: a factory creates one per set
     * of options. The container still autowires the other arguments of the type, which
     * ResolveConfigurableDbalTypesPass then hands to the factory.
     *
     * @param class-string<Type>  $class
     * @param array<string, bool> $columnOptions
     *
     * @return string The id of the factory
     */
    private function registerConfigurableType(ContainerBuilder $container, string $id, Definition $definition, string $class, array $columnOptions): string
    {
        if ($definition->getFactory() !== null) {
            throw new InvalidArgumentException(sprintf('The DBAL type service "%s" takes column options, so it must be created by its constructor, not by a factory.', $id));
        }

        foreach (array_keys($columnOptions) as $option) {
            $definition->setArgument('$' . $option, new AbstractArgument(sprintf('Filled with the "%s" option of each column.', $option)));
        }

        $factoryId = $id . '.configurable_type_factory';
        $container->setDefinition($factoryId, new Definition(ConfigurableTypeFactory::class, [
            $class,
            new AbstractArgument('Set by ResolveConfigurableDbalTypesPass.'),
        ]))->addTag(self::CONFIGURABLE_TYPE_FACTORY_TAG, ['type_service' => $id]);

        return $factoryId;
    }

    /**
     * Resolves the class of a type, which is still a parameter placeholder at this stage, and checks
     * that it extends the DBAL Type class.
     *
     * @return class-string<Type>
     */
    private function resolveTypeClass(ParameterBagInterface $parameterBag, string $class, string $location): string
    {
        $resolvedClass = $parameterBag->resolveValue($class);

        if (! is_string($resolvedClass) || ! is_subclass_of($resolvedClass, Type::class)) {
            throw new InvalidArgumentException(sprintf('The class "%s" %s must extend "%s".', $class, $location, Type::class));
        }

        return $resolvedClass;
    }
}
