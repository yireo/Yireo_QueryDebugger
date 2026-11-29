<?php

declare(strict_types=1);

namespace Yireo\QueryDebugger\Test\Integration;

use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Framework\App\State;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Logger\Handler\Base;
use Magento\Framework\Logger\Monolog;
use Magento\Framework\Module\Manager as ModuleManager;
use Monolog\Logger;
use Magento\Store\Model\ResourceModel\Store\Collection as StoreCollection;
use Magento\TestFramework\Helper\Bootstrap;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Yireo\IntegrationTestHelper\Test\Integration\Traits\AssertInterceptorPluginIsRegistered;
use Yireo\QueryDebugger\Config\Config;
use Yireo\QueryDebugger\Plugin\LogCollection;

class LogCollectionTest extends TestCase
{
    use AssertInterceptorPluginIsRegistered;

    public function testPluginIsRegistered(): void
    {
        $this->assertInterceptorPluginIsRegistered(
            AbstractDb::class,
            LogCollection::class,
            'Yireo_QueryDebugger::logCollection'
        );
    }

    public function testIsDisabledByDefault(): void
    {
        $config = Bootstrap::getObjectManager()->create(Config::class, [
            'appState' => $this->getState(State::MODE_DEVELOPER),
        ]);
        $this->assertFalse($config->isEnabled());
        $this->assertSame(500, $config->getMaxQueries());
    }

    public function testLoggerWritesToDedicatedFile(): void
    {
        $plugin = Bootstrap::getObjectManager()->create(LogCollection::class);
        $property = new ReflectionProperty(LogCollection::class, 'logger');
        $logger = $property->getValue($plugin);

        $this->assertInstanceOf(Logger::class, $logger);
        $this->assertSame('queryDebugger', $logger->getName());
        $handlers = $logger->getHandlers();
        $this->assertCount(1, $handlers);
        $this->assertInstanceOf(Base::class, $handlers[0]);
        $this->assertStringEndsWith('/var/log/query_debugger.log', (string)$handlers[0]->getUrl());
    }

    /**
     * @magentoConfigFixture default/dev/query_debugger/enabled 1
     */
    public function testRealCollectionQueryIsLoggedInDeveloperMode(): void
    {
        $handler = new TestHandler();
        $plugin = $this->createPlugin($handler, State::MODE_DEVELOPER);

        $collection = Bootstrap::getObjectManager()->create(StoreCollection::class);
        $this->load($plugin, $collection);

        $this->assertCount(1, $handler->getRecords());
        $this->assertStringContainsString('store', $handler->getRecords()[0]['message']);
    }

    /**
     * @magentoConfigFixture default/dev/query_debugger/enabled 1
     */
    public function testNothingIsLoggedInProductionMode(): void
    {
        $handler = new TestHandler();
        $plugin = $this->createPlugin($handler, State::MODE_PRODUCTION);

        $this->load($plugin, Bootstrap::getObjectManager()->create(StoreCollection::class));

        $this->assertCount(0, $handler->getRecords());
    }

    /**
     * @magentoConfigFixture default/dev/query_debugger/enabled 1
     */
    public function testLoggedQueryContainsRenderedOrderAndLimit(): void
    {
        $handler = new TestHandler();
        $plugin = $this->createPlugin($handler, State::MODE_DEVELOPER);

        $collection = Bootstrap::getObjectManager()->create(StoreCollection::class);
        $collection->setOrder('code', 'ASC');
        $collection->setPageSize(1);
        $this->load($plugin, $collection);

        $this->assertCount(1, $handler->getRecords());
        $message = $handler->getRecords()[0]['message'];
        $this->assertStringContainsString('ORDER BY', $message);
        $this->assertStringContainsString('LIMIT 1', $message);
        $this->assertSame(
            str_replace(["\r\n", "\r", "\n"], ' ', (string)$collection->getSelectSql(true)),
            $message
        );
    }

    /**
     * @magentoConfigFixture default/dev/query_debugger/enabled 1
     * @magentoConfigFixture default/dev/query_debugger/max_queries 2
     */
    public function testMaximumNumberOfQueriesIsRespected(): void
    {
        $handler = new TestHandler();
        $plugin = $this->createPlugin($handler, State::MODE_DEVELOPER);

        for ($i = 0; $i < 5; $i++) {
            $this->load($plugin, Bootstrap::getObjectManager()->create(StoreCollection::class));
        }

        $this->assertCount(2, $handler->getRecords());
    }

