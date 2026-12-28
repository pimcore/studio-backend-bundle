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

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowActionService;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Workflow\GlobalAction;
use Pimcore\Workflow\Manager;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;
use function in_array;

/**
 * @internal
 */
final class WorkflowGlobalActionListingTest extends Unit
{
    public function testSavingActionIsHiddenWithoutSavePermission(): void
    {
        $this->assertSame([], $this->list([$this->action(true, true)], false, ['view']));
    }

    public function testSavingActionIsListedWithSavePermissionOnUnpublished(): void
    {
        $action = $this->action(true, true);
        $this->assertSame([$action], $this->list([$action], false, ['view', 'save']));
    }

    public function testSavingActionOnPublishedNeedsPublish(): void
    {
        $action = $this->action(true, true);
        $this->assertSame([], $this->list([$action], true, ['view', 'save']));
        $this->assertSame([$action], $this->list([$action], true, ['view', 'publish']));
    }

    public function testNonSavingActionIsListedWithViewOnly(): void
    {
        $action = $this->action(true, false);
        $this->assertSame([$action], $this->list([$action], false, ['view']));
    }

    public function testGuardInvalidActionsAreHidden(): void
    {
        $this->assertSame([], $this->list([
            $this->action(false, false),
            $this->action(false, true),
        ], false, ['view', 'save', 'publish']));
    }

    public function testOnlyPermittedActionsRemainInMixedList(): void
    {
        $nonSaving = $this->action(true, false);
        $result = $this->list([
            $this->action(true, true),
            $nonSaving,
            $this->action(false, false),
        ], false, ['view']);

        $this->assertSame([$nonSaving], $result);
    }

    private function action(bool $guardValid, bool $saveSubject): GlobalAction
    {
        return $this->makeEmpty(GlobalAction::class, [
            'isGuardValid' => $guardValid,
            'getSaveSubject' => $saveSubject,
        ]);
    }

    private function list(array $actions, bool $published, array $granted): array
    {
        $element = new Concrete();
        $element->setPublished($published);

        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => new User(),
            'hasElementPermission' => function (
                ElementInterface $element,
                $user,
                string $permission
            ) use ($granted): void {
                if (!in_array($permission, $granted, true)) {
                    throw new ForbiddenException('denied ' . $permission);
                }
            },
        ]);

        $service = new WorkflowActionService(
            $this->makeEmpty(Manager::class, ['getGlobalActions' => $actions]),
            $this->makeEmpty(Registry::class),
            $security,
            $this->makeEmpty(ServiceProviderInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(UserServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class)
        );

        return $service->getGlobalActions(
            $this->makeEmpty(WorkflowInterface::class, ['getName' => 'wf']),
            $element
        );
    }
}
