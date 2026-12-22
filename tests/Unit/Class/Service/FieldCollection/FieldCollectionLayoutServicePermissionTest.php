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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\FieldCollection\LayoutDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;
use ReflectionClass;
use ReflectionNamedType;
use Throwable;

/**
 * @internal
 */
final class FieldCollectionLayoutServicePermissionTest extends Unit
{
    public function testForbiddenElementIsPropagated(): void
    {
        $this->assertRejected(new ForbiddenException());
    }

    public function testNotFoundElementIsPropagated(): void
    {
        $this->assertRejected(new NotFoundException('data object', 5));
    }

    private function assertRejected(Throwable $exception): void
    {
        $dataObjectService = $this->createMock(DataObjectServiceInterface::class);
        $dataObjectService->method('getDataObjectElement')->willThrowException($exception);

        $legacyResolver = $this->createMock(DataObjectResolverInterface::class);
        $legacyResolver->method('getById')->willReturn(null);

        $classResolver = $this->createMock(ClassDefinitionResolverInterface::class);
        $classResolver->expects($this->never())->method('getById');

        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver->expects($this->never())->method('getByKey');

        $service = $this->buildService([
            DataObjectServiceInterface::class => $dataObjectService,
            ClassDefinitionResolverInterface::class => $classResolver,
            DefinitionResolverInterface::class => $definitionResolver,
            DataObjectResolverInterface::class => $legacyResolver,
        ]);

        $this->expectException($exception::class);
        $service->getLayoutDefinitionsForObject(5);
    }

    /**
     * @param array<class-string, object> $overrides
     */
    private function buildService(array $overrides): LayoutDefinitionService
    {
        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $overrides[SecurityServiceInterface::class] = $security;

        $args = [];
        $constructor = (new ReflectionClass(LayoutDefinitionService::class))->getConstructor();
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $name = $type instanceof ReflectionNamedType ? $type->getName() : '';
            $args[] = $overrides[$name] ?? $this->createMock($name);
        }

        return new LayoutDefinitionService(...$args);
    }
}
