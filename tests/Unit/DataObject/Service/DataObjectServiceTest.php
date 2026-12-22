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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\DataObjectQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DataObjectSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectAddParameters;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDetail;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectPermissions;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Type\DataObjectFolder;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Filter\Service\FilterServiceProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMerger;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Exception\Api\FailureCauseProviderTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementIconTypes;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowStateServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\FactoryInterface;
use Pimcore\Model\User;
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\Place\PlaceConfig;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\WorkflowInterface;
use Throwable;

/**
 * @internal
 */
final class DataObjectServiceTest extends Unit
{
    use FailureCauseProviderTrait;

    private const int OBJECT_ID = 5;

    private const int CURRENT_USER_ID = 7;

    /**
     * The editor derives its "Save & Publish" action from the permissions of the detail response.
     * A publish that the current workflow place denies must therefore not be reported as allowed,
     * while everything the place does not control stays as the user's permissions say.
     */
    public function testDetailPermissionsAreRestrictedByTheWorkflowPlace(): void
    {
        $detail = $this->createDetail(hasWorkflowWithPermissions: true);
        $service = $this->createService(
            $this->createSearchService($detail),
            $this->createManagerDenying(['publish' => false])
        );

        $result = $service->getDataObject(self::OBJECT_ID, false);

        $this->assertSame($detail, $result);
        $this->assertFalse($result->getPermissions()->isPublish());
        $this->assertTrue($result->getPermissions()->isSave());
        $this->assertTrue($result->getPermissions()->isUnpublish());
        $this->assertTrue($result->getPermissions()->isView());
        $this->assertSame('en,de', $result->getPermissions()->getLocalizedEdit());
    }

