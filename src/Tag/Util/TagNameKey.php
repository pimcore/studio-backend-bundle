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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Util;

use function rtrim;

/**
 * @internal
 */
final class TagNameKey
{
    /**
     * The key under which the unique index of the tags table on (idPath, name) compares two sibling names: case and
     * bytes count, trailing spaces do not, because `utf8mb4_bin` is a PAD SPACE collation.
     */
    public static function of(string $name): string
    {
        return rtrim($name, ' ');
    }
}
