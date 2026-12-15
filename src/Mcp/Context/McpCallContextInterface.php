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

namespace Pimcore\Bundle\StudioBackendBundle\Mcp\Context;

/**
 * Marks that the current code runs inside an MCP tool call. The configured servers of this bundle wrap each
 * tool call in {@see self::run()}; the Agent bundle's endpoints do the same.
 */
interface McpCallContextInterface
{
    /**
     * True while a callback passed to {@see self::run()} is executing.
     */
    public function isInMcpCall(): bool;

    /**
     * Runs $callback marked as an MCP tool call; the marker is removed afterwards, also when $callback throws.
     *
     * @template T
     *
     * @param-immediately-invoked-callable $callback
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function run(callable $callback): mixed;
}
