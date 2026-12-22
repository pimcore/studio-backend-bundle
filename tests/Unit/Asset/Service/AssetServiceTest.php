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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Asset\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Event\PreResponse\AssetEvent;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\AssetPermissions;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Image;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\AssetService;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\AssetQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\AssetSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Filter\Service\FilterServiceProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMerger;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementIconTypes;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowStateServiceInterface;
use Pimcore\Model\Asset\Image as CoreImage;
use Pimcore\Model\User;
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\Place\PlaceConfig;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * @internal
 */
final class AssetServiceTest extends Unit
{
    private const int ASSET_ID = 5;

    private const int CURRENT_USER_ID = 7;

    /**
     * The asset editor offers "Save" and its key binding only if the detail response reports `publish`, the save
     * permission of assets. A publish that the current workflow place denies must therefore not be reported as
     * allowed, while everything the place does not control stays as the user's permissions say.
     */
    public function testDetailPublishDeniedByTheWorkflowPlaceIsReported(): void
    {
        $detail = $this->createDetail(hasWorkflowWithPermissions: true);
        $service = $this->createService(
            $this->createSearchService($detail),
            $this->createManagerDenying(['publish' => false])
        );

        $result = $service->getAsset(self::ASSET_ID, false);

        $this->assertSame($detail, $result);
        $permissions = $result->getPermissions();
        $this->assertInstanceOf(AssetPermissions::class, $permissions);
        $this->assertFalse($permissions->isPublish());
        $this->assertTrue($permissions->isList());
        $this->assertTrue($permissions->isView());
        $this->assertTrue($permissions->isDelete());
        $this->assertTrue($permissions->isRename());
        $this->assertTrue($permissions->isCreate());
        $this->assertTrue($permissions->isSettings());
        $this->assertTrue($permissions->isVersions());
        $this->assertTrue($permissions->isProperties());
    }

