<?php

declare(strict_types=1);

namespace Yireo\QueryDebugger\Test\Integration;

use Magento\Config\Model\Config\Source\Yesno;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 */
class ConfigStructureTest extends TestCase
{
    public function testEnabledFieldIsYesNoSelect(): void
    {
        $field = $this->getField('dev/query_debugger/enabled');

        $this->assertSame('select', $field->getType());
        $this->assertSame(Yesno::class, $field->getData()['source_model'] ?? null);
        $this->assertTrue((bool)$field->showInDefault());
    }

    public function testMaxQueriesFieldIsValidatedAndDependsOnEnabled(): void
    {
        $field = $this->getField('dev/query_debugger/max_queries');

        $this->assertSame('text', $field->getType());
        $this->assertStringContainsString('validate-digits', (string)$field->getValidation());
        $this->assertStringContainsString('validate-zero-or-greater', (string)$field->getValidation());

        $dependencies = $field->getData()['depends']['fields'] ?? [];
        $enabledDependencies = array_filter(
            $dependencies,
            fn (array $dependency) => ($dependency['id'] ?? '') === 'dev/query_debugger/enabled'
        );
        $this->assertCount(1, $enabledDependencies);
        $this->assertSame('1', (string)(array_values($enabledDependencies)[0]['value'] ?? ''));
    }

    private function getField(string $path): Field
    {
        $structure = Bootstrap::getObjectManager()->get(Structure::class);
        $field = $structure->getElementByConfigPath($path);
        $this->assertInstanceOf(Field::class, $field, 'Field ' . $path);
        $this->assertSame($path, $field->getConfigPath() ?: $field->getPath());

        return $field;
    }
}
