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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Schema\RelocatedItem;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
interface RestoreItemServiceInterface
{
    /**
     * Restores elements whose parent is missing into the fallback folder, the given user (default: the current
     * user) needs the publish permission on it, as core's restore requires on the parent. The user always needs the
     * publish permission on the parent of the restored element. An item whose stored element, or one of its stored
     * children, still exists is refused, because core's restore would overwrite the live element.
     *
     * @return RelocatedItem[] the elements restored into the fallback folder
     *
     * @throws EnvironmentException|ForbiddenException|InvalidElementTypeException|NotFoundException|UserNotFoundException
     */
    public function restoreItem(int $id, ?UserInterface $user = null): array;
}
