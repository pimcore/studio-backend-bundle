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

use Mcp\Schema\Tool;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function is_array;
use function sprintf;

/**
 * The SDK binds tool arguments by parameter name and drops any other one, so the tool would run
 * without it and the call would report success.
 *
 * Every MCP server that serves Pimcore tools calls this one check, so that they refuse the same calls
 * with the same message.
 */
final class UndeclaredToolArguments
{
    /**
     * @param array<array-key, mixed> $arguments
     * @param list<string> $injected names the caller adds to the arguments itself, never refused
     *
     * @return string|null the refusal naming the undeclared arguments and the accepted ones, null when all are declared
     */
    public static function refusal(Tool $tool, array $arguments, array $injected = []): ?string
    {
        $accepted = self::declaredArguments($tool->inputSchema);
        if ($accepted === null) {
            return null;
        }

        $unknown = array_values(array_diff(array_map('strval', array_keys($arguments)), $accepted, $injected));
        if ($unknown === []) {
            return null;
        }

        return sprintf(
            'Unknown argument(s): "%s". Accepted arguments: %s. Nothing was done.',
            implode('", "', $unknown),
            $accepted === [] ? '(none)' : implode(', ', $accepted),
        );
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>|null the argument names, null for a schema that binds whatever comes
     */
    private static function declaredArguments(array $schema): ?array
    {
        $additional = $schema['additionalProperties'] ?? null;
        if ($additional !== null && $additional !== false) {
            return null;
        }

        if (!array_key_exists('properties', $schema)) {
            return $additional === false ? [] : null;
        }

        // an empty object schema arrives as stdClass
        return is_array($schema['properties']) ? array_map('strval', array_keys($schema['properties'])) : [];
    }
}
