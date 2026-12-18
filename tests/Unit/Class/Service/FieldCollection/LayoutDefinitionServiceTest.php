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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Service\FieldCollection;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\ConfigLayoutDefinitionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\FieldCollection\LayoutDefinitionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\FieldCollectionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\ConfigLayoutDefinition;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\FieldCollection\LayoutDefinition;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\FieldCollection\LayoutDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\StoredDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ActiveGroupTitleEnricherInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\ClassDefinition\Data\QuantityValue;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection\Definition;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class LayoutDefinitionServiceTest extends Unit
{
    private const int OBJECT_ID = 5;

    private const string CLASS_ID = 'CAR';

    private const string COLLECTION_KEY = 'technical';

    private const string CALL_ENRICH = 'enrich';

    private const string CALL_TITLES = 'titles';

    private const string CALL_HYDRATE = 'hydrate';

    /**
     * A classification store field nested in a field collection is reached through this endpoint only,
     * so its already-active group and key titles have to be filled here as well.
     */
    public function testGetLayoutDefinitionsForObjectFillsClassificationStoreTitlesBeforeHydration(): void
    {
        $panel = new Panel();
        $panel->setName('pimcore_root');

        $definition = $this->createMock(Definition::class);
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

        $hydratedDefinition = new LayoutDefinition(self::COLLECTION_KEY, 'layout');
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

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        $service = new LayoutDefinitionService(
            $this->createServiceResolver($user),
            $securityService,
            $dataObjectServiceResolver,
            $this->createClassDefinitionResolver(),
            $this->createDefinitionResolver($definition),
            $this->createStub(FieldCollectionRepositoryInterface::class),
            $layoutDefinitionHydrator,
            $this->createStub(ConfigLayoutDefinitionHydratorInterface::class),
            $eventDispatcher,
            $activeGroupTitleEnricher,
            new StoredDefinitionService($this->createStub(PimcoreResolverInterface::class)),
        );

        $this->assertSame([$hydratedDefinition], $service->getLayoutDefinitionsForObject(self::OBJECT_ID));
        $this->assertSame([self::CALL_ENRICH, self::CALL_TITLES, self::CALL_HYDRATE], $calls);
    }

    private function createServiceResolver(User $user): ServiceResolverInterface
    {
        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getClassId')->willReturn(self::CLASS_ID);
        // The service enforces view permission on the object before it resolves any layout.
        $dataObject->method('isAllowed')->willReturnCallback(
            static fn (string $type, ?User $checkedUser = null): bool => $checkedUser === $user
                && $type === ElementPermissions::VIEW_PERMISSION
        );

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver
            ->method('getElementById')
            ->with(ElementTypes::TYPE_OBJECT, self::OBJECT_ID)
            ->willReturn($dataObject);

        return $serviceResolver;
    }

    private function createClassDefinitionResolver(): ClassDefinitionResolverInterface
    {
        // setAllowedTypes() loads the definition from disk, which a unit test has no checkout for
        $fieldCollections = $this->createMock(Fieldcollections::class);
        $fieldCollections->method('getAllowedTypes')->willReturn([self::COLLECTION_KEY]);

        $classDefinition = new ClassDefinition();
        $classDefinition->setFieldDefinitions(['technicalData' => $fieldCollections]);

        $classDefinitionResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classDefinitionResolver
            ->method('getById')
            ->with(self::CLASS_ID)
            ->willReturn($classDefinition);

        return $classDefinitionResolver;
    }

    private function createDefinitionResolver(Definition $definition): DefinitionResolverInterface
    {
        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver
            ->method('getByKey')
            ->with(self::COLLECTION_KEY)
            ->willReturn($definition);

        return $definitionResolver;
    }

    /**
     * The field collection editor must receive the stored definition: loaded in admin mode, an empty "valid
     * units" setting would be materialized into every existing unit and persisted by the next save.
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
        $definition = new Definition();
        $definition->setLayoutDefinitions($panel);

        $state = [];
        $repository = $this->createMock(FieldCollectionRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('getFieldCollectionByKey')
            ->with(self::COLLECTION_KEY)
            ->willReturnCallback(static function () use (&$state, $definition): Definition {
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
            $repository,
            $this->createStub(LayoutDefinitionHydratorInterface::class),
            $configHydrator,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(ActiveGroupTitleEnricherInterface::class),
            new StoredDefinitionService($this->createAdminModeResolver($state)),
        );

        $this->assertSame($configLayoutDefinition, $service->getLayoutDefinitionByKey(self::COLLECTION_KEY));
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
