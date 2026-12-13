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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\User\Service;

use Codeception\Stub\Expected;
use Codeception\Stub\StubMarshaler;
use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\RoleRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Hydrator\UserTreeNodeHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\PermissionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UpdateService;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserCloneService;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserPerspectiveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\WorkspaceCloneServiceInterface;
use Pimcore\Model\User;
use Pimcore\Model\User\Permission\Definition;
use Pimcore\Model\User\Role;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Only refusals are covered here: they happen before anything is saved.
 *
 * @internal
 */
final class UserCloneServiceTest extends Unit
{
    private const int SOURCE_ID = 42;

    private const int ROLE_ID = 7;

    public function testSourceWhichIsNotAPersonIsNotFound(): void
    {
        // The lookup that answers for persons only has to be the one asked
        $service = $this->createService(Expected::once(static function (): never {
            throw new NotFoundException('User', self::SOURCE_ID);
        }));

        $this->expectException(NotFoundException::class);
        $service->cloneUser(self::SOURCE_ID, 'copy');
    }

    public function testNonAdminCannotCopyPermissionTheyDoNotHold(): void
    {
        $source = $this->createSource(permissions: ['documents']);
        $service = $this->createService(static fn (): User => $source);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Cannot grant permission "documents" that you do not hold yourself');
        $service->cloneUser(self::SOURCE_ID, 'copy');
    }

    public function testNonAdminCannotCopyRoleTheyDoNotHold(): void
    {
        $source = $this->createSource(roles: [self::ROLE_ID]);
        $service = $this->createService(static fn (): User => $source);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Cannot assign role 7 that you do not hold yourself');
        $service->cloneUser(self::SOURCE_ID, 'copy');
    }

    private function createSource(array $permissions = [], array $roles = []): User
    {
        $source = new User();
        $source->setParentId(0);
        $source->setName('source');
        $source->setPermissions($permissions);
        $source->setRoles($roles);

        return $source;
    }

    private function createService(callable|StubMarshaler $findSource): UserCloneService
    {
        $currentUser = $this->makeEmpty(UserInterface::class, [
            'isAdmin' => false,
            'isAllowed' => static fn (string $permission): bool => $permission === 'assets',
            'getRoles' => [],
        ]);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $currentUser,
        ]);

        $role = new Role();
        $role->setId(self::ROLE_ID);

        $updateService = new UpdateService(
            $this->makeEmpty(PermissionRepositoryInterface::class, [
                'getAvailablePermissions' => [$this->createPermission('documents')],
            ]),
            $this->makeEmpty(RoleRepositoryInterface::class, ['getRoles' => [$role]]),
            $this->makeEmpty(ClassDefinitionRepositoryInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(UserPerspectiveServiceInterface::class),
            $securityService
        );

        return new UserCloneService(
            $this->makeEmpty(WorkspaceCloneServiceInterface::class),
            $this->makeEmpty(UserTreeNodeHydratorInterface::class),
            $this->makeEmpty(EventDispatcherInterface::class),
            $securityService,
            $this->makeEmpty(UserRepositoryInterface::class, [
                'getPersonById' => $findSource,
                'getUserById' => Expected::never(),
            ]),
            $updateService
        );
    }

    private function createPermission(string $key): Definition
    {
        $definition = new Definition();
        $definition->setKey($key);

        return $definition;
    }
}
