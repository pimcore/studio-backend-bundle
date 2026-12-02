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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait;

use function is_array;
use function is_int;
use function is_string;

/**
 * @internal
 */
trait TargetIdTrait
{
    /**
     * A value or reference without an id names no target, so there is nothing to refuse.
     */
    private function namesNoTarget(mixed $reference): bool
    {
        return empty($reference) || (is_array($reference) && empty($reference['id']));
    }

    private function toTargetId(mixed $id): ?int
    {
        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            return (int) $id;
        }

        return null;
    }
}
