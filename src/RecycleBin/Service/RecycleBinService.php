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
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Jobs;
use Pimcore\Bundle\StudioBackendBundle\Filter\MappedParameter\FilterParameter;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionFilterParameter;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ItemsParameter;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Event\PreResponse\RecycleBinEvent;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\ExecutionEngine\Messages\DeleteItemsMessage;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\ExecutionEngine\Util\JobSteps;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Hydrator\RecycleBinHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Repository\RecycleBinRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Schema\RecycleBin;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseErrorKeys;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Recyclebin as ElementRecycleBin;
use Pimcore\Model\Element\Recyclebin\Item;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Pimcore\Tool\Serialize;
use Pimcore\Tool\Storage;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function count;
use function sprintf;

/**
 * @internal
 */
final readonly class RecycleBinService implements RecycleBinServiceInterface
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private FilterMapperServiceInterface $filterMapper,
        private ItemResolverInterface $itemResolver,
        private JobServiceInterface $jobService,
        private RecycleBinHydratorInterface $hydrator,
        private RecycleBinRepositoryInterface $recycleBinRepository,
        private SynchronousProcessingServiceInterface $synchronousProcessing,
        private SecurityServiceInterface $securityService,
        private ElementServiceInterface $elementService
    ) {
    }

    public function listRecycleBin(CollectionFilterParameter $parameters): Collection
    {
        $listing = $this->recycleBinRepository->getListing($this->getFilterParameters($parameters));
        $items = $listing->load();
        $list = [];

        foreach ($items as $item) {
            $list[] = $this->getHydratedItem($item);
        }

        return new Collection(
            $listing->count(),
            $list
        );
    }

    /**
     * {@inheritdoc}
     */
    public function restore(ItemsParameter $parameter): ?int
    {
        $items = $parameter->getItems();
        if (count($items) === 1) {
            $this->restoreItem($items[0], $this->securityService->getCurrentUser());

            return null;
        }

        $sortedIds = $this->recycleBinRepository->getItemIdsSortedByPath($items);

        return $this->jobService->createRestoreJob($sortedIds);
    }

    /**
     * {@inheritdoc}
     */
    public function delete(ItemsParameter $parameter): ?int
    {
        $items = $parameter->getItems();
        if (count($items) === 1) {
            $this->deleteItem($items[0]);

            return null;
        }

        return $this->jobService->createJob(
            Jobs::RECYCLE_BIN_DELETE->value,
            JobSteps::DELETE_ITEMS->value,
            DeleteItemsMessage::class,
            $items
        );
    }

    public function flushRecycleBin(): void
    {
        $bin = new ElementRecycleBin();
        $bin->flush();
    }

    /**
     * {@inheritdoc}
     */
    public function restoreItem(int $id, UserInterface $user): void
    {
        $syncProcessingEnabled = $this->synchronousProcessing->isEnabled();
        $item = $this->itemResolver->getById($id);
        if (!$item instanceof Item) {
            throw new NotFoundException('recycle bin item', $id);
        }

        $storedElement = $this->getStoredElement($item);
        $this->validateParentPermission($storedElement, $user);
        $this->validateStoredElementNoLongerExists($id, $item->getType(), $storedElement);

        try {
            $this->synchronousProcessing->enable();
            $item->restore($user instanceof User ? $user : null);
        } catch (Exception $e) {
            $errorKey = HttpResponseErrorKeys::RECYCLE_BIN_RESTORE;
            if (str_contains($e->getMessage(), 'ParentID is mandatory and can´t be null')) {
                $errorKey = HttpResponseErrorKeys::RECYCLE_BIN_RESTORE_MISSING_PARENT;
            }

            throw new EnvironmentException($e->getMessage(), $errorKey->value, $e);
        } finally {
            $syncProcessingEnabled ? $this->synchronousProcessing->enable() :
            $this->synchronousProcessing->disable();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deleteItem(int $id): void
    {
        $item = $this->itemResolver->getById($id);
        if (!$item instanceof Item) {
            throw new NotFoundException('recycle bin item', $id);
        }

        try {
            $item->delete();
        } catch (Exception $e) {
            throw new EnvironmentException($e->getMessage());
        }
    }

    /**
     * The restored element is put back below its parent, so the given user needs publish permission on it.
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
     * Core restores the stored elements with their original IDs. If one of them still exists, the restore would
     * overwrite (and rename) the live element instead of bringing back a deleted one, so it is refused.
     *
     * @throws EnvironmentException
     */
    private function validateStoredElementNoLongerExists(
        int $itemId,
        string $elementType,
        ElementInterface $element
    ): void {
        $elementId = $element->getId();
        if ($elementId !== null && $this->elementExists($elementType, $elementId)) {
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
            $this->validateStoredElementNoLongerExists($itemId, $elementType, $child);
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

    private function getHydratedItem(Item $item): RecycleBin
    {
        $entry = $this->hydrator->hydrate($item);
        $this->eventDispatcher->dispatch(
            new RecycleBinEvent($entry),
            RecycleBinEvent::EVENT_NAME
        );

        return $entry;
    }

    private function getFilterParameters(CollectionFilterParameter $parameters): FilterParameter
    {
        $filterParameters = new FilterParameter();
        if ($parameters->getFilters()) {
            $filterParameters = $this->filterMapper->map($parameters);
        }

        return $filterParameters;
    }
}
