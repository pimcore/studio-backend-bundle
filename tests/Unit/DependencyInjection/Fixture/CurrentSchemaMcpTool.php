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
use Mcp\Server\Capability\Attribute\Schema;

/**
 * A custom tool using the Schema attribute where mcp/sdk 0.10 has it.
 *
 * @internal
 */
final class CurrentSchemaMcpTool
{
    #[McpTool(name: 'current_schema_tool')]
    public function execute(
        #[Schema(type: 'object')]
        array $items = []
    ): string {
        return 'ok';
    }
}
