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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Mcp\Controller;

use Codeception\Test\Unit;
use Http\Discovery\Psr17Factory;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Context\McpCallContext;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Controller\McpServerController;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Dto\McpServerAccess;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Dto\McpServerDefinition;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Registry\McpToolRegistryInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Repository\McpServerConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Security\McpServerAccessResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Security\McpToolCallScopeGuardInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Server\McpServerFactory;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version\CoauthorContext;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use function json_decode;
use function json_encode;

/**
 * The controller with the real server and transport: which protocol revisions an endpoint answers.
 */
final class McpServerControllerProtocolTest extends Unit
{
    private const string SLUG = 'pme-server';

    private const string STATELESS_REVISION = '2026-07-28';

    /**
     * @var list<string>
     */
    private array $warnings = [];

    public function testAHandshakeRequestIsAnsweredWithoutAWarning(): void
    {
        $response = $this->send($this->initialize());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('2025-11-25', $this->decode($response)['result']['protocolVersion']);
        $this->assertSame([], $this->warnings);
    }

    public function testAnUnknownProtocolVersionHeaderIsRefused(): void
    {
        $this->assertUnsupportedVersion($this->send($this->initialize(), '1999-01-01'));
        $this->assertSame([], $this->warnings);
    }

    public function testTheStatelessRevisionIsRefused(): void
    {
        $discover = [
            'method' => 'server/discover',
            'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => self::STATELESS_REVISION]],
        ];

        // as a client of that revision sends it, and with the body alone naming it
        $this->assertUnsupportedVersion($this->send($discover, self::STATELESS_REVISION));
        $this->assertUnsupportedVersion($this->send($discover));
        $this->assertSame([], $this->warnings);
    }

    public function testTheStatelessRevisionNamedByTheHeaderAloneIsRefused(): void
    {
        $response = $this->send($this->initialize(), self::STATELESS_REVISION);

        // not a request of that revision, so the SDK reports the member it lacks
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame(-32602, $this->decode($response)['error']['code']);
        $this->assertSame([], $this->warnings);
    }

    private function assertUnsupportedVersion(Response $response): void
    {
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(-32022, $this->decode($response)['error']['code']);
        $this->assertNotContains(self::STATELESS_REVISION, $this->decode($response)['error']['data']['supported']);
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(): array
    {
        return [
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'test', 'version' => '1'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function send(array $message, ?string $versionHeader = null): Response
    {
        $server = [
            'REQUEST_METHOD' => Request::METHOD_POST,
            'HTTP_HOST' => 'localhost',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ];
        if ($versionHeader !== null) {
            $server['HTTP_MCP_PROTOCOL_VERSION'] = $versionHeader;
        }
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1] + $message);

        return $this->controller()(new Request([], [], [], [], [], $server, $body), self::SLUG);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function controller(): McpServerController
    {
        $definition = new McpServerDefinition(self::SLUG, 'Server', '', [], [], true, new McpServerAccess());

        $repository = $this->createMock(McpServerConfigRepositoryInterface::class);
        $repository->method('list')->willReturn([$definition]);

        $accessResolver = $this->createMock(McpServerAccessResolverInterface::class);
        $accessResolver->method('isAllowed')->willReturn(true);

        $security = $this->createMock(SecurityServiceInterface::class);
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn(7);

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        $registry = $this->createMock(McpToolRegistryInterface::class);
        $registry->method('getLocator')->willReturn(new ServiceLocator([]));

        $logger = new class($this->warnings) extends AbstractLogger {
            /**
             * @param list<string> $warnings
             */
            public function __construct(private array &$warnings)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };

        $psr17 = new Psr17Factory();

        return new McpServerController(
            $repository,
            new McpServerFactory(
                $registry,
                new Psr16Cache(new ArrayAdapter()),
                $logger,
                new CoauthorContext(),
                new McpCallContext(),
            ),
            $accessResolver,
            $this->createMock(McpToolCallScopeGuardInterface::class),
            $security,
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
            new HttpFoundationFactory(),
            $psr17,
            $psr17,
            $logger,
        );
    }
}