    /**
     * @magentoConfigFixture default/dev/query_debugger/enabled 1
     * @magentoConfigFixture default/dev/query_debugger/max_queries 0
     */
    public function testInterceptedLoadIsWrittenToLogFile(): void
    {
        $this->skipOutsideDeveloperMode();
        $marker = $this->getMarker();
        $collection = Bootstrap::getObjectManager()->create(StoreCollection::class);
        $collection->addFieldToFilter('code', $marker);
        $collection->setOrder('code', 'ASC');
        $collection->setPageSize(1);
        $collection->load();
        $collection->load();

        $lines = $this->getLogLines($marker);
        $this->assertCount(1, $lines, 'A collection is logged once, even when load() is called twice');
        $this->assertStringContainsString('ORDER BY', $lines[0]);
        $this->assertStringContainsString('LIMIT 1', $lines[0], 'The rendered LIMIT is on the same line');

        foreach (['system.log', 'debug.log'] as $otherLog) {
            $otherLogFile = BP . '/var/log/' . $otherLog;
            if (is_file($otherLogFile)) {
                $this->assertStringNotContainsString($marker, (string)file_get_contents($otherLogFile));
            }
        }
    }

    /**
     * @magentoConfigFixture default/dev/query_debugger/enabled 0
     */
    public function testInterceptedLoadIsNotWrittenToLogFileWhenDisabled(): void
    {
        $marker = $this->getMarker();
        $collection = Bootstrap::getObjectManager()->create(StoreCollection::class);
        $collection->addFieldToFilter('code', $marker);
        $collection->load();

        $this->assertCount(0, $this->getLogLines($marker));
    }

    /**
     * @magentoConfigFixture default/dev/query_debugger/enabled 1
     * @magentoConfigFixture default/dev/query_debugger/max_queries 0
     */
    public function testEavCollectionIsLogged(): void
    {
        $this->skipOutsideDeveloperMode();
        $moduleManager = Bootstrap::getObjectManager()->get(ModuleManager::class);
        if (!$moduleManager->isEnabled('Magento_Catalog')) {
            $this->markTestSkipped('Magento_Catalog is not enabled');
        }

        $marker = $this->getMarker();
        $collection = Bootstrap::getObjectManager()->create(ProductCollection::class);
        $collection->addAttributeToFilter('sku', $marker);
        $collection->load();

        $this->assertCount(1, $this->getLogLines($marker));
    }

    private function skipOutsideDeveloperMode(): void
    {
        $mode = Bootstrap::getObjectManager()->get(State::class)->getMode();
        if ($mode !== State::MODE_DEVELOPER) {
            $this->markTestSkipped('Integration tests are not running in developer mode');
        }
    }

    private function createPlugin(TestHandler $handler, string $mode): LogCollection
    {
        $objectManager = Bootstrap::getObjectManager();
        $config = $objectManager->create(Config::class, [
            'appState' => $this->getState($mode),
        ]);

        return $objectManager->create(LogCollection::class, [
            'config' => $config,
            'logger' => new Monolog('test', [$handler]),
        ]);
    }

    private function load(LogCollection $plugin, AbstractDb $collection): void
    {
        $plugin->beforeLoad($collection);
        $collection->load();
        $plugin->afterLoad($collection, $collection);
    }

    private function getMarker(): string
    {
        return 'qd_marker_' . bin2hex(random_bytes(6));
    }

    /**
     * @return string[]
     */
    private function getLogLines(string $marker): array
    {
        $plugin = Bootstrap::getObjectManager()->create(LogCollection::class);
        $logger = (new ReflectionProperty(LogCollection::class, 'logger'))->getValue($plugin);
        $file = (string)$logger->getHandlers()[0]->getUrl();
        if (!is_file($file)) {
            return [];
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        return array_values(array_filter($lines, fn (string $line) => str_contains($line, $marker)));
    }

    private function getState(string $mode): State
    {
        $state = $this->createMock(State::class);
        $state->method('getMode')->willReturn($mode);

        return $state;
    }
}
