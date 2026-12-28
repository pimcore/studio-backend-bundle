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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\DocumentQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DocumentSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Event\PreResponse\DocumentEvent;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\DocumentDetail;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\DocumentPermissions;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\CreateServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentService;
use Pimcore\Bundle\StudioBackendBundle\Filter\Service\FilterServiceProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMerger;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementIconTypes;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowStateServiceInterface;
use Pimcore\Model\Document\Page;
use Pimcore\Model\User;
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\Place\PlaceConfig;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * @internal
 */
final class DocumentServiceTest extends Unit
{
    private const int DOCUMENT_ID = 5;

    private const int CURRENT_USER_ID = 7;

    /**
     * The document editor offers "Save" and its key binding only if the detail response reports `save`.
     * A save that the current workflow place denies must therefore not be reported as allowed.
     */
    public function testDetailSaveDeniedByTheWorkflowPlaceIsReported(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['save' => false])
        );

        $permissions = $service->getDocument(self::DOCUMENT_ID, false)->getPermissions();

        $this->assertFalse($permissions->isSave());
        $this->assertTrue($permissions->isPublish());
        $this->assertTrue($permissions->isUnpublish());
    }

    /**
     * "Save & Publish" and its key binding depend on `publish`. Everything the place does not control stays as the
     * user's permissions say.
     */
    public function testDetailPublishDeniedByTheWorkflowPlaceIsReported(): void
    {
        $detail = $this->createDetail(hasWorkflowWithPermissions: true);
        $service = $this->createService(
            $this->createSearchService($detail),
            $this->createManagerDenying(['publish' => false])
        );

        $result = $service->getDocument(self::DOCUMENT_ID, false);

        $this->assertSame($detail, $result);
        $this->assertFalse($result->getPermissions()->isPublish());
        $this->assertTrue($result->getPermissions()->isSave());
        $this->assertTrue($result->getPermissions()->isUnpublish());
        $this->assertTrue($result->getPermissions()->isView());
        $this->assertTrue($result->getPermissions()->isDelete());
    }

    /**
     * The unpublish action and its key binding depend on `unpublish`.
     */
    public function testDetailUnpublishDeniedByTheWorkflowPlaceIsReported(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['unpublish' => false])
        );

        $permissions = $service->getDocument(self::DOCUMENT_ID, false)->getPermissions();

        $this->assertFalse($permissions->isUnpublish());
        $this->assertTrue($permissions->isSave());
        $this->assertTrue($permissions->isPublish());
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
                $this->assertInstanceOf(DocumentEvent::class, $event);
                $this->assertFalse($event->getDocument()->getPermissions()->isSave());

                return $event;
            });

        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['save' => false]),
            eventDispatcher: $eventDispatcher
        );

        $service->getDocument(self::DOCUMENT_ID, false);
    }

    /**
     * A workflow place that allows saving must not grant more than the user has.
     */
    public function testWorkflowDoesNotGrantPermissionsTheUserDoesNotHave(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true, save: false)),
            $this->createManagerDenying(['save' => true])
        );

        $this->assertFalse($service->getDocument(self::DOCUMENT_ID, false)->getPermissions()->isSave());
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

        $permissions = $service->getDocument(self::DOCUMENT_ID, false)->getPermissions();

        $this->assertTrue($permissions->isSave());
        $this->assertTrue($permissions->isPublish());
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

        $this->assertTrue($service->getDocument(self::DOCUMENT_ID, false, false)->getPermissions()->isSave());
    }

    /**
     * The by-user detail lookup applies the same restriction when it is made for the current request user.
     */
    public function testDetailForUserPermissionsAreRestrictedByTheWorkflowPlace(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['save' => false])
        );

        $result = $service->getDocumentForUser(self::DOCUMENT_ID, $this->createUser(self::CURRENT_USER_ID));

        $this->assertFalse($result->getPermissions()->isSave());
        $this->assertTrue($result->getPermissions()->isPublish());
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

        $result = $service->getDocumentForUser(self::DOCUMENT_ID, $this->createUser(self::CURRENT_USER_ID + 1));

        $this->assertTrue($result->getPermissions()->isSave());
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

        $result = $service->getDocumentForUser(self::DOCUMENT_ID, $this->createUser(self::CURRENT_USER_ID));

        $this->assertTrue($result->getPermissions()->isSave());
    }

    private function createService(
        DocumentSearchServiceInterface $searchService,
        Manager $manager,
        bool $loggedIn = true,
        ?EventDispatcherInterface $eventDispatcher = null,
    ): DocumentService {
        $element = $this->createMock(Page::class);
        $element->method('isAllowed')->willReturn(true);
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($element);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('isLoggedIn')->willReturn($loggedIn);
        $securityService->method('getCurrentUser')->willReturn($this->createUser(self::CURRENT_USER_ID));

        return new DocumentService(
            $this->createMock(CreateServiceInterface::class),
            $this->createMock(DataServiceInterface::class),
            $this->createMock(DocumentQueryProviderInterface::class),
            $searchService,
            $this->createMock(DocumentServiceResolverInterface::class),
            $eventDispatcher ?? $this->createMock(EventDispatcherInterface::class),
            $this->createMock(FilterServiceProviderInterface::class),
            $securityService,
            $serviceResolver,
            $this->makeEmpty(WorkflowStateServiceInterface::class),
            new WorkflowPermissionMerger($manager),
        );
    }

    private function createSearchService(DocumentDetail $document): DocumentSearchServiceInterface
    {
        $searchService = $this->createMock(DocumentSearchServiceInterface::class);
        $searchService->method('getDocumentById')->willReturn($document);

        return $searchService;
    }

    private function createDetail(bool $hasWorkflowWithPermissions, bool $save = true): DocumentDetail
    {
        return new DocumentDetail(
            '/page',
            true,
            'page',
            'page',
            0,
            false,
            $hasWorkflowWithPermissions,
            new DocumentPermissions(save: $save),
            self::DOCUMENT_ID,
            1,
            '/',
            new ElementIcon(ElementIconTypes::NAME->value, 'document'),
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
