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

namespace Pimcore\Bundle\StudioBackendBundle\Mcp\Tool;

use function array_key_exists;
use function array_values;
use function count;
use function in_array;
use function is_array;

/**
 * Lets an optional tool parameter whose advertised default is null accept null.
 *
 * A #[Schema] attribute declares a parameter's type as a single string, which overrides the
 * nullable type the SDK would otherwise infer from the PHP signature. The declared type then
 * contradicts the `default: null` that the SDK still emits, and a client that honours the
 * advertised default is rejected by the schema that advertised it.
 *
 * Apply it where tools are registered with the MCP server, not per parameter. Also used by the
 * Pimcore Agent Bundle.
 *
 * @internal
 */
final class NullDefaultSchemaNormalizer
{
    private function __construct()
    {
        // static-only utility class, must not be instantiated
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        $properties = $schema['properties'] ?? null;
        if (!is_array($properties)) {
            return $schema;
        }

        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        foreach ($properties as $name => $property) {
            if (is_array($property) && !in_array($name, $required, true)) {
                $properties[$name] = self::allowNull($property);
            }
        }

        $schema['properties'] = $properties;

        return $schema;
    }

    /**
     * @param array<string, mixed> $property
     *
     * @return array<string, mixed>
     */
    private static function allowNull(array $property): array
    {
        $declared = $property['type'] ?? null;
        if ($declared === null || !array_key_exists('default', $property) || $property['default'] !== null) {
            return $property;
        }

        $types = is_array($declared) ? array_values($declared) : [$declared];
        if (!in_array('null', $types, true)) {
            $types[] = 'null';
        }

        $property['type'] = count($types) === 1 ? $types[0] : $types;

        return $property;
    }
}
