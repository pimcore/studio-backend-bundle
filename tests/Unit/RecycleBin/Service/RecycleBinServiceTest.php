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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\RecycleBin\Service;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\RecycleBin\ItemResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ItemsParameter;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Hydrator\RecycleBinHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Repository\RecycleBinRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service\JobServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service\RecycleBinService;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service\RestoreValidator;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document\Listing as DocumentListing;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Recyclebin\Item;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class RecycleBinServiceTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testRestoreSingleItemDoesNotCreateJob(): void
    {
        $itemResolver = $this->makeEmpty(ItemResolverInterface::class, [
            'getById' => $this->make(Item::class, [
                'getElement' => $this->makeEmpty(ElementInterface::class),
                'restore' => null,
            ]),
        ]);

        $jobService = $this->makeEmpty(JobServiceInterface::class, [
            'createRestoreJob' => Expected::never(),
        ]);

        $service = $this->createService(
            jobService: $jobService,
            itemResolver: $itemResolver,
        );

        $result = $service->restore(new ItemsParameter([42]));

        $this->assertNull($result);
    }

    /**
     * @throws Exception
     */
    public function testRestoreMultipleItemsUsesAsyncPath(): void
    {
        $repository = $this->makeEmpty(RecycleBinRepositoryInterface::class, [
            'getItemIdsSortedByPath' => Expected::once([1, 2]),
        ]);

        $jobService = $this->makeEmpty(JobServiceInterface::class, [
            'createRestoreJob' => Expected::once(50),
        ]);

        $service = $this->createService(
            repository: $repository,
            jobService: $jobService,
        );

        $result = $service->restore(new ItemsParameter([1, 2]));

        $this->assertSame(50, $result);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemException(): void
    {
        $itemResolver = $this->makeEmpty(ItemResolverInterface::class, [
            'getById' => null,
        ]);

        $service = $this->createService(itemResolver: $itemResolver);

        $this->expectException(NotFoundException::class);
        $service->restore(new ItemsParameter([999]));
    }

    /**
     * @throws Exception
     */
    public function testRestoreMultipleItems(): void
    {
        $capturedIds = null;

        $repository = $this->makeEmpty(RecycleBinRepositoryInterface::class, [
            'getItemIdsSortedByPath' => function (array $ids) use (&$capturedIds) {
                $capturedIds = $ids;

                // Simulate DB sorting by path: parent IDs come first
                return [5, 10, 15];
            },
        ]);

        $jobService = $this->makeEmpty(JobServiceInterface::class, [
            'createRestoreJob' => function (array $sortedIds) {
                // Verify the sorted IDs from the repository are passed through
                $this->assertSame([5, 10, 15], $sortedIds);

                return 123;
            },
        ]);

        $service = $this->createService(
            repository: $repository,
            jobService: $jobService,
        );

        $result = $service->restore(new ItemsParameter([15, 5, 10]));

        $this->assertSame(123, $result);
        // Verify original IDs were passed to the repository
        $this->assertSame([15, 5, 10], $capturedIds);
    }

    /**
     * @throws Exception
     */
    public function testRestoreMultipleItemsPassesAllIdsToRepository(): void
    {
        $capturedIds = null;

        $repository = $this->makeEmpty(RecycleBinRepositoryInterface::class, [
            'getItemIdsSortedByPath' => function (array $ids) use (&$capturedIds) {
                $capturedIds = $ids;

                return $ids;
            },
        ]);

        $jobService = $this->makeEmpty(JobServiceInterface::class, [
            'createRestoreJob' => 77,
        ]);

        $service = $this->createService(
            repository: $repository,
            jobService: $jobService,
        );

        $items = [1, 2, 3, 4, 5];
        $result = $service->restore(new ItemsParameter($items));

        $this->assertSame(77, $result);
        $this->assertSame($items, $capturedIds);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemDeniedWithoutPublishOnParent(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $element = $this->makeEmpty(ElementInterface::class, ['getParent' => $parent]);
        $item = $this->make(Item::class, [
            'getElement' => $element,
            'restore' => Expected::never(),
        ]);
        $user = $this->makeEmpty(UserInterface::class);
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => function () {
                throw new ForbiddenException('denied');
            },
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            securityService: $security,
        );

        $this->expectException(ForbiddenException::class);
        $service->restoreItem(7, $user);
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemAllowedWithPublishOnParent(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $element = $this->makeEmpty(ElementInterface::class, ['getParent' => $parent]);
        $item = $this->make(Item::class, [
            'getElement' => $element,
            'restore' => Expected::once(),
        ]);
        $user = $this->makeEmpty(UserInterface::class);
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => Expected::once(
                function ($checked, $checkedUser, $permission) use ($parent, $user) {
                    $this->assertSame($parent, $checked);
                    $this->assertSame($user, $checkedUser);
                    $this->assertSame(ElementPermissions::PUBLISH_PERMISSION, $permission);
                }
            ),
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            securityService: $security,
        );

        $service->restoreItem(7, $user);
    }

    /**
     * @throws Exception
     */
    public function testRestoreSingleItemUsesCurrentUserForPermissionCheck(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $element = $this->makeEmpty(ElementInterface::class, ['getParent' => $parent]);
        $item = $this->make(Item::class, ['getElement' => $element, 'restore' => null]);
        $user = $this->makeEmpty(UserInterface::class);
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $user,
            'hasElementPermission' => Expected::once(
                function ($checked, $checkedUser) use ($user) {
                    $this->assertSame($user, $checkedUser);
                }
            ),
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            securityService: $security,
        );

        $this->assertNull($service->restore(new ItemsParameter([7])));
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemRefusedWhenElementStillExists(): void
    {
        $parent = $this->makeEmpty(ElementInterface::class);
        $element = $this->makeEmpty(ElementInterface::class, ['getParent' => $parent, 'getId' => 5]);
        $item = $this->make(Item::class, [
            'getElement' => $element,
            'getType' => 'document',
            'restore' => Expected::never(),
        ]);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => $this->make(Page::class, ['getId' => 5]),
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            serviceResolver: $serviceResolver,
        );

        $this->expectException(EnvironmentException::class);
        $service->restoreItem(7, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemAllowedWhenElementNoLongerExists(): void
    {
        $element = $this->make(Page::class, [
            'getParent' => $this->make(Page::class),
            'getId' => 5,
            'getChildren' => (new DocumentListing())->setDocuments([]),
        ]);
        $item = $this->make(Item::class, [
            'getElement' => $element,
            'getType' => 'document',
            'restore' => Expected::once(),
        ]);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            // the stored element itself is in the runtime cache, only a forced lookup tells whether it still exists
            'getElementById' => static fn (string $type, int $id, array $params = []) => ($params['force'] ?? false)
                ? null
                : $element,
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            serviceResolver: $serviceResolver,
        );

        $service->restoreItem(7, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    public function testRestoreItemRefusedWhenStoredChildStillExists(): void
    {
        $parent = $this->make(Page::class);
        $child = $this->make(Page::class, ['getId' => 6, 'getChildren' => (new DocumentListing())->setDocuments([])]);
        $element = $this->make(Page::class, [
            'getId' => 5,
            'getParent' => $parent,
            'getChildren' => (new DocumentListing())->setDocuments([$child]),
        ]);
        $item = $this->make(Item::class, [
            'getElement' => $element,
            'getType' => 'document',
            'restore' => Expected::never(),
        ]);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => fn (string $type, int $id) => $id === 6 ? $this->make(Page::class, ['getId' => 6]) : null,
        ]);

        $service = $this->createService(
            itemResolver: $this->makeEmpty(ItemResolverInterface::class, ['getById' => $item]),
            serviceResolver: $serviceResolver,
        );

        $this->expectException(EnvironmentException::class);
        $service->restoreItem(7, $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    private function createService(
        ?RecycleBinRepositoryInterface $repository = null,
        ?JobServiceInterface $jobService = null,
        ?ItemResolverInterface $itemResolver = null,
        ?SecurityServiceInterface $securityService = null,
        ?ServiceResolverInterface $serviceResolver = null,
    ): RecycleBinService {
        $securityService ??= $this->makeEmpty(SecurityServiceInterface::class);

        return new RecycleBinService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(FilterMapperServiceInterface::class),
            $itemResolver ?? $this->makeEmpty(ItemResolverInterface::class),
            $jobService ?? $this->makeEmpty(JobServiceInterface::class),
            $this->makeEmpty(RecycleBinHydratorInterface::class),
            $repository ?? $this->makeEmpty(RecycleBinRepositoryInterface::class),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class),
            $securityService,
            new RestoreValidator(
                $serviceResolver ?? $this->makeEmpty(ServiceResolverInterface::class),
                $securityService
            ),
        );
    }
}
