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
 * A custom tool with the new McpTool but the old Schema attribute on a parameter.
 *
 * @internal
 */
final class RemovedSchemaOnParameterMcpTool
{
    #[McpTool(name: 'removed_schema_parameter_tool')]
    public function execute(
        #[\Mcp\Capability\Attribute\Schema(items: ['type' => 'object'])]
        array $items = []
    ): string {
        return 'unreachable';
    }
}
