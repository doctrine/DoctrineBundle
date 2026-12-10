<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler;

use Doctrine\Bundle\DoctrineBundle\Attribute\ColumnOption;
use Doctrine\DBAL\Types\Type;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function is_int;
use function ltrim;

/**
 * Hands the autowired arguments of each type that takes column options to its factory.
 *
 * Runs once the container has autowired the type definition, whose column options
 * RegisterDbalTypePass left out. The definition is then only a template: it is removed.
 *
 * @internal
 */
final class ResolveConfigurableDbalTypesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds(RegisterDbalTypePass::CONFIGURABLE_TYPE_FACTORY_TAG) as $factoryId => $tags) {
            $factory        = $container->getDefinition($factoryId);
            $typeDefinition = $container->getDefinition($tags[0]['type_service']);

            /** @var class-string<Type> $class */
            $class = $factory->getArgument(0);

            $parameterNames = [];
            $columnOptions  = [];
            foreach ((new ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
                $parameterNames[$parameter->getPosition()] = $parameter->name;

                if ($parameter->getAttributes(ColumnOption::class) === []) {
                    continue;
                }

                $columnOptions[$parameter->name] = true;
            }

            $arguments = [];
            foreach ($typeDefinition->getArguments() as $key => $value) {
                $name = is_int($key) ? $parameterNames[$key] : ltrim($key, '$');

                // The factory receives the column options of each column instead
                if (isset($columnOptions[$name])) {
                    continue;
                }

                $arguments[$name] = $value;
            }

            $factory->setArgument(1, $arguments)->clearTag(RegisterDbalTypePass::CONFIGURABLE_TYPE_FACTORY_TAG);
            $typeDefinition->setAbstract(true);
        }
    }
}