    /**
     * Listeners of the pre-response event see the same permissions as the client.
     */
    public function testDetailEventReceivesTheRestrictedPermissions(): void
    {
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (object $event): object {
                $this->assertInstanceOf(AssetEvent::class, $event);
                $this->assertFalse($event->getAsset()->getPermissions()->isPublish());

                return $event;
            });

        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['publish' => false]),
            eventDispatcher: $eventDispatcher
        );

        $service->getAsset(self::ASSET_ID, false);
    }

    /**
     * A workflow place that allows publishing must not grant more than the user has.
     */
    public function testWorkflowDoesNotGrantPermissionsTheUserDoesNotHave(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true, publish: false)),
            $this->createManagerDenying(['publish' => true])
        );

        $this->assertFalse($service->getAsset(self::ASSET_ID, false)->getPermissions()->isPublish());
    }

    /**
     * Without a workflow that carries place permissions the workflow is not evaluated and the permissions of the
     * index stay untouched.
     */
    public function testPermissionsAreKeptWhenNoWorkflowWithPermissionsApplies(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: false)),
            $this->createManagerNeverEvaluated()
        );

        $this->assertTrue($service->getAsset(self::ASSET_ID, false)->getPermissions()->isPublish());
    }

    /**
     * Callers that do not read the permissions, like the grid metadata columns, skip the workflow evaluation.
     */
    public function testWorkflowIsNotEvaluatedWhenTheCallerOptsOut(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerNeverEvaluated()
        );

        $this->assertTrue($service->getAsset(self::ASSET_ID, false, false)->getPermissions()->isPublish());
    }

    /**
     * The by-user detail lookup applies the same restriction when it is made for the current request user.
     */
    public function testDetailForUserPermissionsAreRestrictedByTheWorkflowPlace(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['publish' => false])
        );

        $result = $service->getAssetForUser(self::ASSET_ID, $this->createUser(self::CURRENT_USER_ID));

        $this->assertFalse($result->getPermissions()->isPublish());
        $this->assertTrue($result->getPermissions()->isView());
    }

    /**
     * The workflow place conditions are evaluated for the current request user. For another user the workspace
     * permissions stay as they are instead of mixing the two user contexts.
     */
    public function testDetailForAnotherUserKeepsTheWorkspacePermissions(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerNeverEvaluated()
        );

        $result = $service->getAssetForUser(self::ASSET_ID, $this->createUser(self::CURRENT_USER_ID + 1));

        $this->assertTrue($result->getPermissions()->isPublish());
    }

    /**
     * Without a logged-in user there is no user context to evaluate the workflow for.
     */
    public function testDetailForUserWithoutLoggedInUserKeepsTheWorkspacePermissions(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerNeverEvaluated(),
            loggedIn: false
        );

        $result = $service->getAssetForUser(self::ASSET_ID, $this->createUser(self::CURRENT_USER_ID));

        $this->assertTrue($result->getPermissions()->isPublish());
    }

    /**
     * Clearing the thumbnails saves the asset. It is decided on the detail permissions, so a place that denies
     * `publish` denies it as well, like the other asset writes.
     */
    public function testClearThumbnailsIsDeniedWhenTheWorkflowPlaceDeniesPublish(): void
    {
        $element = $this->createMock(CoreImage::class);
        $element->method('isAllowed')->willReturn(true);
        $element->expects($this->never())->method('clearThumbnails');
        $element->expects($this->never())->method('save');

        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['publish' => false]),
            element: $element
        );

        $this->expectException(ForbiddenException::class);
        $service->clearThumbnails(self::ASSET_ID);
    }

    private function createService(
        AssetSearchServiceInterface $searchService,
        Manager $manager,
        bool $loggedIn = true,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?CoreImage $element = null,
    ): AssetService {
        if ($element === null) {
            $element = $this->createMock(CoreImage::class);
            $element->method('isAllowed')->willReturn(true);
        }
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($element);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('isLoggedIn')->willReturn($loggedIn);
        $securityService->method('getCurrentUser')->willReturn($this->createUser(self::CURRENT_USER_ID));

        return new AssetService(
            $this->createMock(AssetQueryProviderInterface::class),
            $searchService,
            $this->createMock(AssetServiceResolverInterface::class),
            $eventDispatcher ?? $this->createMock(EventDispatcherInterface::class),
            $this->createMock(FilterServiceProviderInterface::class),
            $securityService,
            $serviceResolver,
            $this->makeEmpty(WorkflowDetailsServiceInterface::class),
            $this->makeEmpty(WorkflowStateServiceInterface::class),
            new WorkflowPermissionMerger($manager),
        );
    }

    private function createSearchService(Image $asset): AssetSearchServiceInterface
    {
        $searchService = $this->createMock(AssetSearchServiceInterface::class);
        $searchService->method('getAssetById')->willReturn($asset);

        return $searchService;
    }

    private function createDetail(bool $hasWorkflowWithPermissions, bool $publish = true): Image
    {
        return new Image(
            100,
            50,
            '/image-thumb__5__studio_preview/image.jpg',
            false,
            'image',
            'image.jpg',
            'image/jpeg',
            false,
            $hasWorkflowWithPermissions,
            '/image.jpg',
            new AssetPermissions(publish: $publish),
            self::ASSET_ID,
            1,
            '/',
            new ElementIcon(ElementIconTypes::NAME->value, 'image'),
            1,
            1,
            null,
            false,
            1,
            1
        );
    }

    private function createUser(int $id): User
    {
        $user = new User();
        $user->setId($id);

        return $user;
    }

    private function createManagerNeverEvaluated(): Manager
    {
        $manager = $this->createPartialMock(
            Manager::class,
            ['getAllWorkflows', 'getWorkflowIfExists', 'getOrderedPlaceConfigs']
        );
        $manager->expects($this->never())->method('getAllWorkflows');

        return $manager;
    }

    /**
     * Builds a Manager whose single workflow place returns the given permission map.
     *
     * @param array<string, bool> $placePermissions
     */
    private function createManagerDenying(array $placePermissions): Manager
    {
        $manager = $this->createPartialMock(
            Manager::class,
            ['getAllWorkflows', 'getWorkflowIfExists', 'getOrderedPlaceConfigs']
        );
        $manager->method('getAllWorkflows')->willReturn(['test_workflow']);

        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->method('getMarking')->willReturn(new Marking(['test_place' => 1]));

        $placeConfig = $this->createMock(PlaceConfig::class);
        $placeConfig->method('getPermissions')->willReturn($placePermissions);
        $placeConfig->method('getUserPermissions')->willReturn($placePermissions);

        $manager->method('getWorkflowIfExists')->willReturn($workflow);
        $manager->method('getOrderedPlaceConfigs')->willReturn([$placeConfig]);

        return $manager;
    }
}
