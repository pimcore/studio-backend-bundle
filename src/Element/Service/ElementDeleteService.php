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

use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Event\AssetDeleteEvent;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\ElementSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\DataObjectDeleteEvent;
use Pimcore\Bundle\StudioBackendBundle\Document\Event\DocumentDeleteEvent;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\DeleteInfo;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ExecutionEngine\DeleteServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementDeletionFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\IdsParameter;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Recyclebin\Item;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function count;
use function in_array;
use function sprintf;

/**
 * @internal
 */
final readonly class ElementDeleteService implements ElementDeleteServiceInterface
{
    public function __construct(
        private DeleteServiceInterface $deleteService,
        private ElementSearchServiceInterface $elementSearchService,
        private ElementServiceInterface $elementService,
        private EventDispatcherInterface $eventDispatcher,
        private SynchronousProcessingServiceInterface $synchronousProcessingService,
        private int $recycleBinThreshold
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function deleteElements(
        ElementParameters $elementParameters,
        UserInterface $user
    ): ?int {
        $element = $this->elementService->getAllowedElementById(
            $elementParameters->getType(),
            $elementParameters->getId(),
            $user
        );
        $this->validateDeletePermission($element, $user);
        if (!$this->elementService->hasElementChildren($element)) {
            $this->deleteParentElementWithRecycleBin($element, $user);

            return null;
        }
        $childrenIds = $this->elementSearchService->getElementChildrenIds($element, 'desc');

        return $this->deleteService->deleteElementsWithExecutionEngine(
            $element,
            $user,
            $elementParameters->getType(),
            $childrenIds,
            count($childrenIds) <= $this->recycleBinThreshold,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function batchDeleteElements(IdsParameter $elementIds, string $elementType, UserInterface $user): ?int
    {
        if (!in_array($elementType, [ElementTypes::TYPE_ASSET, ElementTypes::TYPE_DATA_OBJECT], true)) {
            throw new InvalidElementTypeException($elementType);
        }

        $elements = [];
        foreach ($elementIds->getIds() as $elementId) {
            $elements[] = $this->elementService->getAllowedElementById($elementType, $elementId, $user);
        }

        if (empty($elements)) {
            return null;
        }

        return $this->deleteService->batchDeleteElements(
            $elements,
            $user,
            $elementType
        );
    }

    /**
     * {@inheritDoc}
     */
    public function processBatchDelete(ElementInterface $parentElement, UserInterface $user, string $elementType): void
    {
        if (!$this->elementService->hasElementChildren($parentElement)) {
            $this->deleteElementWithRecycleBin($parentElement, $user);

            return;
        }

        $this->deleteElementWithChildren($parentElement, $user, $elementType);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteParentElement(
        ElementInterface $element,
        UserInterface $user
    ): void {
        $this->assertDeletionAllowedByEvent($element);
        $this->deleteElement($element, $user);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteElement(
        ElementInterface $element,
        UserInterface $user,
        bool $skipChildrenCheck = false
    ): void {
        $this->validateDeletePermission($element, $user);

        if (!$skipChildrenCheck && $this->elementService->hasElementChildren($element)) {
            throw new EnvironmentException('Element has existing children');
        }

        try {
            $this->synchronousProcessingService->enable();
            $element->delete();
        } catch (Exception $exception) {
            throw new ElementDeletionFailedException(
                $element->getId(),
                $element->getType(),
                $exception->getMessage()
            );
        }
    }

    public function addElementToRecycleBin(
        ElementInterface $element,
        UserInterface $user
    ): void {
        $this->saveRecycleBinItem($element, $user);
    }

    /**
     * {@inheritdoc}
     */
    public function findUndeletableDescendant(
        ElementInterface $element,
        string $elementType,
        UserInterface $user
    ): ?ElementInterface {
        foreach ($this->elementSearchService->getElementChildrenIds($element, 'desc') as $childId) {
            try {
                $child = $this->elementService->getElementById($elementType, $childId);
            } catch (NotFoundException) {
                continue;
            }

            try {
                $this->validateDeletePermission($child, $user);
            } catch (ForbiddenException) {
                return $child;
            }
        }

        return null;
    }

    public function getElementDeleteInfo(
        ElementInterface $element,
        UserInterface $user
    ): DeleteInfo {

        return new DeleteInfo(
            $this->elementService->hasElementDependencies($element),
            $this->elementSearchService->countElementChildren($element) <= $this->recycleBinThreshold
        );
    }

    /**
     * Must run before a recycle bin item is written, so a refused delete leaves no snapshot of a live element.
     *
     * @throws ForbiddenException
     */
    private function validateDeletePermission(ElementInterface $element, UserInterface $user): void
    {
        /** @var User $user because of the core method */
        if (!$element->isAllowed(ElementPermissions::DELETE_PERMISSION, $user)) {
            throw new ForbiddenException(
                sprintf(
                    'Missing %s permission on target element %s',
                    ElementPermissions::DELETE_PERMISSION,
                    $element->getId()
                )
            );
        }

        if ($element->isLocked()) {
            throw new ForbiddenException(sprintf('Element %s is locked', $element->getId()));
        }
    }

    private function deleteElementWithRecycleBin(ElementInterface $element, UserInterface $user): void
    {
        $this->validateDeletePermission($element, $user);
        $this->deleteParentElementWithRecycleBin($element, $user);
    }

    /**
     * Writes the snapshot and removes it again if the deletion is refused (e.g. vetoed by a delete event),
     * so a refused delete leaves no recycle bin item of a live element.
     */
    private function deleteParentElementWithRecycleBin(ElementInterface $element, UserInterface $user): void
    {
        // A vetoed delete must surface before the snapshot is written.
        $this->assertDeletionAllowedByEvent($element);
        $bin = $this->saveRecycleBinItem($element, $user);

        try {
            $this->deleteElement($element, $user);
        } catch (Exception $exception) {
            $bin->delete();

            throw $exception;
        }
    }

    /**
     * Dispatches the element's delete event; a subscriber may veto the deletion.
     *
     * @throws ElementDeletionFailedException
     */
    private function assertDeletionAllowedByEvent(ElementInterface $element): void
    {
        $event = $this->getDeleteEvent($element);
        $this->eventDispatcher->dispatch($event, $event::EVENT_NAME);

        if (!$event->getDeletionAllowed()) {
            throw new ElementDeletionFailedException(
                $event->getElement()->getId(),
                $event->getReason()
            );
        }
    }

    private function saveRecycleBinItem(ElementInterface $element, UserInterface $user): Item
    {
        $bin = new Item();
        $bin->setElement($element);
        /** @var User $user because of the core method */
        $bin->save($user);

        return $bin;
    }

    private function deleteElementWithChildren(
        ElementInterface $parentElement,
        UserInterface $user,
        string $elementType
    ): void {
        $childrenIds = $this->elementSearchService->getElementChildrenIds($parentElement, 'desc');
        $useRecycleBin = count($childrenIds) <= $this->recycleBinThreshold;

        $this->validateDeletePermission($parentElement, $user);
        $this->deleteChildElements($childrenIds, $elementType, $user, $useRecycleBin);
        $this->deleteParentElementConditionally($parentElement, $user, $useRecycleBin);
    }

    private function deleteChildElements(
        array $childrenIds,
        string $elementType,
        UserInterface $user,
        bool $useRecycleBin
    ): void {
        foreach ($childrenIds as $childrenId) {
            try {
                $element = $this->elementService->getElementById($elementType, $childrenId);
            } catch (NotFoundException) {
                continue;
            }

            if ($useRecycleBin) {
                $this->validateDeletePermission($element, $user);
                $bin = $this->saveRecycleBinItem($element, $user);

                try {
                    $this->deleteElement($element, $user);
                } catch (Exception $exception) {
                    $bin->delete();

                    throw $exception;
                }

                continue;
            }

            $this->deleteElement($element, $user);
        }
    }

    private function deleteParentElementConditionally(
        ElementInterface $parentElement,
        UserInterface $user,
        bool $useRecycleBin
    ): void {
        if ($useRecycleBin) {
            $this->validateDeletePermission($parentElement, $user);
            $this->deleteParentElementWithRecycleBin($parentElement, $user);

            return;
        }
        $this->deleteParentElement($parentElement, $user);
    }

    /**
     * @throws InvalidElementTypeException
     */
    private function getDeleteEvent(
        ElementInterface $element
    ): AssetDeleteEvent|DataObjectDeleteEvent|DocumentDeleteEvent {
        return match (true) {
            $element instanceof Asset => new AssetDeleteEvent($element),
            $element instanceof DataObject => new DataObjectDeleteEvent($element),
            $element instanceof Document => new DocumentDeleteEvent($element),
            default => throw new InvalidElementTypeException($element->getType())
        };
    }
}
