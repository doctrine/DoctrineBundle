<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Twig;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\Persistence\ConnectionRegistry;
use Doctrine\SqlFormatter\HtmlHighlighter;
use Doctrine\SqlFormatter\NullHighlighter;
use Doctrine\SqlFormatter\SqlFormatter;
use RuntimeException;
use Stringable;
use Symfony\Component\VarDumper\Cloner\Data;
use Throwable;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

use function addslashes;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_values;
use function assert;
use function bin2hex;
use function count;
use function implode;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_check_encoding;
use function preg_last_error;
use function preg_replace_callback;
use function sprintf;
use function strtoupper;
use function substr;

/**
 * This class contains the needed functions in order to do the query highlighting
 *
 * @internal
 */
class DoctrineExtension extends AbstractExtension
{
    private SqlFormatter $sqlFormatter;

    public function __construct(
        private readonly ConnectionRegistry|null $connectionRegistry = null,
    ) {
    }

    /**
     * Define our functions
     *
     * @return TwigFilter[]
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('doctrine_prettify_sql', [$this, 'prettifySql'], ['is_safe' => ['html']]),
            new TwigFilter('doctrine_format_sql', [$this, 'formatSql'], ['is_safe' => ['html']]),
            new TwigFilter('doctrine_replace_query_parameters', [$this, 'replaceQueryParameters']),
        ];
    }

    /**
     * Escape parameters of a SQL query
     * DON'T USE THIS FUNCTION OUTSIDE ITS INTENDED SCOPE
     *
     * @internal
     */
    public static function escapeFunction(mixed $parameter, AbstractPlatform|null $platform = null): string|int|float
    {
        $result = $parameter;

        switch (true) {
            case is_string($result) && ! mb_check_encoding($result, 'UTF-8'):
                $result = '0x' . strtoupper(bin2hex($result));
                break;

            case is_string($result):
                $result = $platform?->quoteStringLiteral($result) ?? "'" . addslashes($result) . "'";
                break;

            case is_array($result):
                foreach ($result as &$value) {
                    $value = static::escapeFunction($value, $platform);
                }

                $result = implode(', ', $result) ?: 'NULL';
                break;

            case $result instanceof Stringable:
                $result = addslashes((string) $result);
                break;

            case $result === null:
                $result = 'NULL';
                break;

            case is_bool($result):
                $result = $platform?->convertBooleans($result) ?? ($result ? '1' : '0');
                break;
        }

        return $result;
    }

    /**
     * Return a query with the parameters replaced
     *
     * @param array<array-key, mixed>|Data $parameters
     * @param array<array-key, mixed>      $types
     */
    public function replaceQueryParameters(
        string $query,
        array|Data $parameters,
        array $types = [],
        string|null $connectionName = null,
    ): string {
        if ($parameters instanceof Data) {
            $parameters = $parameters->getValue(true);
            assert(is_array($parameters));
        }

        // The platform may bind the booleans as integers
        foreach ($types as $key => $type) {
            if ($type !== ParameterType::BOOLEAN || ! is_int($parameters[$key] ?? null)) {
                continue;
            }

            $parameters[$key] = (bool) $parameters[$key];
        }

        $keys = array_keys($parameters);

        if (count(array_filter($keys, 'is_int')) === count($keys)) {
            $parameters = array_values($parameters);
        }

        $i        = 0;
        $platform = $this->getDatabasePlatform($connectionName);

        $result = preg_replace_callback(
            '/(?<!\?)\?(?!\?)|(?<!:)(:[a-z0-9_]+)/i',
            static function (array $matches) use ($parameters, $platform, &$i): string {
                $key = substr($matches[0], 1);

                if (! array_key_exists($i, $parameters) && ! array_key_exists($key, $parameters)) {
                    return $matches[0];
                }

                $value = array_key_exists($i, $parameters) ? $parameters[$i] : $parameters[$key];

                $i++;

                return (string) DoctrineExtension::escapeFunction($value, $platform);
            },
            $query,
        );

        if ($result === null) {
            throw new RuntimeException(sprintf(
                'Failed to replace query parameters: PCRE error %d',
                preg_last_error(),
            ));
        }

        return $result;
    }

    public function prettifySql(string $sql): string
    {
        $this->setUpSqlFormatter();

        return $this->sqlFormatter->highlight($sql);
    }

    public function formatSql(string $sql, bool $highlight): string
    {
        $this->setUpSqlFormatter($highlight);

        return $this->sqlFormatter->format($sql);
    }

    private function getDatabasePlatform(string|null $connectionName): AbstractPlatform|null
    {
        if ($this->connectionRegistry === null || $connectionName === null) {
            return null;
        }

        try {
            $connection = $this->connectionRegistry->getConnection($connectionName);
            assert($connection instanceof Connection);

            return $connection->getDatabasePlatform();
        } catch (Throwable) {
            return null;
        }
    }

    private function setUpSqlFormatter(bool $highlight = true): void
    {
        $this->sqlFormatter = new SqlFormatter($highlight ? new HtmlHighlighter([
            HtmlHighlighter::HIGHLIGHT_PRE            => 'class="highlight highlight-sql"',
            HtmlHighlighter::HIGHLIGHT_QUOTE          => 'class="string"',
            HtmlHighlighter::HIGHLIGHT_BACKTICK_QUOTE => 'class="string"',
            HtmlHighlighter::HIGHLIGHT_RESERVED       => 'class="keyword"',
            HtmlHighlighter::HIGHLIGHT_BOUNDARY       => 'class="symbol"',
            HtmlHighlighter::HIGHLIGHT_NUMBER         => 'class="number"',
            HtmlHighlighter::HIGHLIGHT_WORD           => 'class="word"',
            HtmlHighlighter::HIGHLIGHT_ERROR          => 'class="error"',
            HtmlHighlighter::HIGHLIGHT_COMMENT        => 'class="comment"',
            HtmlHighlighter::HIGHLIGHT_VARIABLE       => 'class="variable"',
        ]) : new NullHighlighter());
    }
}
