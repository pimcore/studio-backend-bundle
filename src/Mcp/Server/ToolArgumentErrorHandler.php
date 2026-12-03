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

namespace Pimcore\Bundle\StudioBackendBundle\Mcp\Server;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;

/**
 * Answers arguments that do not fit a tool as a tool error (isError) instead of the SDK's
 * JSON-RPC error -32602, so that the calling model sees the reason and can correct the call.
 * An argument the tool does not declare is refused the same way, before the tool runs.
 * An unknown tool stays a protocol error.
 *
 * @internal
 *
 * @implements RequestHandlerInterface<CallToolResult>
 */
final readonly class ToolArgumentErrorHandler implements RequestHandlerInterface
{
    /**
     * @param RequestHandlerInterface<CallToolResult> $inner the SDK's tools/call handler
     */
    public function __construct(
        private RequestHandlerInterface $inner,
        private RegistryInterface $registry,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $this->inner->supports($request);
    }

    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        if ($request instanceof CallToolRequest && $this->registry->hasTool($request->name)) {
            $tool = $this->registry->getTool($request->name)->tool;
            $refusal = UndeclaredToolArguments::refusal($tool, $request->arguments);
            if ($refusal !== null) {
                return new Response($request->getId(), CallToolResult::error([new TextContent($refusal)]));
            }
        }

        $result = $this->inner->handle($request, $session);

        if (!$result instanceof Error
            || $result->code !== Error::INVALID_PARAMS
            || !$request instanceof CallToolRequest
            || !$this->registry->hasTool($request->name)
        ) {
            return $result;
        }

        return new Response($request->getId(), CallToolResult::error([new TextContent($result->message)]));
    }
}
