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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\WorkflowActionNotAllowedException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\ActionSubmitter\GlobalActionSubmitter;
use Pimcore\Bundle\StudioBackendBundle\Workflow\ActionSubmitter\TransitionActionSubmitterInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Response\ActionSubmissionResponse;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Schema\SubmitAction;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowActionService;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Workflow\GlobalAction;
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\Transition;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;
use function in_array;

/**
 * @internal
 */
final class WorkflowActionPermissionTest extends Unit
{
    private int $submitCalls = 0;

    public function _before(): void
    {
        $this->submitCalls = 0;
    }

    public function testNoChangeTransitionOnUnpublishedWithoutSaveIsRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        try {
            $this->submitTransition('no_change', false, ['view']);
        } finally {
            $this->assertSame(0, $this->submitCalls);
        }
    }

    public function testNoChangeTransitionOnUnpublishedWithSaveIsAllowed(): void
    {
        $this->submitTransition('no_change', false, ['view', 'save']);
        $this->assertSame(1, $this->submitCalls);
    }

    public function testNoChangeTransitionOnPublishedWithSaveOnlyIsRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        try {
            $this->submitTransition('no_change', true, ['view', 'save']);
        } finally {
            $this->assertSame(0, $this->submitCalls);
        }
    }

    public function testForcePublishedWithSaveOnlyIsRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        try {
            $this->submitTransition('force_published', false, ['view', 'save']);
        } finally {
            $this->assertSame(0, $this->submitCalls);
        }
    }

    public function testForcePublishedWithPublishIsAllowed(): void
    {
        $this->submitTransition('force_published', false, ['view', 'publish']);
        $this->assertSame(1, $this->submitCalls);
    }

    public function testForceUnpublishedWithoutUnpublishIsRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        try {
            $this->submitTransition('force_unpublished', true, ['view', 'save', 'publish']);
        } finally {
            $this->assertSame(0, $this->submitCalls);
        }
    }

    public function testForceUnpublishedWithUnpublishIsAllowed(): void
    {
        $this->submitTransition('force_unpublished', true, ['view', 'unpublish']);
        $this->assertSame(1, $this->submitCalls);
    }

    public function testSaveGlobalActionWithoutSaveIsRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        try {
            $this->submitGlobal(true, false, ['view']);
        } finally {
            $this->assertSame(0, $this->submitCalls);
        }
    }

    public function testNonSavingGlobalActionWithViewIsAllowed(): void
    {
        $this->submitGlobal(false, false, ['view']);
        $this->assertSame(1, $this->submitCalls);
    }

    public function testGlobalSubmitterRefusesFailedGuard(): void
    {
        $applied = 0;
        $globalAction = $this->makeEmpty(GlobalAction::class, [
            'isGuardValid' => false,
            'getSaveSubject' => false,
        ]);
        $manager = $this->makeEmpty(Manager::class, [
            'getGlobalAction' => $globalAction,
            'applyGlobalAction' => function () use (&$applied) {
                $applied++;

                return new Marking();
            },
        ]);

        $submitter = new GlobalActionSubmitter($manager);

        try {
            $submitter->submit(
                new Concrete(),
                $this->makeEmpty(WorkflowInterface::class),
                new SubmitAction('global', 1, 'data-object', 'wf', 'act')
            );
            $this->fail('Expected WorkflowActionNotAllowedException');
        } catch (WorkflowActionNotAllowedException) {
            $this->assertSame(0, $applied);
        }
    }

    private function submitTransition(string $publishedState, bool $published, array $granted): void
    {
        $manager = $this->makeEmpty(Manager::class, [
            'getTransitionByName' => new Transition('tr', 'a', 'b', [
                'changePublishedState' => $publishedState,
            ]),
        ]);

        $this->service($manager, $published, $granted)->submitAction(
            new User(),
            new SubmitAction('transition', 1, 'data-object', 'wf', 'tr')
        );
    }

    private function submitGlobal(bool $saveSubject, bool $published, array $granted): void
    {
        $manager = $this->makeEmpty(Manager::class, [
            'getGlobalAction' => $this->makeEmpty(GlobalAction::class, [
                'isGuardValid' => true,
                'getSaveSubject' => $saveSubject,
            ]),
        ]);

        $this->service($manager, $published, $granted)->submitAction(
            new User(),
            new SubmitAction('global', 1, 'data-object', 'wf', 'act')
        );
    }

    private function service(Manager $manager, bool $published, array $granted): WorkflowActionService
    {
        // getLatestVersion() is a magic method of data objects (forwarded to the DAO via __call)
        $element = $this->makeEmpty(Concrete::class, [
            'isPublished' => $published,
            '__call' => static fn (): mixed => null,
        ]);

        $security = $this->makeEmpty(SecurityServiceInterface::class, [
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

        $submitter = $this->makeEmpty(TransitionActionSubmitterInterface::class, [
            'submit' => function () {
                $this->submitCalls++;

                return new ActionSubmissionResponse('wf', 'x', 'transition');
            },
        ]);

        $locator = $this->makeEmpty(ServiceProviderInterface::class, [
            'has' => true,
            'get' => $submitter,
        ]);

        return new WorkflowActionService(
            $manager,
            $this->makeEmpty(Registry::class, [
                'get' => $this->makeEmpty(WorkflowInterface::class),
            ]),
            $security,
            $locator,
            $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $element]),
            $this->makeEmpty(UserServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class)
        );
    }
}
