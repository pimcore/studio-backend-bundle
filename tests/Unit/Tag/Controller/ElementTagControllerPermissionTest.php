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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Tag\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Tag\Controller\Element\AssignController;
use Pimcore\Bundle\StudioBackendBundle\Tag\Controller\Element\BatchOperationController;
use Pimcore\Bundle\StudioBackendBundle\Tag\Controller\Element\CollectionController;
use Pimcore\Bundle\StudioBackendBundle\Tag\Controller\Element\UnassignController;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use ReflectionAttribute;
use ReflectionException;
use ReflectionMethod;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The element tag routes require the tag permission and the permission of the element type.
 *
 * @internal
 */
final class ElementTagControllerPermissionTest extends Unit
{
    /**
     * @return iterable<string, array{class-string, string, UserPermissions}>
     */
    public static function actionProvider(): iterable
    {
        yield 'list' => [CollectionController::class, 'getTags', UserPermissions::TAGS_CONFIGURATION];
        yield 'assign' => [AssignController::class, 'assignTag', UserPermissions::TAGS_ASSIGNMENT];
        yield 'unassign' => [UnassignController::class, 'unassignTag', UserPermissions::TAGS_ASSIGNMENT];
        yield 'batch' => [BatchOperationController::class, 'assignTag', UserPermissions::TAGS_ASSIGNMENT];
    }

    /**
     * @dataProvider actionProvider
     *
     * @param class-string $controllerClass
     *
     * @throws ReflectionException
     */
    public function testRequiresTagAndElementTypePermission(
        string $controllerClass,
        string $action,
        UserPermissions $tagPermission
    ): void {
        $granted = array_map(
            static fn (ReflectionAttribute $attribute): mixed => $attribute->newInstance()->attribute,
            (new ReflectionMethod($controllerClass, $action))->getAttributes(IsGranted::class)
        );

        $this->assertEqualsCanonicalizing(
            [$tagPermission->value, UserPermissions::ELEMENT_TYPE_PERMISSION->value],
            $granted
        );
    }
}
