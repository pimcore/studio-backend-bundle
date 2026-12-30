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
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\CustomLayout\CustomLayoutHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\CustomLayoutRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\CustomLayout\CustomLayout;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\CustomLayoutService;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\StoredDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Export\Service\DownloadServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LayoutServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\CustomLayout as CoreLayout;
use Pimcore\Model\DataObject\ClassDefinition\Data\QuantityValue;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The custom layout editors must receive the stored definition: loaded in admin mode, an empty "valid units"
 * setting of a quantity value field would be materialized into every existing unit and persisted by the next save.
 *
 * @internal
 */
final class CustomLayoutServiceStoredDefinitionTest extends Unit
{
    private const string LAYOUT_ID = 'layout_1';

    private const string BRICK_KEY = 'technical';

    private const string CLASS_ID = 'CAR';

    /**
     * @throws Exception
     */
    public function testGetCustomLayoutLoadsTheStoredDefinitionWithoutAdminMode(): void
    {
        $this->assertLoadsStoredDefinition(
            self::LAYOUT_ID,
            static fn (CustomLayoutService $service): CustomLayout => $service->getCustomLayout(self::LAYOUT_ID)
        );
    }

    /**
     * @throws Exception
     */
    public function testGetBrickCustomLayoutLoadsTheStoredDefinitionWithoutAdminMode(): void
    {
        $this->assertLoadsStoredDefinition(
            self::LAYOUT_ID . '.brick.' . self::BRICK_KEY,
            static fn (CustomLayoutService $service): CustomLayout => $service->getBrickCustomLayout(
                self::BRICK_KEY,
                self::LAYOUT_ID
            )
        );
    }

    /**
     * @param callable(CustomLayoutService): CustomLayout $read
     *
     * @throws Exception
     */
    private function assertLoadsStoredDefinition(string $repositoryLayoutId, callable $read): void
    {
        $qv = new QuantityValue();
        $qv->setName('qvEmpty');
        $qv->setValidUnits([]);
        $panel = new Panel();
        $panel->setName('pimcore_root');
        $panel->setChildren([$qv]);

        $coreLayout = new CoreLayout();
        $coreLayout->setId($repositoryLayoutId);
        $coreLayout->setLayoutDefinitions($panel);

        $state = ['admin' => true];
        $repository = $this->createMock(CustomLayoutRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('getCustomLayout')
            ->with($repositoryLayoutId)
            ->willReturnCallback(static function () use (&$state, $coreLayout): CoreLayout {
                $state['adminDuringLoad'] = $state['admin'];

                return $coreLayout;
            });

        $hydratedLayout = new CustomLayout(self::LAYOUT_ID, self::LAYOUT_ID, '', 0, 0, null, self::CLASS_ID);
        $hydrator = $this->createMock(CustomLayoutHydratorInterface::class);
        $hydrator
            ->expects($this->once())
            ->method('hydrateLayout')
            ->with($this->identicalTo($coreLayout))
            ->willReturn($hydratedLayout);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        $service = new CustomLayoutService(
            $repository,
            $hydrator,
            $this->createStub(DataObjectServiceInterface::class),
            $this->createStub(DownloadServiceInterface::class),
            $eventDispatcher,
            $this->createStub(LayoutServiceInterface::class),
            new StoredDefinitionService($this->createAdminModeResolver($state))
        );

        $this->assertSame($hydratedLayout, $read($service));
        $this->assertFalse($state['adminDuringLoad']);
        $this->assertTrue($state['admin']);
        $this->assertSame([], $qv->getValidUnits());
    }

    /**
     * @param array<string, bool> $state
     *
     * @throws Exception
     */
    private function createAdminModeResolver(array &$state): PimcoreResolverInterface
    {
        $resolver = $this->createMock(PimcoreResolverInterface::class);
        $resolver->method('inAdmin')->willReturnCallback(static function () use (&$state): bool {
            return $state['admin'];
        });
        $resolver->expects($this->once())->method('unsetAdminMode')->willReturnCallback(
            static function () use (&$state): void {
                $state['admin'] = false;
            }
        );
        $resolver->expects($this->once())->method('setAdminMode')->willReturnCallback(
            static function () use (&$state): void {
                $state['admin'] = true;
            }
        );

        return $resolver;
    }
}
