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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\CompactLayoutHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\CustomLayoutRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\LayoutService;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\StoredDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\PreResponse\LayoutEvent;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\ObjectLayoutHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Layout;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Text;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class LayoutServiceTest extends Unit
{
    private const string CLASS_ID = 'CAR';

    private const string TWIG_SOURCE = '{{ object.getKey() }}';

    /**
     * The class definition editor must receive the stored layout definition: it is neither enriched
     * (which renders the Twig of Text layout components) nor loaded in admin mode (which would
     * materialize display-only values such as the valid units of quantity value fields) — otherwise
     * saving the editor would persist the resolved values in place of the source.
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

        $pimcoreResolver = $this->createMock(PimcoreResolverInterface::class);
        $pimcoreResolver->method('inAdmin')->willReturn(true);
        $pimcoreResolver->expects($this->once())->method('unsetAdminMode');
        $pimcoreResolver->expects($this->once())->method('setAdminMode');

        $classDefinitionRepository = $this->createMock(ClassDefinitionRepositoryInterface::class);
        $classDefinitionRepository
            ->expects($this->once())
            ->method('getClassDefinitionById')
            ->with(self::CLASS_ID)
            ->willReturn($class);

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
            $classDefinitionRepository,
            $this->createStub(DataObjectServiceInterface::class),
            $this->createStub(CompactLayoutHydratorInterface::class),
            $this->createStub(CustomLayoutRepositoryInterface::class),
            $hydrator,
            $this->createStub(SecurityServiceInterface::class),
            new StoredDefinitionService($pimcoreResolver),
            $eventDispatcher,
        );

        $this->assertSame($hydratedLayout, $service->getClassLayout(self::CLASS_ID));
        $this->assertSame(self::TWIG_SOURCE, $text->getHtml());
    }
}
