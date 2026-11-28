<?php

declare(strict_types=1);

namespace Yireo\QueryDebugger\Test\Unit\Plugin;

use Magento\Framework\Data\Collection\AbstractDb;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Yireo\QueryDebugger\Config\Config;
use Yireo\QueryDebugger\Plugin\LogCollection;

class LogCollectionTest extends TestCase
{
    public function testNothingIsLoggedWhenDisabled(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(false);
        $config->expects($this->never())->method('getMaxQueries');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('debug');

        $collection = $this->createMock(AbstractDb::class);
        $collection->expects($this->never())->method('getSelectSql');

        $plugin = new LogCollection($config, $logger);
        $this->assertNull($plugin->beforeLoad($collection));
        $this->assertSame($collection, $plugin->afterLoad($collection, $collection));
    }

    public function testQueryIsLoggedWhenEnabled(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with('SELECT 1');

        $plugin = new LogCollection($this->getConfig(true, 0), $logger);
        $this->load($plugin, $this->getCollection('SELECT 1'));
    }

    public function testQueryIsLoggedAfterTheCollectionIsRendered(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with('SELECT 1 ORDER BY a LIMIT 1');

        $collection = $this->createMock(AbstractDb::class);
        $collection->method('isLoaded')->willReturn(false);
        $collection->expects($this->once())->method('getSelectSql')->with(true)->willReturn('SELECT 1 ORDER BY a LIMIT 1');

        $plugin = new LogCollection($this->getConfig(true, 0), $logger);
        $this->assertNull($plugin->beforeLoad($collection, false, false));
        $this->assertSame($collection, $plugin->afterLoad($collection, $collection));
    }

    public function testAfterLoadWithoutBeforeLoadLogsNothing(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('debug');

        $collection = $this->getCollection('SELECT 1');
        $plugin = new LogCollection($this->getConfig(true, 0), $logger);
        $this->assertSame($collection, $plugin->afterLoad($collection, $collection));
    }

    public function testLoadedCollectionIsNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('debug');

        $plugin = new LogCollection($this->getConfig(true, 0), $logger);
        $this->load($plugin, $this->getCollection('SELECT 1', true));
    }

    public function testMaximumNumberOfQueriesIsRespected(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('debug');

        $plugin = new LogCollection($this->getConfig(true, 2), $logger);
        for ($i = 0; $i < 5; $i++) {
            $this->load($plugin, $this->getCollection('SELECT ' . $i));
        }
    }

    public function testMaximumNumberOfQueriesIncludesNestedLoads(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('debug');

        $plugin = new LogCollection($this->getConfig(true, 2), $logger);
        $collections = [];
        for ($i = 0; $i < 3; $i++) {
            $collections[$i] = $this->getCollection('SELECT ' . $i);
            $plugin->beforeLoad($collections[$i]);
        }

        foreach (array_reverse($collections) as $collection) {
            $plugin->afterLoad($collection, $collection);
        }
    }

    public function testZeroMeansNoLimit(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(10))->method('debug');

        $plugin = new LogCollection($this->getConfig(true, 0), $logger);
        for ($i = 0; $i < 10; $i++) {
            $this->load($plugin, $this->getCollection('SELECT ' . $i));
        }
    }

    public function testLoadedCollectionsDoNotCountTowardsTheLimit(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('debug');

        $plugin = new LogCollection($this->getConfig(true, 2), $logger);
        for ($i = 0; $i < 3; $i++) {
            $this->load($plugin, $this->getCollection('SELECT ' . $i, true));
        }

        $this->load($plugin, $this->getCollection('SELECT 3'));
        $this->load($plugin, $this->getCollection('SELECT 4'));
    }

    public function testLineBreaksAreStripped(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')
            ->with("SELECT * FROM foo WHERE bar = 'a b c [fake] d'");

        $plugin = new LogCollection($this->getConfig(true, 0), $logger);
        $this->load($plugin, $this->getCollection("SELECT * FROM foo WHERE bar = 'a\nb\r\nc\r[fake] d'"));
    }

    public function testCollectionLoadedWhileResolvingConfigIsNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with('SELECT outer');

        $innerCollection = $this->getCollection('SELECT inner');
        $config = $this->createMock(Config::class);
        $config->method('getMaxQueries')->willReturn(0);

        $plugin = new LogCollection($config, $logger);
        $config->expects($this->once())->method('isEnabled')
            ->willReturnCallback(function () use ($plugin, $innerCollection) {
                $this->load($plugin, $innerCollection);
                return true;
            });

        $this->load($plugin, $this->getCollection('SELECT outer'));
    }

    public function testResolvingGuardIsResetAfterException(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with('SELECT 2');

        $config = $this->createMock(Config::class);
        $config->method('getMaxQueries')->willReturn(0);
        $calls = 0;
        $config->method('isEnabled')->willReturnCallback(function () use (&$calls) {
            if ($calls++ === 0) {
                throw new RuntimeException('Config failure');
            }

            return true;
        });

        $plugin = new LogCollection($config, $logger);
        try {
            $plugin->beforeLoad($this->getCollection('SELECT 1'));
            $this->fail('Expected exception');
        } catch (RuntimeException $exception) {
            $this->assertSame('Config failure', $exception->getMessage());
        }

        $this->load($plugin, $this->getCollection('SELECT 2'));
    }

    private function load(LogCollection $plugin, AbstractDb $collection): void
    {
        $this->assertNull($plugin->beforeLoad($collection));
        $this->assertSame($collection, $plugin->afterLoad($collection, $collection));
    }

    private function getConfig(bool $enabled, int $maxQueries): Config&MockObject
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn($enabled);
        $config->method('getMaxQueries')->willReturn($maxQueries);

        return $config;
    }

    private function getCollection(string $sql, bool $loaded = false): AbstractDb&MockObject
    {
        $collection = $this->createMock(AbstractDb::class);
        $collection->method('isLoaded')->willReturn($loaded);
        $collection->method('getSelectSql')->with(true)->willReturn($sql);

        return $collection;
    }
}
