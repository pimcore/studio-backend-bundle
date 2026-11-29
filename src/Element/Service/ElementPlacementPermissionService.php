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

use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use function array_intersect_key;
use function array_key_exists;

/**
 * @internal
 */
final readonly class ElementPlacementPermissionService implements ElementPlacementPermissionServiceInterface
{
    use ElementProviderTrait;

    private const string KEY = 'key';

    private const string PARENT_ID = 'parentId';

    private const string LOCKED = 'locked';

    /**
     * Only data objects and documents have a position and a children sort.
     */
    private const array POSITION_SETTINGS = [
        'index' => true,
        'childrenSortBy' => true,
        'childrenSortOrder' => true,
    ];

    public function __construct(
        private SecurityServiceInterface $securityService,
        private ServiceResolverInterface $serviceResolver,
    ) {
    }

    public function checkPlacementPermissions(ElementInterface $element, array $data, UserInterface $user): void
    {
        $this->checkTreeSettingsPermission($element, $data, $user);

        if (isset($data[self::KEY]) && (string) $data[self::KEY] !== (string) $element->getKey()) {
            $this->securityService->hasElementPermission($element, $user, ElementPermissions::RENAME_PERMISSION);
        }

        if (!isset($data[self::PARENT_ID]) || (int) $data[self::PARENT_ID] === $element->getParentId()) {
            return;
        }

        $this->checkMovePermission($element, $user);

        $parent = $this->getElement(
            $this->serviceResolver,
            $this->getElementType($element, true),
            (int) $data[self::PARENT_ID]
        );
        $this->securityService->hasElementPermission($parent, $user, ElementPermissions::CREATE_PERMISSION);
    }

    /**
     * The presence of a name counts, not its value: `locked: null` unlocks, and an unchanged position or sort method
     * still renumbers other elements.
     *
     * @throws ForbiddenException
     */
    private function checkTreeSettingsPermission(ElementInterface $element, array $data, UserInterface $user): void
    {
        $setsPosition = ($element instanceof AbstractObject || $element instanceof Document)
            && array_intersect_key($data, self::POSITION_SETTINGS) !== [];

        if ($setsPosition || array_key_exists(self::LOCKED, $data)) {
            $this->securityService->hasElementPermission($element, $user, ElementPermissions::SETTINGS_PERMISSION);
        }
    }

    /**
     * Studio offers drag and drop with `settings` and cut and paste with `rename`, so either one allows a move.
     *
     * @throws ForbiddenException
     */
    private function checkMovePermission(ElementInterface $element, UserInterface $user): void
    {
        try {
            $this->securityService->hasElementPermission($element, $user, ElementPermissions::SETTINGS_PERMISSION);
        } catch (ForbiddenException) {
            $this->securityService->hasElementPermission($element, $user, ElementPermissions::RENAME_PERMISSION);
        }
    }
}
