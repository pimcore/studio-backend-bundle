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

namespace Pimcore\Bundle\StudioBackendBundle\Util\Constant;

/**
 * Mirrors the column width of `versions`.`coauthor` in core, so an overlong MCP server slug is rejected
 * instead of being truncated during the save.
 *
 * @internal
 */
final class VersionCoauthor
{
    public const string TYPE_MCP_SERVER = 'mcp-server';

    public const int MAX_COAUTHOR_LENGTH = 255;
}
