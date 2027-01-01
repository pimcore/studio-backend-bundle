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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Controller\Asset;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Controller\Asset\CollectionController;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\QueryParameterValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;

/**
 * The filters of the asset metadata list are taken from the query, not from the route.
 *
 * @internal
 */
final class CollectionControllerTest extends Unit
{
    public function testTheFiltersAreReadFromTheQuery(): void
    {
        $arguments = $this->resolveArguments(new Request(['subType' => 'document', 'group' => 'example']));

        $this->assertSame(['subType' => 'document', 'group' => 'example'], $arguments);
    }

    public function testTheFiltersAreOptional(): void
    {
        $arguments = $this->resolveArguments(new Request());

        $this->assertSame(['subType' => null, 'group' => null], $arguments);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveArguments(Request $request): array
    {
        $resolver = new QueryParameterValueResolver();
        $arguments = [];

        $controller = (new ReflectionClass(CollectionController::class))->newInstanceWithoutConstructor();
        $metadata = (new ArgumentMetadataFactory())->createArgumentMetadata(
            [$controller, 'getAssetPredefinedMetadata']
        );
        foreach ($metadata as $argument) {
            $values = $resolver->resolve($request, $argument);
            $arguments[$argument->getName()] = $values === [] ? $argument->getDefaultValue() : $values[0];
        }

        return $arguments;
    }
}
