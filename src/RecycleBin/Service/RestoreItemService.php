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
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\RecycleBin\ItemResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Version\VersionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Hydrator\RelocatedItemHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Schema\RelocatedItem;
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
use function array_map;
use function sprintf;
use function str_contains;

/**
 * @internal
 */
final readonly class RestoreItemService implements RestoreItemServiceInterface
{
    private const array MISSING_PARENT_MESSAGES = [
        'ParentID is mandatory and can´t be null',
        'ParentID not found.',
    ];

    public function __construct(
        private ItemResolverInterface $itemResolver,
        private RelocatedItemHydratorInterface $relocatedItemHydrator,
        private RestoreContextInterface $restoreContext,
        private SecurityServiceInterface $securityService,
        private SynchronousProcessingServiceInterface $synchronousProcessing,
        private VersionResolverInterface $versionResolver,
        private ElementServiceInterface $elementService,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function restoreItem(int $id, ?UserInterface $user = null): array
    {
        $syncProcessingEnabled = $this->synchronousProcessing->isEnabled();
        $versioningEnabled = $this->versionResolver->isEnabled();
        $item = $this->itemResolver->getById($id);
        if (!$item instanceof Item) {
            throw new NotFoundException('recycle bin item', $id);
        }

        $user ??= $this->securityService->getCurrentUser();
        $storedElement = $this->getStoredElement($item);
        $this->validateParentPermission($storedElement, $user);
        $this->validateNoLongerExists($id, $item, $storedElement);

        try {
            $this->synchronousProcessing->enable();
            $this->restoreContext->start($user, $item->getPath());
            $item->restore();
            $relocatedElements = $this->restoreContext->getRelocatedElements();
        } catch (Exception $e) {
            throw new EnvironmentException($e->getMessage(), $this->getRestoreErrorKey($e)->value, $e);
        } finally {
            $this->restoreContext->clear();
            $syncProcessingEnabled ? $this->synchronousProcessing->enable() :
            $this->synchronousProcessing->disable();
            // core's restore turns versioning off around its placeholder save without restoring it on failure
            $versioningEnabled ? $this->versionResolver->enable() : $this->versionResolver->disable();
        }

        return array_map(
            fn (ElementInterface $element): RelocatedItem => $this->relocatedItemHydrator->hydrate($element),
            $relocatedElements
        );
    }

    /**
     * The restored element is put back below its parent, so the given user needs publish permission on it.
     * Checked explicitly, because the core check only runs when a user is logged in (not in background workers).
     * A missing parent is left to the fallback folder, which checks its own permission.
     *
     * @throws EnvironmentException|ForbiddenException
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
     * Core restores the stored elements with their original IDs: if one of them still exists, the restore would
     * overwrite (and rename) the live element instead of bringing back a deleted one, so it is refused.
     *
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

    private function getRestoreErrorKey(Exception $exception): HttpResponseErrorKeys
    {
        $missingParentKey = HttpResponseErrorKeys::RECYCLE_BIN_RESTORE_MISSING_PARENT;
        if ($exception instanceof EnvironmentException && $exception->getErrorKey() === $missingParentKey->value) {
            return $missingParentKey;
        }

        foreach (self::MISSING_PARENT_MESSAGES as $message) {
            if (str_contains($exception->getMessage(), $message)) {
                return $missingParentKey;
            }
        }

        return HttpResponseErrorKeys::RECYCLE_BIN_RESTORE;
    }
}
