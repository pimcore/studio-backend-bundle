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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Controller\ObjectBrick;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Class\Controller\ObjectBrick\CollectionController;
use Pimcore\Bundle\StudioBackendBundle\Class\Controller\ObjectBrick\GetController;
use Pimcore\Bundle\StudioBackendBundle\Class\Controller\ObjectBrick\LayoutController;
use Pimcore\Bundle\StudioBackendBundle\Class\Controller\ObjectBrick\LayoutDefinitionController;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use function sprintf;

/**
 * Regression test for GHSA-wpx8-6h4x-gj79.
 *
 * @internal
 */
final class ObjectBrickControllerPermissionTest extends Unit
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function controllerProvider(): iterable
    {
        yield GetController::class => [GetController::class];
        yield LayoutDefinitionController::class => [LayoutDefinitionController::class];
    }

    /**
     * @dataProvider controllerProvider
     *
     * @param class-string $controllerClass
     */
    public function testRequiresObjectBricksPermission(string $controllerClass): void
    {
        $attributes = $this->resolveActionMethod(new ReflectionClass($controllerClass))
            ->getAttributes(IsGranted::class);

        $this->assertNotEmpty($attributes, sprintf('%s is missing an #[IsGranted] attribute.', $controllerClass));
        $this->assertSame(UserPermissions::OBJECT_BRICKS->value, $attributes[0]->newInstance()->attribute);
    }

    public function testLayoutForObjectRequiresDataObjectsPermission(): void
    {
        $attributes = $this->resolveActionMethod(new ReflectionClass(LayoutController::class))
            ->getAttributes(IsGranted::class);

        $this->assertNotEmpty($attributes, 'LayoutController is missing an #[IsGranted] attribute.');
        $this->assertSame(UserPermissions::DATA_OBJECTS->value, $attributes[0]->newInstance()->attribute);
    }

    public function testCollectionEnforcesPermission(): void
    {
        $reflection = new ReflectionClass(CollectionController::class);
        $method = $this->resolveActionMethod($reflection);
        $hasAttribute = $method->getAttributes(IsGranted::class) !== [];

        $source = '';
        $file = $reflection->getFileName();
        if ($file !== false) {
            $source = (string) file($file) === '' ? '' : implode('', file($file));
        }
        $hasInlineCheck = str_contains($source, 'denyAccessUnlessGranted');

        $this->assertTrue(
            $hasAttribute || $hasInlineCheck,
            'CollectionController action has no permission check.'
        );
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function resolveActionMethod(ReflectionClass $reflection): ReflectionMethod
    {
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isConstructor() && $method->getAttributes(Route::class) !== []) {
                return $method;
            }
        }

        throw new RuntimeException(sprintf('%s has no routed method.', $reflection->getName()));
    }
}
