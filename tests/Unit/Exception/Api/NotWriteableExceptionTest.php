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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Exception\Api;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;

/**
 * @internal
 */
final class NotWriteableExceptionTest extends Unit
{
    public function testTheDefaultMessageNamesWhyTheWriteIsRefused(): void
    {
        // thrown on create, update and delete alike
        $exception = new NotWriteableException('Predefined Metadata');

        $this->assertSame(422, $exception->getStatusCode());
        $this->assertSame('Predefined Metadata is not writeable.', $exception->getMessage());
    }

    public function testAStorageFailureItWrapsStaysAServerError(): void
    {
        $exception = new NotWriteableException(
            'mcp_server',
            'MCP server "vendor-server" could not be deleted: unlink failed',
            new Exception('unlink failed')
        );

        $this->assertSame(500, $exception->getStatusCode());
    }

    public function testAGivenMessageIsKept(): void
    {
        $exception = new NotWriteableException('widget', 'Widget configuration (vendor_widget) is not writeable.');

        $this->assertSame(422, $exception->getStatusCode());
        $this->assertSame('Widget configuration (vendor_widget) is not writeable.', $exception->getMessage());
    }
}
