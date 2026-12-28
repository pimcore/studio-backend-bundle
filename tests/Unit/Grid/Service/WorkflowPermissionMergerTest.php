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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Grid\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\AssetPermissions;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectPermissions;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMerger;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\Place\PlaceConfig;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\WorkflowInterface;
use function array_keys;
use function array_search;
use function sprintf;

/**
 * @internal
 */
final class WorkflowPermissionMergerTest extends Unit
{
    /**
     * A permission that the user is allowed but the workflow denies must become denied,
     * and the workflow state must be evaluated only once per element.
     */
    public function testWorkflowDenialRestrictsUserPermissions(): void
    {
        $merger = new WorkflowPermissionMerger(
            $this->createManager(['test_workflow' => ['delete' => false, 'save' => false]], true)
        );

        $merged = $merger->mergeWorkflowPermissions(
            new DataObjectPermissions(
                save: true,
                unpublish: true,
                list: true,
                view: true,
                publish: true,
                delete: true,
                rename: true,
                create: true,
                settings: true,
                versions: true,
                properties: true,
            ),
            $this->createMock(ElementInterface::class)
        );

        $this->assertInstanceOf(DataObjectPermissions::class, $merged);
        // denied by workflow
        $this->assertFalse($merged->isDelete());
        $this->assertFalse($merged->isSave());
        // not denied by workflow -> kept
        $this->assertTrue($merged->isPublish());
        $this->assertTrue($merged->isView());
        $this->assertTrue($merged->isUnpublish());
        $this->assertTrue($merged->isRename());
    }

    /**
     * A permission already denied for the user stays denied even if the workflow allows it.
     */
    public function testUserDenialIsPreservedWhenWorkflowAllows(): void
    {
        $merger = new WorkflowPermissionMerger(
            $this->createManager([], true)
        );

        $merged = $merger->mergeWorkflowPermissions(
            new AssetPermissions(
                list: true,
                view: true,
                publish: true,
                delete: false,
                rename: true,
                create: true,
                settings: true,
                versions: true,
                properties: true,
            ),
            $this->createMock(ElementInterface::class)
        );

        $this->assertInstanceOf(AssetPermissions::class, $merged);
        $this->assertFalse($merged->isDelete());
        $this->assertTrue($merged->isView());
    }

    /**
     * Enforcement lets the higher-priority workflow win when two workflows of one element disagree
     * on a permission. Manager::getAllWorkflows() lists the higher-priority workflow first.
     */
    public function testHigherPriorityWorkflowWinsWhenTwoWorkflowsDisagree(): void
    {
        $manager = $this->createManager([
            'high_priority' => ['publish' => false, 'delete' => true],
            'low_priority' => ['publish' => true, 'delete' => false, 'rename' => false],
        ]);
        $element = $this->createMock(ElementInterface::class);

        $merged = (new WorkflowPermissionMerger($manager))->mergeWorkflowPermissions(
            $this->createAllowedAssetPermissions(),
            $element
        );

        $this->assertFalse($merged->isPublish(), 'The higher-priority workflow denies publish');
        $this->assertTrue($merged->isDelete(), 'The higher-priority workflow allows delete');
        $this->assertFalse($merged->isRename(), 'Only the lower-priority workflow decides on rename');

        // the write endpoints enforce exactly this
        $this->assertSame(
            ['publish' => true, 'delete' => false, 'rename' => true],
            $manager->getDeniedActionsInWorkflow($element, ['publish', 'delete', 'rename'])
        );
    }

    /**
     * The reported permissions must be the enforced ones: every flag is compared with the answer of
     * Manager::isDeniedInWorkflow() on identical workflow data.
     */
    public function testMergerAgreesWithCoreIsDeniedInWorkflowForEveryFlag(): void
    {
        $manager = $this->createManager([
            'test_workflow' => [
                'save' => false,
                'unpublish' => false,
                'delete' => false,
                'rename' => false,
                'properties' => false,
                'view' => true,
                'publish' => true,
                'settings' => true,
                'versions' => true,
            ],
        ]);

        $element = $this->createMock(ElementInterface::class);

        $merged = (new WorkflowPermissionMerger($manager))->mergeWorkflowPermissions(
            new DataObjectPermissions(
                save: true,
                unpublish: true,
                list: true,
                view: true,
                publish: true,
                delete: true,
                rename: true,
                create: true,
                settings: true,
                versions: true,
                properties: true,
            ),
            $element
        );

        $this->assertInstanceOf(DataObjectPermissions::class, $merged);

        $flagGetters = [
            'save' => 'isSave',
            'unpublish' => 'isUnpublish',
            'view' => 'isView',
            'publish' => 'isPublish',
            'delete' => 'isDelete',
            'rename' => 'isRename',
            'settings' => 'isSettings',
            'versions' => 'isVersions',
            'properties' => 'isProperties',
        ];

        foreach ($flagGetters as $flag => $getter) {
            $this->assertSame(
                !$manager->isDeniedInWorkflow($element, $flag),
                $merged->$getter(),
                sprintf('Merger disagrees with Manager::isDeniedInWorkflow() for the "%s" flag', $flag)
            );
        }
    }

    private function createAllowedAssetPermissions(): AssetPermissions
    {
        return new AssetPermissions(
            list: true,
            view: true,
            publish: true,
            delete: true,
            rename: true,
            create: true,
            settings: true,
            versions: true,
            properties: true,
        );
    }

    /**
     * Builds the real Manager with stubbed workflows, in the given priority order (highest first).
     * Each workflow has one current place with the given permission map.
     *
     * @param array<string, array<string, bool>> $placePermissionsByWorkflow
     */
    private function createManager(array $placePermissionsByWorkflow, bool $expectSingleEvaluation = false): Manager
    {
        $workflows = [];
        $placeConfigs = [];
        foreach ($placePermissionsByWorkflow as $workflowName => $placePermissions) {
            $workflow = $this->createMock(WorkflowInterface::class);
            $workflow->method('getMarking')->willReturn(new Marking(['test_place' => 1]));
            $workflows[$workflowName] = $workflow;

            $placeConfig = $this->createMock(PlaceConfig::class);
            $placeConfig->method('getPermissions')->willReturn($placePermissions);
            $placeConfig->method('getUserPermissions')->willReturn($placePermissions);
            $placeConfigs[$workflowName] = $placeConfig;
        }

        $manager = $this->getMockBuilder(Manager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllWorkflows', 'getWorkflowIfExists', 'getOrderedPlaceConfigs'])
            ->getMock();
        $manager->expects($expectSingleEvaluation ? $this->once() : $this->any())
            ->method('getAllWorkflows')
            ->willReturn(array_keys($workflows));
        $manager->method('getWorkflowIfExists')->willReturnCallback(
            static fn (object $subject, string $workflowName): WorkflowInterface => $workflows[$workflowName]
        );
        $manager->method('getOrderedPlaceConfigs')->willReturnCallback(
            static fn (WorkflowInterface $workflow): array => [
                $placeConfigs[array_search($workflow, $workflows, true)],
            ]
        );

        return $manager;
    }
}
