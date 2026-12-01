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

namespace Pimcore\Bundle\StudioBackendBundle\Element\Util\Trait;

use Closure;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use function array_key_exists;

/**
 * Checks the workspace permissions required by the generic element fields of an update/patch
 * request (move, rename, lock, properties) before any of them is applied.
 *
 * @internal
 */
trait ElementFieldPermissionTrait
{
    /**
     * @param Closure(int): ElementInterface $destinationLoader loads the new parent with the request's element type
     *
     * @throws ForbiddenException|NotFoundException
     */
    private function checkElementFieldPermissions(
        SecurityServiceInterface $securityService,
        ElementInterface $element,
        UserInterface $user,
        array $data,
        Closure $destinationLoader
    ): void {
        // Elements without a type-specific write check (e.g. data object folders) cannot be published,
        // so every update saves them and requires `save`.
        if (!$element instanceof Concrete && !$element instanceof Asset && !$element instanceof Document) {
            $securityService->hasElementPermission($element, $user, ElementPermissions::SAVE_PERMISSION);
        }

        if (array_key_exists('parentId', $data) && $data['parentId'] !== null) {
            $parentId = (int)$data['parentId'];
            if ($parentId !== $element->getParentId()) {
                // Studio moves by drag and drop with `settings` and by cut and paste with `rename`.
                try {
                    $securityService->hasElementPermission($element, $user, ElementPermissions::SETTINGS_PERMISSION);
                } catch (ForbiddenException) {
                    $securityService->hasElementPermission($element, $user, ElementPermissions::RENAME_PERMISSION);
                }

                $securityService->hasElementPermission(
                    $destinationLoader($parentId),
                    $user,
                    ElementPermissions::CREATE_PERMISSION
                );
            }
        }

        if (array_key_exists('key', $data) && $data['key'] !== $element->getKey()) {
            $securityService->hasElementPermission($element, $user, ElementPermissions::RENAME_PERMISSION);
        }

        foreach (['locked', 'childrenSortBy', 'childrenSortOrder'] as $settingsKey) {
            if (array_key_exists($settingsKey, $data)) {
                $securityService->hasElementPermission($element, $user, ElementPermissions::SETTINGS_PERMISSION);

                break;
            }
        }

        if (array_key_exists('properties', $data)) {
            $securityService->hasElementPermission($element, $user, ElementPermissions::PROPERTIES_PERMISSION);
        }
    }
}
