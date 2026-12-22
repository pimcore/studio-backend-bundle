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
use Pimcore\Bundle\StudioBackendBundle\Class\Service\ObjectBrick\ObjectBrickServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Voter\HasOneOfUserPermissionVoter;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Model\UserInterface;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;
use function in_array;
use function sprintf;

/**
 * Regression test for GHSA-m4wr-7935-wr48 (the 2025.4 counterpart of GHSA-wpx8-6h4x-gj79).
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

    /**
     * @return iterable<string, array{string[]}>
     */
    public static function deniedPermissionsProvider(): iterable
    {
        yield 'no permission' => [[]];
        yield 'objects only' => [[UserPermissions::DATA_OBJECTS->value]];
        yield 'unrelated permissions' => [[UserPermissions::DATA_OBJECTS->value, UserPermissions::DOCUMENTS->value]];
    }

    /**
     * @dataProvider deniedPermissionsProvider
     *
     * @param string[] $permissions
     */
    public function testCollectionIsDeniedWithoutObjectBrickPermission(array $permissions): void
    {
        $objectBrickService = $this->createMock(ObjectBrickServiceInterface::class);
        $objectBrickService->expects($this->never())->method('listObjectBricks');

        $controller = $this->buildCollectionController($objectBrickService, $permissions);

        $this->expectException(ForbiddenException::class);
        $controller->getObjectBrickCollection();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedPermissionProvider(): iterable
    {
        yield 'classes' => [UserPermissions::CLASS_DEFINITION->value];
        yield 'objectbricks' => [UserPermissions::OBJECT_BRICKS->value];
    }

    /**
     * @dataProvider allowedPermissionProvider
     */
    public function testCollectionIsListedWithObjectBrickPermission(string $permission): void
    {
        $objectBrickService = $this->createMock(ObjectBrickServiceInterface::class);
        $objectBrickService->expects($this->once())->method('listObjectBricks')
            ->willReturn(new Collection(0, []));

        $response = $this->buildCollectionController($objectBrickService, [$permission])
            ->getObjectBrickCollection();

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @param string[] $permissions
     */
    private function buildCollectionController(
        ObjectBrickServiceInterface $objectBrickService,
        array $permissions
    ): CollectionController {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('{}');

        $user = $this->createMock(UserInterface::class);
        $user->method('isAllowed')->willReturnCallback(
            static fn (string $permission): bool => in_array($permission, $permissions, true)
        );
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        $voter = new HasOneOfUserPermissionVoter($securityService);
        $token = $this->createMock(TokenInterface::class);
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute, mixed $subject = null): bool => $voter->vote(
                $token,
                $subject,
                [$attribute]
            ) === VoterInterface::ACCESS_GRANTED
        );

        $container = new Container();
        $container->set('security.authorization_checker', $checker);

        $controller = new CollectionController($serializer, $objectBrickService);
        $controller->setContainer($container);

        return $controller;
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
