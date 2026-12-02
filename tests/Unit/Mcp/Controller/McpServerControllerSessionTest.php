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
use Mcp\Server\Server;
use Mcp\Server\Session\InMemorySessionStore;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Controller\McpServerController;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Dto\McpServerAccess;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Dto\McpServerDefinition;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Repository\McpServerConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Security\McpServerAccessResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Security\McpToolCallScopeGuardInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Server\McpServerFactoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use function json_encode;

/**
 * An MCP session serves the user who opened it, through the controller and the SDK's own transport and sessions.
 */
final class McpServerControllerSessionTest extends Unit
{
    private const string SLUG = 'pme-server';

    private const int OWNER = 11;

    private const int OTHER_USER = 12;

    private InMemorySessionStore $sessions;

    protected function _before(): void
    {
        $this->sessions = new InMemorySessionStore();
    }

    public function testTheUserWhoOpenedTheSessionKeepsUsingIt(): void
    {
        $sessionId = $this->open(self::OWNER);

        self::assertSame(200, $this->ping(self::OWNER, $sessionId)->getStatusCode());
        self::assertSame(200, $this->end(self::OWNER, $sessionId)->getStatusCode());
    }

    public function testAnotherUserCannotUseTheSession(): void
    {
        $sessionId = $this->open(self::OWNER);

        self::assertSame(404, $this->ping(self::OTHER_USER, $sessionId)->getStatusCode());
        self::assertSame(200, $this->ping(self::OWNER, $sessionId)->getStatusCode());
    }

    public function testAnotherUserCannotEndTheSession(): void
    {
        $sessionId = $this->open(self::OWNER);

        self::assertSame(404, $this->end(self::OTHER_USER, $sessionId)->getStatusCode());
        self::assertSame(200, $this->ping(self::OWNER, $sessionId)->getStatusCode());
    }

    private function open(int $userId): string
    {
        $response = $this->send($userId, 'POST', null, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => [],
                'clientInfo' => ['name' => 'test', 'version' => '1'],
            ],
        ]);

        $sessionId = $response->headers->get('Mcp-Session-Id');
        self::assertNotNull($sessionId);

        return $sessionId;
    }

    private function ping(int $userId, string $sessionId): Response
    {
        return $this->send($userId, 'POST', $sessionId, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
    }

    private function end(int $userId, string $sessionId): Response
    {
        return $this->send($userId, 'DELETE', $sessionId, null);
    }

    /**
     * @param array<string, mixed>|null $message
     */
    private function send(int $userId, string $method, ?string $sessionId, ?array $message): Response
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'HTTP_HOST' => 'localhost',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ];
        if ($sessionId !== null) {
            $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $body = $message === null ? '' : json_encode($message);

        return $this->controller($userId)(new Request([], [], [], [], [], $server, $body), self::SLUG);
    }

    private function controller(int $userId): McpServerController
    {
        $definition = new McpServerDefinition(self::SLUG, 'Server', '', [], [], true, new McpServerAccess());
        $user = $this->createStub(UserInterface::class);
        $user->method('getId')->willReturn($userId);
        $factory = new Psr17Factory();

        return new McpServerController(
            $this->createConfiguredStub(McpServerConfigRepositoryInterface::class, ['list' => [$definition]]),
            $this->createConfiguredStub(McpServerFactoryInterface::class, ['createServer' => $this->server()]),
            $this->createConfiguredStub(McpServerAccessResolverInterface::class, ['isAllowed' => true]),
            $this->createStub(McpToolCallScopeGuardInterface::class),
            $this->createConfiguredStub(SecurityServiceInterface::class, ['getCurrentUser' => $user]),
            new PsrHttpFactory($factory, $factory, $factory, $factory),
            new HttpFoundationFactory(),
            $factory,
            $factory,
            new NullLogger(),
        );
    }

    private function server(): Server
    {
        return Server::builder()
            ->setServerInfo('test', '1')
            ->setSession(sessionStore: $this->sessions)
            ->build();
    }
}
