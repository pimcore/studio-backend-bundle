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
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\CustomLayoutRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ActiveGroupTitleEnricherInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\PreResponse\LayoutEvent;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\ObjectLayoutHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Layout;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\LayoutService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\PreviewConfigServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LayoutServiceInterface as SecurityLayoutServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\CustomLayout;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Text;
use Pimcore\Model\DataObject\Concrete;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class LayoutServiceTest extends Unit
{
    private const string CLASS_ID = 'CAR';

    private const string TWIG_SOURCE = '{{ object.getKey() }}';

    private const int OBJECT_ID = 5;

    private const string CUSTOM_LAYOUT_ID = 'CAR_custom';

    private const string CALL_ENRICH = 'enrich';

    private const string CALL_TITLES = 'titles';

    private const string CALL_HYDRATE = 'hydrate';

    /**
     * The class definition editor must receive the stored layout definition. Enriching it renders the
     * Twig of Text layout components (and resolves dynamic options), so saving the editor would
     * permanently replace the template with its rendered output.
     */
    public function testGetClassLayoutReturnsRawStoredDefinitionWithoutEnrichment(): void
    {
        $text = new Text();
        $text->setName('twigText');
        $text->setHtml(self::TWIG_SOURCE);

        $panel = new Panel();
        $panel->setName('pimcore_root');
        $panel->setChildren([$text]);

        $class = new ClassDefinition();
        $class->setLayoutDefinitions($panel);

        $classDefinitionRepository = $this->createMock(ClassDefinitionRepositoryInterface::class);
        $classDefinitionRepository
            ->expects($this->once())
            ->method('getClassDefinitionById')
            ->with(self::CLASS_ID)
            ->willReturn($class);

        $dataObjectServiceResolver = $this->createMock(DataObjectServiceResolverInterface::class);
        $dataObjectServiceResolver->expects($this->never())->method('enrichLayoutDefinition');

        $hydratedLayout = $this->createStub(Layout::class);
        $hydrator = $this->createMock(ObjectLayoutHydratorInterface::class);
        $hydrator
            ->expects($this->once())
            ->method('hydrateLayout')
            ->with($this->identicalTo($panel), null)
            ->willReturn($hydratedLayout);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(LayoutEvent::class), LayoutEvent::EVENT_NAME)
            ->willReturnArgument(0);

        $service = new LayoutService(
            $this->createStub(ActiveGroupTitleEnricherInterface::class),
            $classDefinitionRepository,
            $this->createStub(CustomLayoutRepositoryInterface::class),
            $this->createStub(DataObjectServiceInterface::class),
            $dataObjectServiceResolver,
            $eventDispatcher,
            $hydrator,
            $this->createStub(PreviewConfigServiceInterface::class),
            $this->createStub(SecurityLayoutServiceInterface::class),
            $this->createStub(SecurityServiceInterface::class),
            $this->createStub(WorkflowDetailsServiceInterface::class),
        );

        $this->assertSame($hydratedLayout, $service->getClassLayout(self::CLASS_ID));
        $this->assertSame(self::TWIG_SOURCE, $text->getHtml());
    }

    /**
     * A classification store field reached through the object layout needs its already-active group and
     * key titles filled before the layout is hydrated, otherwise the editor renders them without a label.
     */
    public function testGetDataObjectLayoutFillsClassificationStoreTitlesBeforeHydration(): void
    {
        $panel = new Panel();
        $panel->setName('pimcore_root');

        $class = new ClassDefinition();
        $class->setLayoutDefinitions($panel);

        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getClass')->willReturn($class);

        $dataObjectService = $this->createMock(DataObjectServiceInterface::class);
        $dataObjectService
            ->method('getDataObjectElement')
            ->willReturn($dataObject);

        $calls = [];

        $dataObjectServiceResolver = $this->createMock(DataObjectServiceResolverInterface::class);
        $dataObjectServiceResolver
            ->expects($this->once())
            ->method('enrichLayoutDefinition')
            ->willReturnCallback(function (mixed $layout) use (&$calls, $panel): void {
                $this->assertSame($panel, $layout);
                $calls[] = self::CALL_ENRICH;
            });

        $activeGroupTitleEnricher = $this->createMock(ActiveGroupTitleEnricherInterface::class);
        $activeGroupTitleEnricher
            ->expects($this->once())
            ->method('enrich')
            ->with($this->identicalTo($panel))
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = self::CALL_TITLES;
            });

        $hydratedLayout = $this->createStub(Layout::class);
        $hydrator = $this->createMock(ObjectLayoutHydratorInterface::class);
        $hydrator
            ->expects($this->once())
            ->method('hydrateLayout')
            ->with($this->identicalTo($panel), null)
            ->willReturnCallback(static function () use (&$calls, $hydratedLayout): Layout {
                $calls[] = self::CALL_HYDRATE;

                return $hydratedLayout;
            });

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        $service = new LayoutService(
            $activeGroupTitleEnricher,
            $this->createStub(ClassDefinitionRepositoryInterface::class),
            $this->createStub(CustomLayoutRepositoryInterface::class),
            $dataObjectService,
            $dataObjectServiceResolver,
            $eventDispatcher,
            $hydrator,
            $this->createStub(PreviewConfigServiceInterface::class),
            $this->createStub(SecurityLayoutServiceInterface::class),
            $this->createStub(SecurityServiceInterface::class),
            $this->createStub(WorkflowDetailsServiceInterface::class),
        );

        $this->assertSame($hydratedLayout, $service->getDataObjectLayout(self::OBJECT_ID));
        $this->assertSame([self::CALL_ENRICH, self::CALL_TITLES, self::CALL_HYDRATE], $calls);
    }

    /**
     * A custom layout belongs to one class: one of another class is answered like a missing one instead of
     * being enriched against an object that has none of its fields.
     */
    public function testGetDataObjectLayoutRefusesACustomLayoutOfAnotherClass(): void
    {
        $service = $this->createCustomLayoutService('OTHER', $this->never());

        $this->expectException(NotFoundException::class);
        $service->getDataObjectLayout(self::OBJECT_ID, self::CUSTOM_LAYOUT_ID);
    }

    public function testGetDataObjectLayoutServesACustomLayoutOfTheObjectsClass(): void
    {
        $service = $this->createCustomLayoutService(self::CLASS_ID, $this->once());

        $this->assertInstanceOf(Layout::class, $service->getDataObjectLayout(self::OBJECT_ID, self::CUSTOM_LAYOUT_ID));
    }

    /**
     * The class layout ('0') carries no class id of its own and keeps working.
     */
    public function testGetDataObjectLayoutServesTheClassLayoutForTheZeroId(): void
    {
        $service = $this->createCustomLayoutService('OTHER', $this->once());

        $this->assertInstanceOf(Layout::class, $service->getDataObjectLayout(self::OBJECT_ID, '0'));
    }

    private function createCustomLayoutService(string $customLayoutClassId, InvokedCount $hydrations): LayoutService
    {
        $panel = new Panel();
        $panel->setName('pimcore_root');

        $class = new ClassDefinition();
        $class->setId(self::CLASS_ID);
        $class->setLayoutDefinitions($panel);

        $customLayout = new CustomLayout();
        $customLayout->setId(self::CUSTOM_LAYOUT_ID);
        $customLayout->setClassId($customLayoutClassId);
        $customLayout->setLayoutDefinitions($panel);

        $customLayoutRepository = $this->createMock(CustomLayoutRepositoryInterface::class);
        $customLayoutRepository->method('getCustomLayout')->with(self::CUSTOM_LAYOUT_ID)->willReturn($customLayout);

        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getClass')->willReturn($class);

        $dataObjectService = $this->createMock(DataObjectServiceInterface::class);
        $dataObjectService->method('getDataObjectElement')->willReturn($dataObject);

        $hydrator = $this->createMock(ObjectLayoutHydratorInterface::class);
        $hydrator
            ->expects($hydrations)
            ->method('hydrateLayout')
            ->willReturn($this->createStub(Layout::class));

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        return new LayoutService(
            $this->createStub(ActiveGroupTitleEnricherInterface::class),
            $this->createStub(ClassDefinitionRepositoryInterface::class),
            $customLayoutRepository,
            $dataObjectService,
            $this->createStub(DataObjectServiceResolverInterface::class),
            $eventDispatcher,
            $hydrator,
            $this->createStub(PreviewConfigServiceInterface::class),
            $this->createStub(SecurityLayoutServiceInterface::class),
            $this->createStub(SecurityServiceInterface::class),
            $this->createStub(WorkflowDetailsServiceInterface::class),
        );
    }
}
