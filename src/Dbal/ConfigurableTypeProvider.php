<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Dbal;

use Doctrine\Bundle\DoctrineBundle\Dbal\Exception\MissingColumnOptions;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\TypeProvider;
use Generator;
use IteratorAggregate;
use Symfony\Contracts\Service\ServiceProviderInterface;

use function array_intersect_key;
use function array_key_exists;
use function is_array;
use function json_decode;
use function json_encode;
use function ksort;
use function strpos;
use function substr;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Provides the types whose constructor takes column options, one instance per set of options.
 *
 * The ORM and DBAL only know a column by the name of its type: the persisters, the result set
 * mappings and the query cache keep names, not instances. So each set of options gets its own
 * type name, made of the name of the type followed by the options in JSON, like
 * App\Type\SerializedType{"class":"App\\Dto\\Step"}. The name is enough to create the instance,
 * which matters because the ORM does not dispatch loadClassMetadata again when it reads the
 * metadata from its cache.
 *
 * @internal
 *
 * @implements IteratorAggregate<string, Type>
 */
final class ConfigurableTypeProvider implements TypeProvider, IteratorAggregate
{
    /** @var array<string, Type> */
    private array $configuredTypes = [];

    /**
     * @param ServiceProviderInterface<ConfigurableTypeFactory> $factories     Keyed by type name
     * @param array<string, array<string, bool>>                $columnOptions The column options of each configurable type, keyed by type name, and whether each one is required
     */
    public function __construct(
        private readonly TypeProvider $types,
        private readonly ServiceProviderInterface $factories,
        private readonly array $columnOptions,
    ) {
    }

    public function get(string $name): Type
    {
        if (isset($this->configuredTypes[$name])) {
            return $this->configuredTypes[$name];
        }

        $configuredType = $this->parseConfiguredTypeName($name);
        if ($configuredType !== null) {
            [$typeName, $columnOptions] = $configuredType;

            return $this->configuredTypes[$name] = $this->factories->get($typeName)->create($columnOptions);
        }

        if (isset($this->columnOptions[$name])) {
            throw MissingColumnOptions::forType($name);
        }

        return $this->types->get($name);
    }

    public function has(string $name): bool
    {
        return isset($this->configuredTypes[$name])
            || $this->parseConfiguredTypeName($name) !== null
            || $this->types->has($name);
    }

    /** @return Generator<string, Type> */
    public function getIterator(): Generator
    {
        yield from $this->types;

        // DBAL looks up the name of a type instance by iterating: list the instances created so far
        yield from $this->configuredTypes;
    }

    public function isConfigurable(string $typeName): bool
    {
        return isset($this->columnOptions[$typeName]);
    }

    /**
     * Returns the name of the type configured with the options of a column.
     *
     * The options that the type does not take are left out: they belong to the schema, like
     * "default" or "comment".
     *
     * @param array<string, mixed> $columnOptions
     *
     * @throws MissingColumnOptions
     */
    public function getConfiguredTypeName(string $typeName, array $columnOptions, string $column): string
    {
        $options = array_intersect_key($columnOptions, $this->columnOptions[$typeName]);

        foreach ($this->columnOptions[$typeName] as $option => $required) {
            if ($required && ! array_key_exists($option, $options)) {
                throw MissingColumnOptions::forColumn($column, $typeName, $option);
            }
        }

        if ($options === []) {
            return $typeName . '{}';
        }

        // The same options must give the same name, whatever their order in the mapping
        ksort($options);

        return $typeName . json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array{string, array<string, mixed>}|null */
    private function parseConfiguredTypeName(string $name): array|null
    {
        $position = strpos($name, '{');
        if ($position === false) {
            return null;
        }

        $typeName = substr($name, 0, $position);
        if (! isset($this->columnOptions[$typeName])) {
            return null;
        }

        /** @var array<string, mixed>|scalar|null $columnOptions */
        $columnOptions = json_decode(substr($name, $position), true);

        // Not a name made by getConfiguredTypeName(): leave it to the other types
        if (! is_array($columnOptions)) {
            return null;
        }

        return [$typeName, $columnOptions];
    }
}
