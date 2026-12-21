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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Workflow\Service;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Hydrator\WorkflowDetailsHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\MappedParameter\WorkflowDetailsParameters;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsService;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\WorkflowConfig;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\Workflow;

/**
 * @internal
 */
final class WorkflowDetailsServiceTest extends Unit
{
    public function testHydrateWorkflowDetails(): void
    {
        $parameters = new WorkflowDetailsParameters(
            elementId: 1,
            elementType: 'asset',
        );
        $workflowDetailsService = $this->getWorkflowDetailsService();
        $this->expectExceptionMessage('Asset with ID: 1 not found');
        $this->expectException(NotFoundException::class);
        $workflowDetailsService->getWorkflowDetails(
            $parameters,
            $this->makeEmpty(UserInterface::class)
        );
    }

    public function testGetElementWorkflowsChecksModulePermissionBeforeReadingWorkflows(): void
    {
        $element = $this->makeEmpty(ElementInterface::class);
        $manager = $this->makeEmpty(Manager::class, ['getAllWorkflowsForSubject' => Expected::never()]);
        $service = $this->getWorkflowDetailsService(
            $this->makeEmpty(SecurityServiceInterface::class, [
                'hasElementModulePermission' => Expected::once(function (ElementInterface $checked) use ($element): void {
                    $this->assertSame($element, $checked);

                    throw new ForbiddenException('denied');
                }),
                'hasElementPermission' => Expected::never(),
            ]),
            $manager
        );

        $this->expectException(ForbiddenException::class);
        $service->getElementWorkflows($element, $this->makeEmpty(UserInterface::class));
    }

    public function testMarkingFieldNamesAreResolvedFromRegisteredWorkflow(): void
    {
        // The workflow config registered in the manager only carries label, priority and type.
        $manager = $this->makeEmpty(Manager::class, [
            'getAllWorkflowsForSubject' => fn () => [
                new Workflow(new Definition(['a', 'b'], []), new MethodMarkingStore(true, 'status'), null, 'wf'),
            ],
            'getWorkflowConfig' => fn () => new WorkflowConfig('wf', [
                'label' => 'Workflow',
                'priority' => 0,
                'type' => 'workflow',
            ]),
        ]);

        $workflowsConfig = [
            'wf' => ['marking_store' => ['type' => 'single_state', 'arguments' => ['status']]],
        ];

        $this->assertSame(
            ['status'],
            $this->getWorkflowDetailsService(manager: $manager, workflowsConfig: $workflowsConfig)
                ->getMarkingFieldNames($this->makeEmpty(Concrete::class))
        );
    }

    private function getWorkflowDetailsService(
        ?SecurityServiceInterface $securityService = null,
        ?Manager $manager = null,
        array $workflowsConfig = []
    ): WorkflowDetailsService {
        return new WorkflowDetailsService(
            $this->makeEmpty(EventDispatcher::class),
            $manager ?? $this->makeEmpty(Manager::class),
            $securityService ?? $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(WorkflowDetailsHydratorInterface::class),
            $workflowsConfig
        );
    }
}
