<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\Middleware;

use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use Doctrine\Bundle\DoctrineBundle\Tests\TestCase;
use Symfony\Bridge\Doctrine\Middleware\Debug\Query;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;
use Twig\Util\TemplateBacktraceMapper;

use function class_exists;
use function count;
use function str_ends_with;
use function strpos;

class BacktraceDebugDataHolderTest extends TestCase
{
    public function testAddAndRetrieveData(): void
    {
        $sut = new BacktraceDebugDataHolder([]);
        $sut->addQuery('myconn', new Query('SELECT * FROM product'));

        $data = $sut->getData();
        $this->assertCount(1, $data['myconn'] ?? []);
        $current = $data['myconn'][0];

        $this->assertSame(0, strpos($current['sql'] ?? '', 'SELECT * FROM product'));
        $this->assertSame([], $current['params'] ?? null);
        $this->assertSame([], $current['types'] ?? null);
    }

    public function testReset(): void
    {
        $sut = new BacktraceDebugDataHolder([]);
        $sut->addQuery('myconn', new Query('SELECT * FROM product'));

        $this->assertCount(1, $sut->getData()['myconn'] ?? []);
        $sut->reset();
        $this->assertCount(0, $sut->getData()['myconn'] ?? []);
    }

    public function testBacktracesEnabled(): void
    {
        $sut = new BacktraceDebugDataHolder(['myconn2']);
        $this->funcForBacktraceGeneration($sut);

        $data = $sut->getData();
        $this->assertCount(1, $data['myconn1'] ?? []);
        $this->assertCount(1, $data['myconn2'] ?? []);
        $currentConn1 = $data['myconn1'][0];
        $currentConn2 = $data['myconn2'][0];

        $this->assertCount(0, $currentConn1['backtrace'] ?? []);
        $this->assertGreaterThan(0, count($currentConn2['backtrace'] ?? []));

        $lastCall = $currentConn2['backtrace'][0];
        $this->assertSame(self::class, $lastCall['class']);
        $this->assertSame(__FUNCTION__, $lastCall['function']);
    }

    public function testBacktraceIsMappedToTheTemplate(): void
    {
        if (! class_exists(Environment::class)) {
            self::markTestSkipped('twig/twig is not installed.');
        }

        if (! class_exists(TemplateBacktraceMapper::class)) {
            self::markTestSkipped('Twig\Util\TemplateBacktraceMapper requires twig/twig >= 3.33.');
        }

        $twig = new Environment(new FilesystemLoader(__DIR__ . '/Fixtures'), ['debug' => true]);
        $sut  = new BacktraceDebugDataHolder(['myconn'], $twig);
        $twig->addFunction(new TwigFunction('trace_query', static function (string $sql) use ($sut): void {
            // One intermediate call, like the DBAL middleware in a real trace
            self::traceQuery($sut, $sql);
        }));

        $twig->render('backtrace.html.twig');

        $mappedFrame = null;
        foreach ($sut->getData()['myconn'][0]['backtrace'] as $frame) {
            if (str_ends_with($frame['file'] ?? '', 'backtrace.html.twig')) {
                $mappedFrame = $frame;
                break;
            }
        }

        $this->assertNotNull($mappedFrame);
        $this->assertSame(__DIR__ . '/Fixtures/backtrace.html.twig', $mappedFrame['file']);
        $this->assertSame(1, $mappedFrame['line']);
    }

    public function testBacktraceHasNoTemplateObject(): void
    {
        if (! class_exists(Environment::class)) {
            self::markTestSkipped('twig/twig is not installed.');
        }

        $sut  = new BacktraceDebugDataHolder(['myconn']);
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/Fixtures'), ['debug' => true]);
        $twig->addFunction(new TwigFunction('trace_query', static function (string $sql) use ($sut): void {
            $sut->addQuery('myconn', new Query($sql));
        }));

        $twig->render('backtrace.html.twig');

        foreach ($sut->getData()['myconn'][0]['backtrace'] as $frame) {
            $this->assertArrayNotHasKey('object', $frame);
        }
    }

    private static function traceQuery(BacktraceDebugDataHolder $sut, string $sql): void
    {
        $sut->addQuery('myconn', new Query($sql));
    }

    private function funcForBacktraceGeneration(BacktraceDebugDataHolder $sut): void
    {
        $sut->addQuery('myconn1', new Query('SELECT * FROM product'));
        $sut->addQuery('myconn2', new Query('SELECT * FROM car'));
    }
}