    /**
     * A place that denies saving must hide the ordinary save action as well, not only the publish one.
     */
    public function testDetailSaveDeniedByTheWorkflowPlaceIsReported(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['save' => false])
        );

        $permissions = $service->getDataObject(self::OBJECT_ID, false)->getPermissions();

        $this->assertFalse($permissions->isSave());
        $this->assertTrue($permissions->isPublish());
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

        $this->assertFalse($service->getDataObject(self::OBJECT_ID, false)->getPermissions()->isPublish());
    }

    /**
     * Without a workflow that carries place permissions the workflow is not evaluated and the
     * permissions of the index stay untouched.
     */
    public function testPermissionsAreKeptWhenNoWorkflowWithPermissionsApplies(): void
    {
        $detail = $this->createDetail(hasWorkflowWithPermissions: false);
        $manager = $this->createPartialMock(
            Manager::class,
            ['getAllWorkflows', 'getWorkflowIfExists', 'getOrderedPlaceConfigs']
        );
        $manager->expects($this->never())->method('getAllWorkflows');

        $service = $this->createService($this->createSearchService($detail), $manager);

        $this->assertTrue($service->getDataObject(self::OBJECT_ID, false)->getPermissions()->isPublish());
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

        $result = $service->getDataObjectForUser(self::OBJECT_ID, $this->createUser(self::CURRENT_USER_ID));

        $this->assertFalse($result->getPermissions()->isPublish());
        $this->assertTrue($result->getPermissions()->isSave());
    }

    /**
     * The workflow place conditions are evaluated for the current request user. For another user the
     * workspace permissions stay as they are instead of mixing the two user contexts.
     */
    public function testDetailForAnotherUserKeepsTheWorkspacePermissions(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createDetail(hasWorkflowWithPermissions: true)),
            $this->createManagerNeverEvaluated(),
        );

        $result = $service->getDataObjectForUser(self::OBJECT_ID, $this->createUser(self::CURRENT_USER_ID + 1));

        $this->assertTrue($result->getPermissions()->isPublish());
        $this->assertTrue($result->getPermissions()->isSave());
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

        $result = $service->getDataObjectForUser(self::OBJECT_ID, $this->createUser(self::CURRENT_USER_ID));

        $this->assertTrue($result->getPermissions()->isPublish());
    }

    /**
     * Folders go through the same detail path and are restricted the same way.
     */
    public function testFolderPermissionsAreRestrictedByTheWorkflowPlace(): void
    {
        $service = $this->createService(
            $this->createSearchService($this->createFolder(hasWorkflowWithPermissions: true)),
            $this->createManagerDenying(['publish' => false])
        );

        $this->assertFalse($service->getDataObject(self::OBJECT_ID, false)->getPermissions()->isPublish());
    }

    /**
     * @dataProvider failureCauses
     */
    public function testFailedFirstSaveKeepsOnlyAValidationOrDatabaseCause(Exception $cause, ?Exception $kept): void
    {
        $parent = $this->createMock(Folder::class);
        $parent->method('getId')->willReturn(1);
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($parent);

        $class = new ClassDefinition();
        $class->setId('CAR');
        $class->setName('Car');
        $classDefinitionResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classDefinitionResolver->method('getById')->willReturn($class);

        $factory = $this->createMock(FactoryInterface::class);
        $factory->method('build')->willReturn($this->createMock(Concrete::class));

        $elementSaveService = $this->createMock(ElementSaveServiceInterface::class);
        $elementSaveService->method('save')->willThrowException($cause);

        $service = $this->createService(
            $this->createMock(DataObjectSearchServiceInterface::class),
            $this->createManagerNeverEvaluated(),
            $serviceResolver,
            classDefinitionResolver: $classDefinitionResolver,
            factory: $factory,
            elementSaveService: $elementSaveService,
        );

        try {
            $service->addDataObject(1, new DataObjectAddParameters('car', 'CAR', 'object'));
            $this->fail('Expected ElementSavingFailedException');
        } catch (ElementSavingFailedException $exception) {
            $this->assertSame($kept, $exception->getPrevious());
        }
    }

    public function testAddIsForbiddenForAClassOutsideTheUserClassList(): void
    {
        $user = $this->createUser(self::CURRENT_USER_ID);
        $user->setClasses(['BODY']);
        $factory = $this->createFactory();
        $elementSaveService = $this->createMock(ElementSaveServiceInterface::class);
        $elementSaveService->expects($this->never())->method('save');

        $service = $this->createAddService($user, $factory, $elementSaveService);

        $this->expectException(ForbiddenException::class);
        $service->addDataObject(1, new DataObjectAddParameters('car', 'CAR', 'object'));
    }

    public function testAddClassCheckPrecedesTheExistingPathLookup(): void
    {
        $user = $this->createUser(self::CURRENT_USER_ID);
        $user->setClasses(['BODY']);
        $resolver = $this->createMock(DataObjectServiceResolverInterface::class);
        $resolver->method('pathExists')->willReturn(true);
        $elementSaveService = $this->createMock(ElementSaveServiceInterface::class);
        $elementSaveService->expects($this->never())->method('save');

        $service = $this->createAddService($user, $this->createFactory(), $elementSaveService, $resolver);

        $this->expectException(ForbiddenException::class);
        $service->addDataObject(1, new DataObjectAddParameters('car', 'CAR', 'object'));
    }

    /**
     * @dataProvider allowedClassLists
     *
     * @param string[] $classes
     */
    public function testAddReachesTheSaveStepForAnAllowedClass(array $classes): void
    {
        $user = $this->createUser(self::CURRENT_USER_ID);
        $user->setClasses($classes);
        $elementSaveService = $this->createMock(ElementSaveServiceInterface::class);
        $elementSaveService->expects($this->once())->method('save');

        $service = $this->createAddService(
            $user,
            $this->createFactory(),
            $elementSaveService
        );

        try {
            $service->addDataObject(1, new DataObjectAddParameters('car', 'CAR', 'object'));
        } catch (ForbiddenException $exception) {
            $this->fail('Class must be allowed: ' . $exception->getMessage());
        } catch (Throwable) {
            // only the step up to the save call matters here
        }
    }

    /**
     * @return array<string, array{string[]}>
     */
    public function allowedClassLists(): array
    {
        return [
            'list includes the class' => [['BODY', 'CAR']],
            'empty list' => [[]],
        ];
    }

    private function createFactory(): FactoryInterface
    {
        $factory = $this->createMock(FactoryInterface::class);
        $factory->method('build')->willReturn($this->createMock(Concrete::class));

        return $factory;
    }

    private function createAddService(
        User $user,
        FactoryInterface $factory,
        ElementSaveServiceInterface $elementSaveService,
        ?DataObjectServiceResolverInterface $dataObjectServiceResolver = null,
    ): DataObjectService {
        $parent = $this->createMock(Folder::class);
        $parent->method('getId')->willReturn(1);
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($parent);

        $class = new ClassDefinition();
        $class->setId('CAR');
        $class->setName('Car');
        $classDefinitionResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classDefinitionResolver->method('getById')->willReturn($class);

        return $this->createService(
            $this->createMock(DataObjectSearchServiceInterface::class),
            $this->createManagerNeverEvaluated(),
            $serviceResolver,
            classDefinitionResolver: $classDefinitionResolver,
            factory: $factory,
            elementSaveService: $elementSaveService,
            currentUser: $user,
            dataObjectServiceResolver: $dataObjectServiceResolver,
        );
    }

    private function createService(
        DataObjectSearchServiceInterface $searchService,
        Manager $manager,
        ?ServiceResolverInterface $serviceResolver = null,
        bool $loggedIn = true,
        ?ClassDefinitionResolverInterface $classDefinitionResolver = null,
        ?FactoryInterface $factory = null,
        ?ElementSaveServiceInterface $elementSaveService = null,
        ?User $currentUser = null,
        ?DataObjectServiceResolverInterface $dataObjectServiceResolver = null,
    ): DataObjectService {
        if ($serviceResolver === null) {
            $serviceResolver = $this->createMock(ServiceResolverInterface::class);
            $element = $this->createMock(Concrete::class);
            $element->method('isAllowed')->willReturn(true);
            $serviceResolver->method('getElementById')->willReturn($element);
        }

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('isLoggedIn')->willReturn($loggedIn);
        $securityService->method('getCurrentUser')->willReturn($currentUser ?? $this->createUser(self::CURRENT_USER_ID));

        return new DataObjectService(
            $classDefinitionResolver ?? $this->createMock(ClassDefinitionResolverInterface::class),
            $this->createMock(DataServiceInterface::class),
            $this->createMock(DataObjectQueryProviderInterface::class),
            $searchService,
            $dataObjectServiceResolver ?? $this->createMock(DataObjectServiceResolverInterface::class),
            $factory ?? $this->createMock(FactoryInterface::class),
            $this->createMock(FilterServiceProviderInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $securityService,
            $serviceResolver,
            $elementSaveService ?? $this->createMock(ElementSaveServiceInterface::class),
            new WorkflowPermissionMerger($manager),
            $this->makeEmpty(WorkflowStateServiceInterface::class),
        );
    }

    private function createSearchService(DataObjectDetail|DataObjectFolder $dataObject): DataObjectSearchServiceInterface
    {
        $searchService = $this->createMock(DataObjectSearchServiceInterface::class);
        $searchService->method('getDataObjectById')->willReturn($dataObject);

        return $searchService;
    }

    private function createDetail(bool $hasWorkflowWithPermissions, bool $publish = true): DataObjectDetail
    {
        return new DataObjectDetail(
            'object',
            'Product',
            'object',
            true,
            false,
            $hasWorkflowWithPermissions,
            '/object',
            $this->createPermissions($publish),
            0,
            'key',
            'ASC',
            false,
            self::OBJECT_ID,
            1,
            '/',
            new ElementIcon(ElementIconTypes::NAME->value, 'class'),
            1,
            1,
            null,
            false,
            1,
            1
        );
    }

    private function createFolder(bool $hasWorkflowWithPermissions): DataObjectFolder
    {
        return new DataObjectFolder(
            'folder',
            'folder',
            'folder',
            true,
            true,
            $hasWorkflowWithPermissions,
            '/folder',
            $this->createPermissions(true),
            0,
            'key',
            'ASC',
            false,
            self::OBJECT_ID,
            1,
            '/',
            new ElementIcon(ElementIconTypes::NAME->value, 'folder'),
            1,
            1,
            null,
            false,
            1,
            1
        );
    }

    private function createPermissions(bool $publish): DataObjectPermissions
    {
        return new DataObjectPermissions(
            save: true,
            unpublish: true,
            localizedEdit: 'en,de',
            localizedView: 'en,de',
            list: true,
            view: true,
            publish: $publish,
            delete: true,
            rename: true,
            create: true,
            settings: true,
            versions: true,
            properties: true,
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
