<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Twig;

use Doctrine\Bundle\DoctrineBundle\Twig\DoctrineExtension;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Persistence\ConnectionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function pack;

class DoctrineExtensionTest extends TestCase
{
    public function testReplaceQueryParametersWithPostgresCasting(): void
    {
        $extension  = new DoctrineExtension();
        $query      = 'a=? OR (1)::string OR b=?';
        $parameters = [1, 2];

        $result = $extension->replaceQueryParameters($query, $parameters);
        $this->assertEquals('a=1 OR (1)::string OR b=2', $result);
    }

    public function testReplaceQueryParametersWithNonSequentialNumericKeys(): void
    {
        $extension  = new DoctrineExtension();
        $query      = 'a=? OR b=?';
        $parameters = [
            2 => 1,
            5 => 2,
        ];

        $result = $extension->replaceQueryParameters($query, $parameters);
        $this->assertEquals('a=1 OR b=2', $result);
    }

    public function testReplaceQueryParameters(): void
    {
        $extension  = new DoctrineExtension();
        $query      = 'a=? OR b=?';
        $parameters = [
            1,
            2,
        ];

        $result = $extension->replaceQueryParameters($query, $parameters);
        $this->assertEquals('a=1 OR b=2', $result);
    }

    public function testReplaceQueryParametersWithNamedIndex(): void
    {
        $extension  = new DoctrineExtension();
        $query      = 'a=:a OR b=:b';
        $parameters = [
            'a' => 1,
            'b' => 2,
        ];

        $result = $extension->replaceQueryParameters($query, $parameters);
        $this->assertEquals('a=1 OR b=2', $result);
    }

    public function testReplaceQueryParametersWithEmptyArray(): void
    {
        $extension  = new DoctrineExtension();
        $query      = 'IN (?)';
        $parameters = [
            [],
        ];

        $result = $extension->replaceQueryParameters($query, $parameters);
        $this->assertEquals('IN (NULL)', $result);
    }

    public function testReplaceQueryParametersWithEscapedParameterPlaceholder(): void
    {
        $extension  = new DoctrineExtension();
        $query      = 'column->>field ?? ?';
        $parameters = ['foo'];

        $result = $extension->replaceQueryParameters($query, $parameters);
        $this->assertEquals("column->>field ?? 'foo'", $result);
    }

    public function testEscapeBinaryParameter(): void
    {
        $binaryString = pack('H*', '9d40b8c1417f42d099af4782ec4b20b6');
        $this->assertEquals('0x9D40B8C1417F42D099AF4782EC4B20B6', DoctrineExtension::escapeFunction($binaryString));
    }

    public function testEscapeStringParameter(): void
    {
        $this->assertEquals("'test string'", DoctrineExtension::escapeFunction('test string'));
    }

    public function testEscapeArrayParameter(): void
    {
        $this->assertEquals("1, NULL, 'test', foo, NULL", DoctrineExtension::escapeFunction([1, null, 'test', new DummyClass('foo'), []]));
    }

    public function testEscapeObjectParameter(): void
    {
        $object = new DummyClass('bar');
        $this->assertEquals('bar', DoctrineExtension::escapeFunction($object));
    }

    public function testEscapeNullParameter(): void
    {
        $this->assertEquals('NULL', DoctrineExtension::escapeFunction(null));
    }

    public function testEscapeBooleanParameter(): void
    {
        $this->assertEquals('1', DoctrineExtension::escapeFunction(true));
    }

    public function testNoEscapeFloatParameter(): void
    {
        $this->assertEquals(1.1, DoctrineExtension::escapeFunction(1.1));
    }

    public function testReplaceBinaryParameterAfterEscaping(): void
    {
        $extension  = new DoctrineExtension();
        $query      = 'column = ?';
        $parameters = [pack('H*', '9d40b8c1417f42d099af4782ec4b20b6')];

        $result = $extension->replaceQueryParameters($query, $parameters);
        $this->assertEquals('column = 0x9D40B8C1417F42D099AF4782EC4B20B6', $result);
    }

    public function testReplaceQueryParametersWithNamedBooleans(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());

        $connectionRegistry = $this->createStub(ConnectionRegistry::class);
        $connectionRegistry->method('getConnection')->willReturn($connection);

        $result = (new DoctrineExtension($connectionRegistry))->replaceQueryParameters(
            'hidden = :hidden AND enabled = :enabled AND deleted = :deleted',
            ['hidden' => 1, 'enabled' => 0, 'deleted' => null],
            ['hidden' => ParameterType::BOOLEAN, 'enabled' => ParameterType::BOOLEAN, 'deleted' => ParameterType::BOOLEAN],
            'app',
        );

        $this->assertSame('hidden = true AND enabled = false AND deleted = NULL', $result);
    }

    #[DataProvider('providePlatformLiterals')]
    public function testReplaceQueryParametersWithTheLiteralsOfThePlatform(AbstractPlatform $platform, string $expected): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        $connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $connectionRegistry->expects($this->once())->method('getConnection')->with('app')->willReturn($connection);

        $result = (new DoctrineExtension($connectionRegistry))->replaceQueryParameters(
            'name = ? AND tags @> ? AND class = ? AND enabled = ? AND hidden = ? AND age = ?',
            ["L'Haÿ-les-Roses", '"woman"', 'App\\City', true, 0, 1],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BOOLEAN,
                ParameterType::BOOLEAN,
                ParameterType::INTEGER,
            ],
            'app',
        );

        $this->assertSame($expected, $result);
    }

    /** @return iterable<string, array{AbstractPlatform, string}> */
    public static function providePlatformLiterals(): iterable
    {
        yield 'PostgreSQL' => [
            new PostgreSQLPlatform(),
            <<<'SQL'
            name = 'L''Haÿ-les-Roses' AND tags @> '"woman"' AND class = 'App\City' AND enabled = true AND hidden = false AND age = 1
            SQL,
        ];

        yield 'MySQL' => [
            new MySQLPlatform(),
            <<<'SQL'
            name = 'L''Haÿ-les-Roses' AND tags @> '"woman"' AND class = 'App\\City' AND enabled = 1 AND hidden = 0 AND age = 1
            SQL,
        ];
    }

    public function testReplaceQueryParametersWhenThePlatformIsNotAvailable(): void
    {
        $connectionRegistry = $this->createStub(ConnectionRegistry::class);
        $connectionRegistry->method('getConnection')->willThrowException(new RuntimeException('Connection refused'));

        $result = (new DoctrineExtension($connectionRegistry))->replaceQueryParameters('a = ? AND b = ?', ['foo', true], [], 'app');

        $this->assertSame("a = 'foo' AND b = 1", $result);
    }
}

class DummyClass
{
    public function __construct(
        private readonly string $str,
    ) {
    }

    public function __toString(): string
    {
        return $this->str;
    }
}
