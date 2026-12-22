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
use Pimcore\Workflow\Manager;
use Pimcore\Workflow\Transition;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;
use function in_array;

/**
 * @internal
 */
final class WorkflowSubmittableTransitionsTest extends Unit
{
    public function testDeniedTransitionsAreOmitted(): void
    {
        $publish = $this->transition('p', 'force_published');
        $unpublish = $this->transition('u', 'force_unpublished');
        $save = $this->transition('s', 'save_version');

        $result = $this->list([$publish, $unpublish, $save], false, ['view', 'save']);

        $this->assertSame([$save], $result);
    }

    public function testPublishTransitionIsListedWithPublish(): void
    {
        $publish = $this->transition('p', 'force_published');
        $this->assertSame([$publish], $this->list([$publish], false, ['view', 'publish']));
    }

    public function testUnpublishTransitionIsListedWithUnpublish(): void
    {
        $unpublish = $this->transition('u', 'force_unpublished');
        $this->assertSame([$unpublish], $this->list([$unpublish], true, ['view', 'unpublish']));
    }

    public function testNothingIsListedWithViewOnly(): void
    {
        $this->assertSame([], $this->list([
            $this->transition('p', 'force_published'),
            $this->transition('u', 'force_unpublished'),
            $this->transition('s', 'save_version'),
            $this->transition('n', 'no_change'),
        ], false, ['view']));
    }

    private function transition(string $name, string $state): Transition
    {
        return new Transition($name, 'a', 'b', ['changePublishedState' => $state]);
    }

    private function list(array $transitions, bool $published, array $granted): array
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
            $this->makeEmpty(Manager::class),
            $this->makeEmpty(Registry::class),
            $security,
            $this->makeEmpty(ServiceProviderInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(UserServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class)
        );

        $workflow = $this->makeEmpty(WorkflowInterface::class, [
            'getEnabledTransitions' => $transitions,
        ]);

        return $service->getSubmittableTransitions($workflow, $element);
    }
}
