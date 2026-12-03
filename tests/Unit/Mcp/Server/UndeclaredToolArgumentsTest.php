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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Mcp\Server;

use Codeception\Test\Unit;
use Mcp\Schema\Tool;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Server\UndeclaredToolArguments;
use stdClass;

final class UndeclaredToolArgumentsTest extends Unit
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => ['id' => ['type' => 'integer'], 'data' => ['type' => 'object']],
    ];

    public function testDeclaredArgumentsAreAccepted(): void
    {
        $this->assertNull(UndeclaredToolArguments::refusal($this->tool(self::SCHEMA), ['id' => 1, 'data' => []]));
        $this->assertNull(UndeclaredToolArguments::refusal($this->tool(self::SCHEMA), []));
    }

    public function testAnUndeclaredArgumentIsNamedWithTheAcceptedOnes(): void
    {
        $this->assertSame(
            'Unknown argument(s): "vendorUnknown", "vendorOther". Accepted arguments: id, data. Nothing was done.',
            UndeclaredToolArguments::refusal(
                $this->tool(self::SCHEMA),
                ['id' => 1, 'vendorUnknown' => 1, 'vendorOther' => 2]
            )
        );
    }

    public function testArgumentsTheCallerInjectsAreNotRefused(): void
    {
        $tool = $this->tool(self::SCHEMA);

        $this->assertNull(UndeclaredToolArguments::refusal($tool, ['id' => 1, '_session' => 1], ['_session']));
        $this->assertSame(
            'Unknown argument(s): "vendorUnknown". Accepted arguments: id, data. Nothing was done.',
            UndeclaredToolArguments::refusal($tool, ['_session' => 1, 'vendorUnknown' => 1], ['_session'])
        );
    }

    public function testAnExplicitlyClosedSchemaIsChecked(): void
    {
        $this->assertNotNull(UndeclaredToolArguments::refusal(
            $this->tool(self::SCHEMA + ['additionalProperties' => false]),
            ['vendorUnknown' => 1]
        ));
    }

    public function testAToolWithoutParametersAcceptsNone(): void
    {
        foreach ([['properties' => new stdClass()], ['additionalProperties' => false]] as $schema) {
            $tool = $this->tool(['type' => 'object'] + $schema);
            $refusal = (string) UndeclaredToolArguments::refusal($tool, ['vendorUnknown' => 1]);

            $this->assertStringContainsString('Accepted arguments: (none).', $refusal, (string) json_encode($schema));
        }
    }

    public function testASchemaThatAllowsMoreArgumentsBindsWhateverComes(): void
    {
        foreach ([true, ['type' => 'string']] as $additional) {
            $this->assertNull(UndeclaredToolArguments::refusal(
                $this->tool(self::SCHEMA + ['additionalProperties' => $additional]),
                ['vendorUnknown' => 'x']
            ));
        }

        $open = $this->tool(['type' => 'object']);
        $this->assertNull(UndeclaredToolArguments::refusal($open, ['vendorUnknown' => 'x']));
    }

    /**
     * @param array<string, mixed> $inputSchema
     */
    private function tool(array $inputSchema): Tool
    {
        return new Tool('vendor_tool', null, $inputSchema, null, null);
    }
}
