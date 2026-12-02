<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection;

use Codeception\Test\Unit;
use InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\CompilerPass\McpToolPass;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Registry\McpToolRegistry;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture\CurrentSchemaMcpTool;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture\CustomServiceIdMcpTool;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture\DocBlockDescribedMcpTool;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture\RemovedAttributeMcpTool;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture\RemovedSchemaOnMethodMcpTool;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture\RemovedSchemaOnParameterMcpTool;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture\ToolWithOldSchemaOnNonToolMethodMcpTool;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
final class McpToolPassTest extends Unit
{
    /**
     * A service id need not be the class name. The registry hands the stored value to
     * ReflectionMethod and to the SDK as the handler class, so it has to be the class, and
     * the locator has to resolve that class to the service.
     */
    public function testAToolUnderACustomServiceIdIsRegisteredByItsClass(): void
    {
        $container = $this->process(['app.custom_tool' => CustomServiceIdMcpTool::class]);

        $metadata = $container->getDefinition(McpToolRegistry::class)->getArgument('$toolMetadata');
        $this->assertSame(CustomServiceIdMcpTool::class, $metadata['custom_id_tool']['class']);

        $locatorRefs = $container->getDefinition('pimcore_studio_backend.mcp.tool_locator')->getArgument(0);
        $this->assertArrayHasKey(CustomServiceIdMcpTool::class, $locatorRefs);
        $this->assertEquals(new Reference('app.custom_tool'), $locatorRefs[CustomServiceIdMcpTool::class]);
    }

    public function testAnExplicitDescriptionIsKept(): void
    {
        $metadata = $this->metadata([CustomServiceIdMcpTool::class => CustomServiceIdMcpTool::class]);

        $this->assertSame('Explicit description.', $metadata['custom_id_tool']['description']);
    }

    /**
     * Without a description on the attribute the DocBlock supplies it, as the SDK does for
     * the tools it discovers itself: passing an empty string would suppress that fallback.
     */
    public function testAnOmittedDescriptionFallsBackToTheDocBlock(): void
    {
        $metadata = $this->metadata([DocBlockDescribedMcpTool::class => DocBlockDescribedMcpTool::class]);

        $this->assertSame(
            "Returns the greeting.\n\nLonger explanation of what the greeting is for.",
            $metadata['doc_tool']['description'],
        );
        $this->assertSame('', $metadata['undescribed_tool']['description']);
    }

    /**
     * mcp/sdk 0.10 moved the attribute: without this the tool would vanish from every server unnoticed.
     */
    public function testAToolWithTheAttributeOfAnOlderSdkFailsTheCompile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'uses the attribute "Mcp\\Capability\\Attribute\\McpTool", which mcp/sdk 0.10 moved. '
            . 'Use "Mcp\\Server\\Capability\\Attribute\\McpTool" instead'
        );
        $this->expectExceptionMessageMatches('/Upgrade to 2026\.4\.0/');

        $this->process([RemovedAttributeMcpTool::class => RemovedAttributeMcpTool::class]);
    }

    /**
     * mcp/sdk 0.10 ignores the old Schema attribute without an error: a parameter would silently lose its schema.
     */
    public function testAToolWithTheOldSchemaAttributeOnAParameterFailsTheCompile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'parameter $items uses the attribute "Mcp\\Capability\\Attribute\\Schema", which mcp/sdk 0.10 moved '
            . 'and now ignores silently. Use "Mcp\\Server\\Capability\\Attribute\\Schema" instead'
        );
        $this->expectExceptionMessageMatches('/Upgrade to 2026\.4\.0/');

        $this->process([RemovedSchemaOnParameterMcpTool::class => RemovedSchemaOnParameterMcpTool::class]);
    }

    public function testAToolWithTheOldSchemaAttributeOnTheMethodFailsTheCompile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches(
            '/RemovedSchemaOnMethodMcpTool::execute\(\)" uses the attribute "Mcp\\\\Capability\\\\Attribute\\\\Schema".*'
            . 'Use "Mcp\\\\Server\\\\Capability\\\\Attribute\\\\Schema" instead/'
        );

        $this->process([RemovedSchemaOnMethodMcpTool::class => RemovedSchemaOnMethodMcpTool::class]);
    }

    public function testTheOldSchemaAttributeOnAMethodThatIsNoToolIsLeftAlone(): void
    {
        $metadata = $this->metadata([
            ToolWithOldSchemaOnNonToolMethodMcpTool::class => ToolWithOldSchemaOnNonToolMethodMcpTool::class,
        ]);

        $this->assertSame(['non_tool_helper_tool'], array_keys($metadata));
    }

    public function testTheSchemaAttributeOfTheCurrentSdkIsAccepted(): void
    {
        $metadata = $this->metadata([CurrentSchemaMcpTool::class => CurrentSchemaMcpTool::class]);

        $this->assertArrayHasKey('current_schema_tool', $metadata);
    }

    /**
     * @param array<string, class-string> $services service id => class
     *
     * @return array<string, array<string, mixed>>
     */
    private function metadata(array $services): array
    {
        return $this->process($services)->getDefinition(McpToolRegistry::class)->getArgument('$toolMetadata');
    }

    /**
     * @param array<string, class-string> $services service id => class
     */
    private function process(array $services): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition(McpToolRegistry::class, new Definition(McpToolRegistry::class));

        foreach ($services as $id => $class) {
            $container->setDefinition($id, (new Definition($class))->addTag(McpToolRegistry::TAG));
        }

        (new McpToolPass())->process($container);

        return $container;
    }
}
