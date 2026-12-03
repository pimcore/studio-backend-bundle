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

use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Exception\ToolCallException;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function is_array;
use function sprintf;

/**
 * Refuses a tool call with an argument the tool's input schema does not declare: the SDK binds
 * arguments by parameter name and drops any other one, so the tool would run without it and the
 * call would report success.
 *
 * @internal
 */
final readonly class DeclaredArgumentsReferenceHandler implements ReferenceHandlerInterface
{
    // what the SDK's CallToolHandler adds to the caller's arguments
    private const array SDK_CONTEXT_ARGUMENTS = ['_session', '_request'];

    public function __construct(
        private ReferenceHandlerInterface $inner,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function handle(ElementReference $reference, array $arguments): mixed
    {
        $accepted = $reference instanceof ToolReference ? self::declaredArguments($reference->tool->inputSchema) : null;
        if ($accepted !== null) {
            $unknown = array_values(array_diff(
                array_map('strval', array_keys($arguments)),
                $accepted,
                self::SDK_CONTEXT_ARGUMENTS,
            ));
            if ($unknown !== []) {
                throw new ToolCallException(sprintf(
                    'Unknown argument(s): "%s". Accepted arguments: %s. Nothing was done.',
                    implode('", "', $unknown),
                    $accepted === [] ? '(none)' : implode(', ', $accepted),
                ));
            }
        }

        return $this->inner->handle($reference, $arguments);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>|null the argument names, null for a schema that binds whatever comes
     */
    private static function declaredArguments(array $schema): ?array
    {
        if (!array_key_exists('properties', $schema) || ($schema['additionalProperties'] ?? false) !== false) {
            return null;
        }

        // an empty object schema arrives as stdClass
        return is_array($schema['properties']) ? array_map('strval', array_keys($schema['properties'])) : [];
    }
}
