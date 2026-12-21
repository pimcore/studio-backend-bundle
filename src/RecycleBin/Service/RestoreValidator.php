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

use Error;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseErrorKeys;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Recyclebin\Item;
use Pimcore\Model\UserInterface;
use Pimcore\Tool\Serialize;
use Pimcore\Tool\Storage;
use function sprintf;

/**
 * @internal
 */
final readonly class RestoreValidator implements RestoreValidatorInterface
{
    public function __construct(
        private ElementServiceInterface $elementService,
        private SecurityServiceInterface $securityService
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function validateRestore(int $itemId, Item $item, UserInterface $user): void
    {
        $storedElement = $this->getStoredElement($item);
        $this->validateParentPermission($storedElement, $user);
        $this->validateNoLongerExists($itemId, $item, $storedElement);
    }

    /**
     * Checked explicitly, because the core check only runs when a user is logged in (not in background workers).
     *
     * @throws ForbiddenException
     */
    private function validateParentPermission(ElementInterface $storedElement, UserInterface $user): void
    {
        $parent = $storedElement->getParent();
        if ($parent === null) {
            return;
        }

        $this->securityService->hasElementPermission($parent, $user, ElementPermissions::PUBLISH_PERMISSION);
    }

    /**
     * @throws EnvironmentException
     */
    private function getStoredElement(Item $item): ElementInterface
    {
        try {
            return $item->getElement();
        } catch (Error) {
            // Not populated when the item is loaded by id (uninitialized property); read it from storage instead.
        }

        try {
            $element = Serialize::unserialize(
                Storage::get('recycle_bin')->read($item->getStorageFile()),
                true
            );
        } catch (Exception $e) {
            throw new EnvironmentException(
                $e->getMessage(),
                HttpResponseErrorKeys::RECYCLE_BIN_RESTORE->value,
                $e
            );
        }

        if (!$element instanceof ElementInterface) {
            throw new EnvironmentException(
                'Could not load the stored element of recycle bin item ' . $item->getId(),
                HttpResponseErrorKeys::RECYCLE_BIN_RESTORE->value
            );
        }

        return $element;
    }

    /**
     * @throws EnvironmentException
     */
    private function validateNoLongerExists(int $itemId, Item $item, ElementInterface $element): void
    {
        $elementId = $element->getId();
        if ($elementId !== null && $this->elementExists($item->getType(), $elementId)) {
            throw new EnvironmentException(
                sprintf(
                    'Recycle bin item %s cannot be restored, because element %s still exists',
                    $itemId,
                    $elementId
                ),
                HttpResponseErrorKeys::RECYCLE_BIN_RESTORE->value
            );
        }

        foreach ($this->getStoredChildren($element) as $child) {
            $this->validateNoLongerExists($itemId, $item, $child);
        }
    }

    private function elementExists(string $elementType, int $elementId): bool
    {
        try {
            $this->elementService->getElementById($elementType, $elementId);
        } catch (NotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * Same children as restored by the core recycle bin item.
     *
     * @return iterable<ElementInterface>
     */
    private function getStoredChildren(ElementInterface $element): iterable
    {
        return match (true) {
            $element instanceof AbstractObject => $element->getChildren(DataObject::$types, true),
            $element instanceof Document => $element->getChildren(true),
            $element instanceof Asset => $element->getChildren(),
            default => [],
        };
    }
}
