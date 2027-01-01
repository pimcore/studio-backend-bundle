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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Db\DbResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\StoreCollectionController;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\StoreServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Voter\HasOneOfUserPermissionVoter;
use Pimcore\Bundle\StudioBackendBundle\Security\Voter\UserPermissionVoter;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Model\User;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * The store list is offered where a user picks a store: the class editor (classes), the store editor
 * (classificationstore) and the grid (objects). A user holding none of them gets no list.
 *
 * @internal
 */
final class StoreCollectionControllerTest extends Unit
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function grantedPermissionProvider(): iterable
    {
        yield 'classes' => [UserPermissions::CLASS_DEFINITION->value];
        yield 'classificationstore' => [UserPermissions::CLASSIFICATION_STORE->value];
        yield 'objects' => [UserPermissions::DATA_OBJECTS->value];
    }

    /**
     * @dataProvider grantedPermissionProvider
     */
    public function testTheListIsServedWithOneOfTheThreePermissions(string $permission): void
    {
        $this->assertSame('2', $this->call([$permission], false)->headers->get('X-Pimcore-Total-Items'));
    }

    public function testTheListIsServedToAnAdmin(): void
    {
        $this->assertSame('2', $this->call([], true)->headers->get('X-Pimcore-Total-Items'));
    }

    public function testTheListIsRefusedWithAnyOtherPermission(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->call([UserPermissions::DOCUMENTS->value, UserPermissions::ASSETS->value], false);
    }

    /**
     * @param array<int, string> $permissions
     */
    private function call(array $permissions, bool $isAdmin): JsonResponse
    {
        $user = (new User())->setAdmin($isAdmin)->setPermissions($permissions);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => $user]);
        $definedPermissionKeys = [
            UserPermissions::CLASS_DEFINITION->value,
            UserPermissions::CLASSIFICATION_STORE->value,
            UserPermissions::DATA_OBJECTS->value,
            UserPermissions::DOCUMENTS->value,
            UserPermissions::ASSETS->value,
        ];

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new NullToken());
        $authorizationChecker = new AuthorizationChecker(
            $tokenStorage,
            new AccessDecisionManager([
                new UserPermissionVoter(
                    $this->makeEmpty(CacheResolverInterface::class, ['load' => $definedPermissionKeys]),
                    $this->makeEmpty(DbResolverInterface::class),
                    $securityService
                ),
                new HasOneOfUserPermissionVoter($securityService),
            ])
        );

        $controller = new StoreCollectionController(
            $this->makeEmpty(SerializerInterface::class, ['serialize' => '{"items":[]}']),
            $this->makeEmpty(StoreServiceInterface::class, ['listStores' => new Collection(2, [])])
        );
        $container = new Container();
        $container->set('security.authorization_checker', $authorizationChecker);
        $controller->setContainer($container);

        return $controller->getStoreCollection();
    }
}
