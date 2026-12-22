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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\ObjectBrick\LayoutDefinitionService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Regression test for GHSA-m4wr-7935-wr48 (the 2025.4 counterpart of GHSA-wpx8-6h4x-gj79).
 *
 * @internal
 */
final class ObjectBrickLayoutServicePermissionTest extends Unit
{
    public function testForbiddenElementIsPropagated(): void
    {
        $dataObjectService = $this->createMock(DataObjectServiceInterface::class);
        $dataObjectService->method('getDataObjectElement')->willThrowException(new ForbiddenException());

        $legacyResolver = $this->createMock(DataObjectResolverInterface::class);
        $legacyResolver->method('getById')->willReturn(null);

        $definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $definitionResolver->expects($this->never())->method('getByKey');

        $service = $this->buildService([
            DataObjectServiceInterface::class => $dataObjectService,
            DefinitionResolverInterface::class => $definitionResolver,
            DataObjectResolverInterface::class => $legacyResolver,
        ]);

        $this->expectException(ForbiddenException::class);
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
