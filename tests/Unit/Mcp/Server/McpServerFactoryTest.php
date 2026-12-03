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
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Server;
use Mcp\Server\Session\SessionInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Context\McpCallContext;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Dto\McpServerAccess;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Dto\McpServerDefinition;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Registry\McpToolReference;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Registry\McpToolRegistryInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Server\McpServerFactory;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Server\ToolArgumentErrorHandler;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Tool\Builtin\PingTool;
use Pimcore\Model\Version\CoauthorContext;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class McpServerFactoryTest extends Unit
{
    public function testBuildsAServerFromAssignedTools(): void
    {
        $server = $this->factory()->createServer($this->definition(['ping']));

        $this->assertInstanceOf(Server::class, $server);
    }

    public function testCachesTheServerPerDefinitionId(): void
    {
        $factory = $this->factory();
        $definition = $this->definition(['ping']);

        $this->assertSame($factory->createServer($definition), $factory->createServer($definition));
    }

    public function testUnknownToolIsSkippedNotFatal(): void
    {
        // 'nope' resolves to null in the registry; the server still builds.
        $server = $this->factory()->createServer($this->definition(['ping', 'nope']));

        $this->assertInstanceOf(Server::class, $server);
    }

    public function testEveryToolCallOfTheBuiltServerRunsWithTheServerSlugAsMcpServerCoauthor(): void
    {
        $coauthorContext = new CoauthorContext();
        $mcpCallContext = new McpCallContext();
        $tool = new RecordingCoauthorTool($coauthorContext, $mcpCallContext);

        $registry = $this->createMock(McpToolRegistryInterface::class);
        $registry->method('get')->willReturn(new McpToolReference(
            name: 'record',
            title: 'Record',
            description: 'Records the coauthor state of the call.',
            annotations: new ToolAnnotations(readOnlyHint: false),
            outputSchema: null,
            className: RecordingCoauthorTool::class,
            method: 'execute',
        ));
        $registry->method('getLocator')->willReturn(new ServiceLocator([
            RecordingCoauthorTool::class => static fn (): RecordingCoauthorTool => $tool,
        ]));
        $factory = new McpServerFactory(
            $registry,
            new Psr16Cache(new ArrayAdapter()),
            new NullLogger(),
            $coauthorContext,
            $mcpCallContext,
        );

        $referenceHandler = $this->referenceHandlerOf($factory->createServer($this->definition(['record'])));
        $referenceHandler->handle(
            new ElementReference([RecordingCoauthorTool::class, 'execute']),
            ['_session' => $this->createMock(SessionInterface::class)]
        );

        $this->assertSame(['mcp-server', 'demo', true], $tool->seen);
        $this->assertFalse($coauthorContext->isActive());
        $this->assertFalse($mcpCallContext->isInMcpCall());
    }

    public function testArgumentsThatDoNotFitAreAnsweredAsAToolError(): void
    {
        $server = $this->argumentServer();

        foreach ([['limit' => 'ten'], ['filter' => []], ['filter' => ['a']], ['limit' => 99999999999999999999.0]] as $arguments) {
            $result = $this->call($server, 'arguments', $arguments);

            $this->assertInstanceOf(Response::class, $result, (string) json_encode($arguments));
            $this->assertTrue($result->result->isError, (string) json_encode($arguments));
            $this->assertStringContainsString(
                (string) array_key_first($arguments),
                $result->result->content[0]->text
            );
        }
    }

    public function testAnEmptyObjectAndExplicitNullsReachTheTool(): void
    {
        $server = $this->argumentServer();

        $filter = new stdClass();
        $filter->name = new stdClass();
        foreach ([['filter' => new stdClass()], ['filter' => null, 'limit' => null], ['filter' => $filter]] as $arguments) {
            $result = $this->call($server, 'arguments', $arguments);

            $this->assertInstanceOf(Response::class, $result);
            $this->assertFalse($result->result->isError, (string) json_encode($arguments));
        }

        // An array parameter receives arrays at every level.
        $this->assertSame('{"filter":{"name":[]},"limit":null}', $result->result->content[0]->text);
    }

    public function testAnUndeclaredArgumentIsRefusedAndTheToolDoesNotRun(): void
    {
        $tool = new RecordingArgumentTool();
        $server = $this->serverWithTool('record', $tool);

        $result = $this->call($server, 'record', ['limit' => 1, 'vendorUnknown' => 'x']);

        $this->assertInstanceOf(Response::class, $result);
        $this->assertTrue($result->result->isError);
        $this->assertSame(
            'Unknown argument(s): "vendorUnknown". Accepted arguments: filter, limit. Nothing was done.',
            $result->result->content[0]->text
        );
        $this->assertSame(0, $tool->calls);
    }

    public function testAnArgumentToAToolWithoutParametersIsRefused(): void
    {
        $server = $this->factory()->createServer($this->definition(['ping']));

        $result = $this->call($server, 'ping', ['vendorUnknown' => 1]);

        $this->assertInstanceOf(Response::class, $result);
        $this->assertTrue($result->result->isError);
        $this->assertStringContainsString('Accepted arguments: (none).', $result->result->content[0]->text);
    }

    public function testDeclaredArgumentsReachTheTool(): void
    {
        $tool = new RecordingArgumentTool();

        $result = $this->call($this->serverWithTool('record', $tool), 'record', ['limit' => 3]);

        $this->assertInstanceOf(Response::class, $result);
        $this->assertFalse($result->result->isError);
        $this->assertSame(1, $tool->calls);
    }

    public function testAnUnknownToolStaysAProtocolError(): void
    {
        $result = $this->call($this->argumentServer(), 'nope', []);

        $this->assertInstanceOf(Error::class, $result);
        $this->assertSame(Error::INVALID_PARAMS, $result->code);
    }

    public function testACrashingToolStaysAProtocolError(): void
    {
        $result = $this->call($this->serverWithTool('crash', new CrashingTool()), 'crash', []);

        $this->assertInstanceOf(Error::class, $result);
        $this->assertSame(Error::INTERNAL_ERROR, $result->code);
    }

    private function argumentServer(): Server
    {
        return $this->serverWithTool('arguments', new ArgumentEchoTool());
    }

    private function serverWithTool(string $name, object $tool): Server
    {
        $registry = $this->createMock(McpToolRegistryInterface::class);
        $registry->method('get')->willReturn(new McpToolReference(
            name: $name,
            title: ucfirst($name),
            description: 'Test tool.',
            annotations: new ToolAnnotations(readOnlyHint: true),
            outputSchema: null,
            className: $tool::class,
            method: 'execute',
        ));
        $registry->method('getLocator')->willReturn(new ServiceLocator([
            $tool::class => static fn (): object => $tool,
        ]));

        return (new McpServerFactory(
            $registry,
            new Psr16Cache(new ArrayAdapter()),
            new NullLogger(),
            new CoauthorContext(),
            new McpCallContext(),
        ))->createServer($this->definition([$name]));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(Server $server, string $tool, array $arguments): Response|Error
    {
        $request = (new CallToolRequest($tool, $arguments))->withId(1);

        return $this->toolCallHandlerOf($server)->handle($request, $this->createMock(SessionInterface::class));
    }

    /**
     * The handler that serves tools/call: the first one of the built server that supports it.
     */
    private function toolCallHandlerOf(Server $server): RequestHandlerInterface
    {
        $protocol = (new ReflectionProperty($server, 'protocol'))->getValue($server);
        $request = (new CallToolRequest('any', []))->withId(1);

        foreach ((new ReflectionProperty($protocol, 'requestHandlers'))->getValue($protocol) as $handler) {
            if ($handler->supports($request)) {
                return $handler;
            }
        }

        $this->fail('The built server has no call-tool handler.');
    }

    /**
     * The SDK keeps the handler private; read it from the call-tool handler of the built server.
     */
    private function referenceHandlerOf(Server $server): ReferenceHandlerInterface
    {
        $handler = $this->toolCallHandlerOf($server);
        $this->assertInstanceOf(ToolArgumentErrorHandler::class, $handler);
        $callToolHandler = (new ReflectionProperty($handler, 'inner'))->getValue($handler);
        $this->assertInstanceOf(CallToolHandler::class, $callToolHandler);

        return (new ReflectionProperty($callToolHandler, 'referenceHandler'))->getValue($callToolHandler);
    }

    private function factory(): McpServerFactory
    {
        $registry = $this->createMock(McpToolRegistryInterface::class);
        $registry->method('get')->willReturnCallback(
            static fn (string $name): ?McpToolReference => $name === 'ping'
                ? new McpToolReference(
                    name: 'ping',
                    title: 'Ping',
                    description: 'Liveness check.',
                    annotations: new ToolAnnotations(readOnlyHint: true),
                    outputSchema: null,
                    className: PingTool::class,
                    method: 'execute',
                )
                : null
        );
        $registry->method('getLocator')->willReturn(new ServiceLocator([
            PingTool::class => static fn (): PingTool => new PingTool(),
        ]));

        return new McpServerFactory(
            $registry,
            new Psr16Cache(new ArrayAdapter()),
            new NullLogger(),
            new CoauthorContext(),
            new McpCallContext(),
        );
    }

    /**
     * @param list<string> $toolIds
     */
    private function definition(array $toolIds): McpServerDefinition
    {
        return new McpServerDefinition(
            id: 'demo',
            displayName: 'Demo',
            description: 'Demo server',
            toolIds: $toolIds,
            scopes: ['mcp:read'],
            enabled: true,
            access: new McpServerAccess(shareGlobal: true),
        );
    }
}

/**
 * A write tool as a test double: it records the coauthor state it runs in, and sets nothing itself.
 */
final class RecordingCoauthorTool
{
    /**
     * @var list<mixed>
     */
    public array $seen = [];

    public function __construct(
        private readonly CoauthorContext $coauthorContext,
        private readonly McpCallContext $mcpCallContext,
    ) {
    }

    public function execute(): string
    {
        $this->seen = [
            $this->coauthorContext->getType(),
            $this->coauthorContext->getCoauthor(),
            $this->mcpCallContext->isInMcpCall(),
        ];

        return 'done';
    }
}

/**
 * A tool that fails on its own, whatever it is called with.
 */
final class CrashingTool
{
    public function execute(): string
    {
        throw new RuntimeException('boom');
    }
}

/**
 * A tool with an optional object and an optional integer parameter, as the bundles declare them.
 */
final class ArgumentEchoTool
{
    /**
     * @param array<string, mixed>|null $filter
     */
    public function execute(
        #[Schema(type: 'object')] ?array $filter = null,
        #[Schema(type: 'integer')] ?int $limit = null,
    ): CallToolResult {
        return new CallToolResult([new TextContent((string) json_encode(['filter' => $filter, 'limit' => $limit]))]);
    }
}

/**
 * Counts its calls, to tell a refused call from one that ran.
 */
final class RecordingArgumentTool
{
    public int $calls = 0;

    /**
     * @param array<string, mixed>|null $filter
     */
    public function execute(
        #[Schema(type: 'object')] ?array $filter = null,
        #[Schema(type: 'integer')] ?int $limit = null,
    ): string {
        ++$this->calls;

        return 'done';
    }
}
