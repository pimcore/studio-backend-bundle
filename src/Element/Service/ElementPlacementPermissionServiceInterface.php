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

namespace Pimcore\Bundle\StudioBackendBundle\Element\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
interface ElementPlacementPermissionServiceInterface
{
    /**
     * Checks the workspace permissions for the changes of an element's place in the tree contained in the data.
     * A new key requires `rename`. A new parent requires `create` on that parent and `settings` or `rename` on the
     * element. Key and parent equal to the element's current ones are not checked, so the element has to be passed
     * as it is stored. `locked` of any element, and `index`, `childrenSortBy` and `childrenSortOrder` of a data object
     * or document, require `settings` whenever they are contained in the data, whatever their value.
     *
     * @throws ForbiddenException|NotFoundException
     */
    public function checkPlacementPermissions(ElementInterface $element, array $data, UserInterface $user): void;
}
