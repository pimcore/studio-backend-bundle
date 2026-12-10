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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection\Fixture;

use Mcp\Server\Capability\Attribute\McpTool;

/**
 * A valid tool next to a public helper that has the old Schema attribute but no McpTool: not a tool, so left alone.
 *
 * @internal
 */
final class ToolWithOldSchemaOnNonToolMethodMcpTool
{
    #[McpTool(name: 'non_tool_helper_tool')]
    public function execute(): string
    {
        return 'ok';
    }

    #[\Mcp\Capability\Attribute\Schema(definition: ['type' => 'object'])]
    public function helper(array $items = []): array
    {
        return $items;
    }
}
