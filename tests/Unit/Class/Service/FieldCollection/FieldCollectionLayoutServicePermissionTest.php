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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\ConfigLayoutDefinitionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\FieldCollection\LayoutDefinitionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\FieldCollectionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\FieldCollection\LayoutDefinition;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\FieldCollection\LayoutDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ActiveGroupTitleEnricherInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection\Definition;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The object layout route must only return field collection layouts of the requested object's class,
 * and only for objects the current user may view.
 *
 * @internal
 */
final class FieldCollectionLayoutServicePermissionTest extends Unit
{
    private const int OBJECT_A = 5;

    private const int OBJECT_B = 6;

    private const string CLASS_A = 'CLASS_A';

    private const string CLASS_B = 'CLASS_B';

    private const string COLLECTION_A = 'collectionOfClassA';

    private const string COLLECTION_B = 'collectionOfClassB';

    private User $user;

    /**
     * @var string[]
     */
    private array $resolvedCollectionKeys = [];

    protected function _before(): void
    {
        $this->user = new User();
        $this->resolvedCollectionKeys = [];
    }

    /**
     * @throws Exception
     */
    public function testForbiddenElementIsRejectedBeforeAnyDefinitionIsResolved(): void
    {
        $classResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classResolver->expects($this->never())->method('getById');

        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver->expects($this->never())->method('getByKey');

        $service = $this->createService(
            [self::OBJECT_A => $this->createDataObject(self::CLASS_A, view: false, list: true)],
            $classResolver,
            $definitionResolver
        );

        $this->expectException(ForbiddenException::class);
        $service->getLayoutDefinitionsForObject(self::OBJECT_A);
    }

    /**
     * @throws Exception
     */
    public function testMissingElementIsRejectedBeforeAnyDefinitionIsResolved(): void
    {
        $classResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classResolver->expects($this->never())->method('getById');

        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver->expects($this->never())->method('getByKey');

        $service = $this->createService([], $classResolver, $definitionResolver);

        $this->expectException(NotFoundException::class);
        $service->getLayoutDefinitionsForObject(self::OBJECT_A);
    }

    /**
     * @throws Exception
     */
    public function testMissingClassDefinitionIsReportedAsNotFound(): void
    {
        $classResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classResolver->method('getById')->willReturn(null);

        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver->expects($this->never())->method('getByKey');

        $service = $this->createService(
            [self::OBJECT_A => $this->createDataObject(self::CLASS_A, view: true, list: true)],
            $classResolver,
            $definitionResolver
        );

        $this->expectException(NotFoundException::class);
        $service->getLayoutDefinitionsForObject(self::OBJECT_A);
    }

    /**
     * The service is shared, so field collection types of a previously requested object
     * must not leak into the response for another object.
     *
     * @throws Exception
     */
    public function testFieldCollectionTypesDoNotAccumulateAcrossCalls(): void
    {
        $service = $this->createService(
            [
                self::OBJECT_A => $this->createDataObject(self::CLASS_A, view: true, list: true),
                self::OBJECT_B => $this->createDataObject(self::CLASS_B, view: true, list: true),
            ],
            $this->createClassDefinitionResolver(),
            $this->createDefinitionResolver()
        );

        $this->assertCount(1, $service->getLayoutDefinitionsForObject(self::OBJECT_A));
        $this->assertSame([self::COLLECTION_A], $this->resolvedCollectionKeys);

        $this->resolvedCollectionKeys = [];

        $this->assertCount(1, $service->getLayoutDefinitionsForObject(self::OBJECT_B));
        $this->assertSame([self::COLLECTION_B], $this->resolvedCollectionKeys);
    }

    private function createDataObject(string $classId, bool $view, bool $list): Concrete
    {
        $user = $this->user;
        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getClassId')->willReturn($classId);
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
        $classDefinitions = [
            self::CLASS_A => $this->createClassDefinition(self::COLLECTION_A),
            self::CLASS_B => $this->createClassDefinition(self::COLLECTION_B),
        ];

        $classResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classResolver->method('getById')->willReturnCallback(
            static fn (string $id): ?ClassDefinition => $classDefinitions[$id] ?? null
        );

        return $classResolver;
    }

    private function createClassDefinition(string $allowedType): ClassDefinition
    {
        // setAllowedTypes() loads the definition from disk, which a unit test has no checkout for
        $fieldCollections = $this->createMock(Fieldcollections::class);
        $fieldCollections->method('getAllowedTypes')->willReturn([$allowedType]);

        $classDefinition = new ClassDefinition();
        $classDefinition->setFieldDefinitions(['collections' => $fieldCollections]);

        return $classDefinition;
    }

    private function createDefinitionResolver(): DefinitionResolverInterface
    {
        $panel = new Panel();
        $panel->setName('pimcore_root');

        $definition = $this->createMock(Definition::class);
        $definition->method('getLayoutDefinitions')->willReturn($panel);

        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver->method('getByKey')->willReturnCallback(
            function (string $key) use ($definition): Definition {
                $this->resolvedCollectionKeys[] = $key;

                return $definition;
            }
        );

        return $definitionResolver;
    }

    /**
     * @param array<int, Concrete> $dataObjects
     */
    private function createService(
        array $dataObjects,
        ClassDefinitionResolverInterface $classResolver,
        DefinitionResolverInterface $definitionResolver
    ): LayoutDefinitionService {
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($this->user);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturnCallback(
            static fn (string $type, int $id): ?Concrete => $dataObjects[$id] ?? null
        );

        $layoutDefinitionHydrator = $this->createMock(LayoutDefinitionHydratorInterface::class);
        $layoutDefinitionHydrator->method('hydrate')->willReturn(new LayoutDefinition('collection', 'layout'));

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        return new LayoutDefinitionService(
            $serviceResolver,
            $securityService,
            $this->createMock(DataObjectServiceResolverInterface::class),
            $classResolver,
            $definitionResolver,
            $this->createMock(FieldCollectionRepositoryInterface::class),
            $layoutDefinitionHydrator,
            $this->createMock(ConfigLayoutDefinitionHydratorInterface::class),
            $eventDispatcher,
            $this->createMock(ActiveGroupTitleEnricherInterface::class),
        );
    }
}
