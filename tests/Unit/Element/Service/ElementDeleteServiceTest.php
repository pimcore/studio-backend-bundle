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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Element\Service;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\ElementSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDeleteService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ExecutionEngine\DeleteServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementDeletionFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Model\Document;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class ElementDeleteServiceTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testDeleteWithoutPermissionWritesNoRecycleBinItem(): void
    {
        $element = $this->makeElement(allowed: false, locked: false);
        $service = $this->createService($element, hasChildren: false);

        $this->expectException(ForbiddenException::class);
        $service->deleteElements(new ElementParameters('document', 1), new User());
    }

    /**
     * @throws Exception
     */
    public function testDeleteOfLockedElementWritesNoRecycleBinItem(): void
    {
        $element = $this->makeElement(allowed: true, locked: true);
        $service = $this->createService($element, hasChildren: false);

        $this->expectException(ForbiddenException::class);
        $service->deleteElements(new ElementParameters('document', 1), new User());
    }

    /**
     * @throws Exception
     */
    public function testBatchDeleteWithoutPermissionWritesNoRecycleBinItem(): void
    {
        $element = $this->makeElement(allowed: false, locked: false);
        $service = $this->createService($element, hasChildren: false);

        $this->expectException(ForbiddenException::class);
        $service->processBatchDelete($element, new User(), 'document');
    }

    /**
     * @throws Exception
     */
    public function testDeleteWithChildrenWithoutPermissionDoesNotStartJob(): void
    {
        $element = $this->makeElement(allowed: false, locked: false);
        $deleteService = $this->makeEmpty(DeleteServiceInterface::class, [
            'deleteElementsWithExecutionEngine' => Expected::never(),
        ]);
        $service = $this->createService($element, hasChildren: true, deleteService: $deleteService);

        $this->expectException(ForbiddenException::class);
        $service->deleteElements(new ElementParameters('document', 1), new User());
    }

    /**
     * @throws Exception
     */
    public function testEventVetoedDeleteWritesNoRecycleBinItem(): void
    {
        $element = $this->makeElement(allowed: true, locked: false);
        $service = $this->createService($element, hasChildren: false, dispatcher: $this->vetoDispatcher());

        // The veto must surface before the snapshot is saved (saving would need a database).
        $this->expectException(ElementDeletionFailedException::class);
        $service->deleteElements(new ElementParameters('document', 1), new User());
    }

    /**
     * @throws Exception
     */
    public function testEventVetoedBatchDeleteWritesNoRecycleBinItem(): void
    {
        $element = $this->makeElement(allowed: true, locked: false);
        $service = $this->createService($element, hasChildren: false, dispatcher: $this->vetoDispatcher());

        $this->expectException(ElementDeletionFailedException::class);
        $service->processBatchDelete($element, new User(), 'document');
    }

    /**
     * @throws Exception
     */
    public function testFindUndeletableDescendantReturnsLockedChild(): void
    {
        $parent = $this->makeElement(allowed: true, locked: false);
        $child = $this->makeElement(allowed: true, locked: true);
        $service = $this->createTreeService([2 => $this->makeElement(allowed: true, locked: false), 3 => $child]);

        $this->assertSame($child, $service->findUndeletableDescendant($parent, 'document', new User()));
    }

    /**
     * @throws Exception
     */
    public function testFindUndeletableDescendantReturnsNullWhenAllChildrenAreDeletable(): void
    {
        $parent = $this->makeElement(allowed: true, locked: false);
        $service = $this->createTreeService([
            2 => $this->makeElement(allowed: true, locked: false),
            3 => $this->makeElement(allowed: true, locked: false),
        ]);

        $this->assertNull($service->findUndeletableDescendant($parent, 'document', new User()));
    }

    /**
     * @param array<int, Document> $children
     *
     * @throws Exception
     */
    private function createTreeService(array $children): ElementDeleteService
    {
        return new ElementDeleteService(
            $this->makeEmpty(DeleteServiceInterface::class),
            $this->makeEmpty(ElementSearchServiceInterface::class, ['getElementChildrenIds' => array_keys($children)]),
            $this->makeEmpty(ElementServiceInterface::class, [
                'getElementById' => static fn (string $type, int $id): Document => $children[$id],
            ]),
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class),
            100
        );
    }

    private function vetoDispatcher(): EventDispatcherInterface
    {
        return $this->makeEmpty(EventDispatcherInterface::class, [
            'dispatch' => static function (object $event): object {
                $event->setDeletionAllowed(false);
                $event->setReason('vetoed');

                return $event;
            },
        ]);
    }

    /**
     * @throws Exception
     */
    private function makeElement(bool $allowed, bool $locked): Document
    {
        return $this->make(Document::class, [
            'isAllowed' => $allowed,
            'isLocked' => $locked,
            'getId' => 1,
            // Item::save() reads the real full path first: it must never be reached (no recycle bin write).
            'getRealFullPath' => Expected::never(),
        ]);
    }

    /**
     * @throws Exception
     */
    private function createService(
        Document $element,
        bool $hasChildren,
        ?DeleteServiceInterface $deleteService = null,
        ?EventDispatcherInterface $dispatcher = null
    ): ElementDeleteService {
        return new ElementDeleteService(
            $deleteService ?? $this->makeEmpty(DeleteServiceInterface::class),
            $this->makeEmpty(ElementSearchServiceInterface::class, ['getElementChildrenIds' => [2, 3]]),
            $this->makeEmpty(ElementServiceInterface::class, [
                'getAllowedElementById' => $element,
                'hasElementChildren' => $hasChildren,
            ]),
            $dispatcher ?? $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class),
            100
        );
    }
}
