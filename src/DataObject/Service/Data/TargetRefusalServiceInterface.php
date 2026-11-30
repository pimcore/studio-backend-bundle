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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data;

use Closure;
use Pimcore\Model\Element\ValidationException;

/**
 * A relation or image target which was sent and cannot be stored is refused: leaving it out would remove the stored
 * value while the write reports success.
 *
 * @internal
 */
interface TargetRefusalServiceInterface
{
    /**
     * Does nothing while running within runWithoutRefusal().
     *
     * @throws ValidationException
     */
    public function refuse(string $fieldName, mixed $target): void;

    /**
     * For reads which apply unsaved editor data, so that nothing is written: targets which cannot be stored are left
     * out instead of refused.
     */
    public function runWithoutRefusal(Closure $callback): void;
}
