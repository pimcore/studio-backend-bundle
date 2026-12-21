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

namespace Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Model\Element\Recyclebin\Item;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
interface RestoreValidatorInterface
{
    /**
     * The restored element is put back below its parent, so the user needs publish permission on it. Core restores
     * the stored elements with their original IDs: if one of them still exists, the restore would overwrite (and
     * rename) the live element instead of bringing back a deleted one, so it is refused.
     *
     * @throws EnvironmentException|ForbiddenException
     */
    public function validateRestore(int $itemId, Item $item, UserInterface $user): void;
}
