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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Service\ObjectBrick;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\ConfigLayoutDefinitionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\ObjectBrick\LayoutDefinitionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ObjectBrickRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\ConfigLayoutDefinition;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\ObjectBrick\LayoutDefinition;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\ObjectBrick\LayoutDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\StoredDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ActiveGroupTitleEnricherInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\ClassDefinition\Data\QuantityValue;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Objectbrick\Definition as ObjectBrickDefinition;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class LayoutDefinitionServiceTest extends Unit
{
    private const int OBJECT_ID = 42;

    private const string CLASS_ID = 'CAR';

    private const string BRICK_KEY = 'technical';

    private const string CALL_ENRICH = 'enrich';

    private const string CALL_TITLES = 'titles';

    private const string CALL_HYDRATE = 'hydrate';

    /**
     * A classification store field nested in an object brick is reached through this endpoint only, so
     * its already-active group and key titles have to be filled here as well.
     *
     * @throws Exception
     */
    public function testGetLayoutDefinitionsForObjectFillsClassificationStoreTitlesBeforeHydration(): void
    {
        $panel = new Panel();
        $panel->setName('pimcore_root');

        $definition = $this->createMock(ObjectBrickDefinition::class);
        $definition->method('getLayoutDefinitions')->willReturn($panel);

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

        $hydratedDefinition = new LayoutDefinition(self::BRICK_KEY, 'layout');
        $layoutDefinitionHydrator = $this->createMock(LayoutDefinitionHydratorInterface::class);
        $layoutDefinitionHydrator
            ->expects($this->once())
            ->method('hydrate')
            ->with($this->identicalTo($definition))
            ->willReturnCallback(static function () use (&$calls, $hydratedDefinition): LayoutDefinition {
                $calls[] = self::CALL_HYDRATE;

                return $hydratedDefinition;
            });

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        $user = new User();
        $service = $this->createService(
            $user,
            $this->createDataObject($user, view: true, list: true),
            $this->createClassDefinitionResolver(),
            $this->createDefinitionResolver($definition),
            $layoutDefinitionHydrator,
            $dataObjectServiceResolver,
            $eventDispatcher,
            $activeGroupTitleEnricher,
        );

        $this->assertSame([$hydratedDefinition], $service->getLayoutDefinitionsForObject(self::OBJECT_ID));
        $this->assertSame([self::CALL_ENRICH, self::CALL_TITLES, self::CALL_HYDRATE], $calls);
    }

    /**
     * @throws Exception
     */
    public function testUserWithoutViewPermissionOnObjectIsRejected(): void
    {
        $user = new User();
        $dataObject = $this->createDataObject($user, view: false, list: true);

        $classDefinitionResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classDefinitionResolver->expects($this->never())->method('getById');

        $service = $this->createService($user, $dataObject, $classDefinitionResolver);

        $this->expectException(ForbiddenException::class);

        $service->getLayoutDefinitionsForObject(self::OBJECT_ID);
    }

    /**
     * @throws Exception
     */
    public function testObjectTheUserMayNotListIsReportedAsNotFound(): void
    {
        $user = new User();
        $dataObject = $this->createDataObject($user, view: false, list: false);

        $classDefinitionResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classDefinitionResolver->expects($this->never())->method('getById');

        $service = $this->createService($user, $dataObject, $classDefinitionResolver);

        $this->expectException(NotFoundException::class);

        $service->getLayoutDefinitionsForObject(self::OBJECT_ID);
    }

    /**
     * @throws Exception
     */
    public function testUserWithViewPermissionOnObjectGetsLayoutDefinitions(): void
    {
        $user = new User();
        $dataObject = $this->createDataObject($user, view: true, list: true);

        $brickField = $this->createMock(Objectbricks::class);
        $brickField->method('getName')->willReturn('bricks');
        $brickField->method('getAllowedTypes')->willReturn(['BrickA', 'BrickB']);

        $classDefinition = new ClassDefinition();
        $classDefinition->setFieldDefinitions(['bricks' => $brickField]);

        $classDefinitionResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classDefinitionResolver->expects($this->once())
            ->method('getById')
            ->with(self::CLASS_ID)
            ->willReturn($classDefinition);

        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver->method('getByKey')->willReturnCallback(
            function (string $key): ObjectBrickDefinition {
                $definition = $this->createMock(ObjectBrickDefinition::class);
                $definition->method('getKey')->willReturn($key);

                return $definition;
            }
        );

        $hydrator = $this->createMock(LayoutDefinitionHydratorInterface::class);
        $hydrator->method('hydrate')->willReturnCallback(
            static fn (ObjectBrickDefinition $definition): LayoutDefinition
                => new LayoutDefinition($definition->getKey(), 'panel')
        );

        $dataObjectServiceResolver = $this->createMock(DataObjectServiceResolverInterface::class);
        $dataObjectServiceResolver->expects($this->exactly(2))->method('enrichLayoutDefinition');

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->exactly(2))->method('dispatch');

        $service = $this->createService(
            $user,
            $dataObject,
            $classDefinitionResolver,
            $definitionResolver,
            $hydrator,
            $dataObjectServiceResolver,
            $eventDispatcher
        );

        $result = $service->getLayoutDefinitionsForObject(self::OBJECT_ID);

        $this->assertCount(2, $result);
        $this->assertSame('BrickA', $result[0]->getKey());
        $this->assertSame('BrickB', $result[1]->getKey());
    }

    private function createDataObject(User $user, bool $view, bool $list): Concrete
    {
        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getClassId')->willReturn(self::CLASS_ID);
        $dataObject->method('isAllowed')->willReturnCallback(
            static fn (string $type, ?User $checkedUser = null): bool => $checkedUser === $user
                && match ($type) {
                    ElementPermissions::VIEW_PERMISSION => $view,
                    ElementPermissions::LIST_PERMISSION => $list,
                    default => false,
                }
        );

        return $dataObject;
    }

    private function createClassDefinitionResolver(): ClassDefinitionResolverInterface
    {
        // setAllowedTypes() loads the definition from disk, which a unit test has no checkout for
        $objectBricks = $this->createMock(Objectbricks::class);
        $objectBricks->method('getName')->willReturn('technicalData');
        $objectBricks->method('getAllowedTypes')->willReturn([self::BRICK_KEY]);

        $classDefinition = new ClassDefinition();
        $classDefinition->setFieldDefinitions(['technicalData' => $objectBricks]);

        $classDefinitionResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classDefinitionResolver
            ->method('getById')
            ->with(self::CLASS_ID)
            ->willReturn($classDefinition);

        return $classDefinitionResolver;
    }

    private function createDefinitionResolver(ObjectBrickDefinition $definition): DefinitionResolverInterface
    {
        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver
            ->method('getByKey')
            ->with(self::BRICK_KEY)
            ->willReturn($definition);

        return $definitionResolver;
    }

    private function createService(
        User $user,
        Concrete $dataObject,
        ClassDefinitionResolverInterface $classDefinitionResolver,
        ?DefinitionResolverInterface $definitionResolver = null,
        ?LayoutDefinitionHydratorInterface $hydrator = null,
        ?DataObjectServiceResolverInterface $dataObjectServiceResolver = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?ActiveGroupTitleEnricherInterface $activeGroupTitleEnricher = null,
    ): LayoutDefinitionService {
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->with('object', self::OBJECT_ID)->willReturn($dataObject);

        return new LayoutDefinitionService(
            $serviceResolver,
            $securityService,
            $dataObjectServiceResolver ?? $this->createMock(DataObjectServiceResolverInterface::class),
            $classDefinitionResolver,
            $definitionResolver ?? $this->createMock(DefinitionResolverInterface::class),
            $hydrator ?? $this->createMock(LayoutDefinitionHydratorInterface::class),
            $this->createStub(ObjectBrickRepositoryInterface::class),
            $this->createStub(ConfigLayoutDefinitionHydratorInterface::class),
            $eventDispatcher ?? $this->createMock(EventDispatcherInterface::class),
            $activeGroupTitleEnricher ?? $this->createStub(ActiveGroupTitleEnricherInterface::class),
            new StoredDefinitionService($this->createStub(PimcoreResolverInterface::class)),
        );
    }

    /**
     * The object brick editor must receive the stored definition: loaded in admin mode, an empty "valid units"
     * setting would be materialized into every existing unit and persisted by the next save.
     *
     * @throws Exception
     */
    public function testGetLayoutDefinitionByKeyLoadsTheStoredDefinitionWithoutAdminMode(): void
    {
        $qv = new QuantityValue();
        $qv->setName('qvEmpty');
        $qv->setValidUnits([]);
        $panel = new Panel();
        $panel->setName('pimcore_root');
        $panel->setChildren([$qv]);
        $definition = new ObjectBrickDefinition();
        $definition->setLayoutDefinitions($panel);

        $state = [];
        $repository = $this->createMock(ObjectBrickRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('getObjectBrickByKey')
            ->with(self::BRICK_KEY)
            ->willReturnCallback(static function () use (&$state, $definition): ObjectBrickDefinition {
                $state['adminDuringLoad'] = $state['admin'];

                return $definition;
            });

        $configLayoutDefinition = $this->createConfigLayoutDefinition();
        $configHydrator = $this->createMock(ConfigLayoutDefinitionHydratorInterface::class);
        $configHydrator
            ->expects($this->once())
            ->method('hydrate')
            ->with($this->identicalTo($panel))
            ->willReturn($configLayoutDefinition);

        $service = new LayoutDefinitionService(
            $this->createStub(ServiceResolverInterface::class),
            $this->createStub(SecurityServiceInterface::class),
            $this->createStub(DataObjectServiceResolverInterface::class),
            $this->createStub(ClassDefinitionResolverInterface::class),
            $this->createStub(DefinitionResolverInterface::class),
            $this->createStub(LayoutDefinitionHydratorInterface::class),
            $repository,
            $configHydrator,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(ActiveGroupTitleEnricherInterface::class),
            new StoredDefinitionService($this->createAdminModeResolver($state)),
        );

        $this->assertSame($configLayoutDefinition, $service->getLayoutDefinitionByKey(self::BRICK_KEY));
        $this->assertFalse($state['adminDuringLoad']);
        $this->assertTrue($state['admin']);
        $this->assertSame([], $qv->getValidUnits());
    }

    /**
     * A resolver that starts in admin mode (as every Studio API request does) and records the admin mode
     * state at the moment the definition is loaded.
     *
     * @param array<string, bool> $state
     *
     * @throws Exception
     */
    private function createAdminModeResolver(array &$state): PimcoreResolverInterface
    {
        $state['admin'] = true;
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

    private function createConfigLayoutDefinition(): ConfigLayoutDefinition
    {
        return new ConfigLayoutDefinition(
            name: 'pimcore_root',
            type: null,
            region: null,
            title: null,
            width: 0,
            height: 0,
            collapsible: false,
            collapsed: false,
            bodyStyle: null,
            datatype: 'layout',
            children: [],
            locked: false,
            fieldtype: 'panel',
            layout: null,
            border: false,
            icon: null,
            labelWidth: 100,
            labelAlign: 'left',
        );
    }
}
