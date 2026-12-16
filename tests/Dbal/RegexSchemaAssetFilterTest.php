<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Dbal;

use Doctrine\Bundle\DoctrineBundle\Dbal\RegexSchemaAssetFilter;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RegexSchemaAssetFilterTest extends TestCase
{
    use VerifyDeprecations;

    public function testShouldIncludeAsset(): void
    {
        $filter = new RegexSchemaAssetFilter('~^(?!t_)~');

        $this->assertTrue($filter('do_not_t_ignore_me'));
        $this->assertFalse($filter('t_ignore_me'));
    }

    /** @return iterable<string, array{AbstractAsset, string}> */
    public static function assetProvider(): iterable
    {
        yield 'table' => [new Table('t_table'), '~^t_table$~'];
        yield 'quoted table' => [new Table('"t_table"'), '~^t_table$~'];
        yield 'table with a schema' => [new Table('app.t_table'), '~^app\.t_table$~'];
        yield 'sequence' => [new Sequence('t_table_id_seq'), '~^t_table_id_seq$~'];
    }

    #[DataProvider('assetProvider')]
    public function testFiltersAssetsByTheirUnquotedName(AbstractAsset $asset, string $filterExpression): void
    {
        $this->expectNoDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/7094');

        $this->assertTrue((new RegexSchemaAssetFilter($filterExpression))($asset));
        $this->assertFalse((new RegexSchemaAssetFilter('~["`\[\]]~'))($asset), 'The name must be unquoted');
    }
}
