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
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Exception\ToolCallException;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Server\DeclaredArgumentsReferenceHandler;
use stdClass;

final class DeclaredArgumentsReferenceHandlerTest extends Unit
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => ['id' => ['type' => 'integer'], 'data' => ['type' => 'object']],
    ];

    private RecordingReferenceHandler $inner;

    protected function setUp(): void
    {
        $this->inner = new RecordingReferenceHandler();
    }

    public function testDeclaredArgumentsAndTheSdkContextReachTheTool(): void
    {
        $arguments = ['id' => 1, 'data' => [], '_session' => new stdClass(), '_request' => new stdClass()];

        $this->assertSame('ran', $this->handler()->handle($this->tool(self::SCHEMA), $arguments));
        $this->assertSame([$arguments], $this->inner->calls);
    }

    public function testAnUndeclaredArgumentIsRefusedNamingItAndTheAcceptedOnes(): void
    {
        try {
            $this->handler()->handle($this->tool(self::SCHEMA), ['id' => 1, 'vendorUnknown' => 1, 'vendorOther' => 2]);
            $this->fail('An undeclared argument must be refused.');
        } catch (ToolCallException $e) {
            $this->assertSame(
                'Unknown argument(s): "vendorUnknown", "vendorOther". Accepted arguments: id, data. Nothing was done.',
                $e->getMessage()
            );
        }

        $this->assertSame([], $this->inner->calls);
    }

    public function testAToolWithoutParametersAcceptsNone(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Accepted arguments: (none).');

        $this->handler()->handle($this->tool(['type' => 'object', 'properties' => new stdClass()]), ['vendorUnknown' => 1]);
    }

    public function testASchemaThatAllowsMoreArgumentsBindsWhateverComes(): void
    {
        foreach ([true, ['type' => 'string']] as $additional) {
            $schema = self::SCHEMA + ['additionalProperties' => $additional];

            $this->assertSame('ran', $this->handler()->handle($this->tool($schema), ['vendorUnknown' => 'x']));
        }

        $this->assertCount(2, $this->inner->calls);
    }

    public function testAnExplicitlyClosedSchemaIsChecked(): void
    {
        $this->expectException(ToolCallException::class);

        $this->handler()->handle($this->tool(self::SCHEMA + ['additionalProperties' => false]), ['vendorUnknown' => 1]);
    }

    public function testAReferenceThatIsNoToolPassesThrough(): void
    {
        $this->assertSame('ran', $this->handler()->handle(new ElementReference(static fn (): null => null), ['vendorUnknown' => 1]));
    }

    private function handler(): DeclaredArgumentsReferenceHandler
    {
        return new DeclaredArgumentsReferenceHandler($this->inner);
    }

    /**
     * @param array<string, mixed> $inputSchema
     */
    private function tool(array $inputSchema): ToolReference
    {
        return new ToolReference(
            new Tool('vendor_tool', null, $inputSchema, null, null),
            static fn (): null => null,
        );
    }
}

final class RecordingReferenceHandler implements ReferenceHandlerInterface
{
    /**
     * @var list<array<string, mixed>>
     */
    public array $calls = [];

    public function handle(ElementReference $reference, array $arguments): mixed
    {
        $this->calls[] = $arguments;

        return 'ran';
    }
}
