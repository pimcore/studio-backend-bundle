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
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\CachedWorkflowGraphService;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowGraphServiceInterface;
use Pimcore\Model\Element\ElementInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\WorkflowInterface;
use function array_fill_keys;

/**
 * @internal
 */
final class CachedWorkflowGraphServiceTest extends Unit
{
    public function testGraphIsRenderedOnlyOnceForSameWorkflowAndPlaces(): void
    {
        $inner = new CountingGraphService();
        $service = $this->createService($inner);
        $workflow = $this->createWorkflow('product', ['open']);

        $first = $service->getGraph($this->makeEmpty(ElementInterface::class), $workflow, 'svg');
        $second = $service->getGraph($this->makeEmpty(ElementInterface::class), $workflow, 'svg');

        $this->assertSame('<svg 1/>', $first);
        $this->assertSame($first, $second);
        $this->assertSame(1, $inner->calls);
    }

    public function testGraphIsRenderedAgainForOtherPlacesFormatOrWorkflow(): void
    {
        $inner = new CountingGraphService();
        $service = $this->createService($inner);
        $element = $this->makeEmpty(ElementInterface::class);

        $service->getGraph($element, $this->createWorkflow('product', ['open']), 'svg');
        $service->getGraph($element, $this->createWorkflow('product', ['closed']), 'svg');
        $service->getGraph($element, $this->createWorkflow('product', ['open']), 'png');
        $service->getGraph($element, $this->createWorkflow('asset', ['open']), 'svg');

        $this->assertSame(4, $inner->calls);
    }

    public function testPlaceNamesContainingDelimitersDoNotShareCacheEntry(): void
    {
        $inner = new CountingGraphService();
        $service = $this->createService($inner);
        $element = $this->makeEmpty(ElementInterface::class);

        $service->getGraph($element, $this->createWorkflow('product', ['a,b']), 'svg');
        $service->getGraph($element, $this->createWorkflow('product', ['a', 'b']), 'svg');

        $this->assertSame(2, $inner->calls);
    }

    public function testGraphIsRenderedAgainWhenWorkflowConfigurationChanges(): void
    {
        $inner = new CountingGraphService();
        $cache = new ArrayAdapter();
        $element = $this->makeEmpty(ElementInterface::class);
        $workflow = $this->createWorkflow('product', ['open']);

        (new CachedWorkflowGraphService($inner, $cache, ['product' => ['label' => 'Old']]))
            ->getGraph($element, $workflow, 'svg');
        (new CachedWorkflowGraphService($inner, $cache, ['product' => ['label' => 'New']]))
            ->getGraph($element, $workflow, 'svg');

        $this->assertSame(2, $inner->calls);
    }

    public function testEmptyOutputIsNotCached(): void
    {
        $inner = new CountingGraphService(true);
        $service = $this->createService($inner);
        $element = $this->makeEmpty(ElementInterface::class);
        $workflow = $this->createWorkflow('product', ['open']);

        $this->assertSame('', $service->getGraph($element, $workflow, 'svg'));
        $this->assertSame('', $service->getGraph($element, $workflow, 'svg'));
        $this->assertSame(2, $inner->calls);
    }

    private function createService(WorkflowGraphServiceInterface $inner): CachedWorkflowGraphService
    {
        return new CachedWorkflowGraphService($inner, new ArrayAdapter(), ['product' => ['label' => 'Product']]);
    }

    private function createWorkflow(string $name, array $places): WorkflowInterface
    {
        return $this->makeEmpty(WorkflowInterface::class, [
            'getName' => $name,
            'getMarking' => new Marking(array_fill_keys($places, 1)),
        ]);
    }
}

/**
 * @internal
 */
final class CountingGraphService implements WorkflowGraphServiceInterface
{
    public int $calls = 0;

    public function __construct(private readonly bool $empty = false)
    {
    }

    public function getGraph(ElementInterface $element, WorkflowInterface $workflow, string $format): string
    {
        $this->calls++;

        return $this->empty ? '' : '<svg ' . $this->calls . '/>';
    }
}
