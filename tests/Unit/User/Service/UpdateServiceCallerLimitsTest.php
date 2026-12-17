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

use Codeception\Test\Unit;
use LogicException;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Role\Hydrator\RoleHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Role\Hydrator\RoleTreeNodeHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Role\MappedParameter\UpdateRoleParameter;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\FolderRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\RoleRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Role\Service\RoleCloneService;
use Pimcore\Bundle\StudioBackendBundle\Role\Service\RoleService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\PermissionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserDocumentWorkspace;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserWorkspace;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UpdateService;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UpdateServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserPerspectiveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\WorkspaceCloneServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\User;
use Pimcore\Model\User\Role;
use Pimcore\Model\User\Workspace\Asset as AssetWorkspace;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function in_array;

/**
 * @internal
 */
final class UpdateServiceCallerLimitsTest extends Unit
{
    // --- workspace rights -------------------------------------------------------------------------------------

    public function testDocumentWorkspaceSaveAndUnpublishRightsAreChecked(): void
    {
        foreach (['save', 'unpublish'] as $missing) {
            $user = $this->createUser();
            $service = $this->createService($this->createCaller(), elementRights: [1 => ['list', 'view']]);

            try {
                $service->updateDocumentWorkspaces(
                    [$this->createDocumentWorkspace(1, save: $missing === 'save', unpublish: $missing === 'unpublish')],
                    $user
                );
                $this->fail('Expected ForbiddenException for ' . $missing);
            } catch (ForbiddenException) {
                $this->assertSame([], $user->getWorkspacesDocument());
            }
        }
    }

    public function testNothingIsStoredWhenOneOfSeveralWorkspacesIsRefused(): void
    {
        $user = $this->createUser();
        $existing = new AssetWorkspace();
        $existing->setCid(3);
        $user->setWorkspacesAsset([$existing]);
        $service = $this->createService($this->createCaller(), elementRights: [1 => ['list'], 2 => []]);

        try {
            $service->updateAssetWorkspaces(
                [$this->createWorkspace(1, ['list']), $this->createWorkspace(2, ['list'])],
                $user
            );
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame([$existing], $user->getWorkspacesAsset());
        }
    }

    // --- restrictions -----------------------------------------------------------------------------------------

    public function testNonAdminCannotWidenOrLiftTheirOwnClassRestriction(): void
    {
        $service = $this->createService($this->createCaller(['getClasses' => ['1']]));

        foreach ([['2'], ['1', '2'], []] as $classes) {
            try {
                $service->updateClasses($classes, $this->createUser());
                $this->fail('Expected ForbiddenException for ' . json_encode($classes));
            } catch (ForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }

        $user = $this->createUser();
        $service->updateClasses(['1'], $user);
        $this->assertSame(['1'], $user->getClasses());
    }

    public function testClassRestrictionOfTheCallersRoleApplies(): void
    {
        $role = $this->createRole(5);
        $role->setClasses(['1']);
        $service = $this->createService($this->createCaller(['getRoles' => [5]]), roles: [$role]);

        $this->expectException(ForbiddenException::class);
        $service->updateClasses([], $this->createUser());
    }

    public function testUnrestrictedCallerAndAdminCanSetAnyClassRestriction(): void
    {
        foreach ([$this->createCaller(), $this->createCaller(['isAdmin' => true, 'getClasses' => ['1']])] as $caller) {
            $user = $this->createUser();
            $service = $this->createService($caller);

            $service->updateClasses(['2'], $user);
            $service->updateClasses([], $user);

            $this->assertSame([], $user->getClasses());
        }
    }

    public function testNonAdminCannotWidenOrLiftTheirOwnDocumentTypeRestriction(): void
    {
        $service = $this->createService($this->createCaller(['getDocTypes' => ['page']]));

        foreach ([['snippet'], []] as $docTypes) {
            try {
                $service->updateDocTypes($docTypes, $this->createUser());
                $this->fail('Expected ForbiddenException for ' . json_encode($docTypes));
            } catch (ForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }

        $user = $this->createUser();
        $service->updateDocTypes(['page'], $user);
        $this->assertSame(['page'], $user->getDocTypes());
    }

    public function testNonAdminCannotWidenWebsiteTranslationViewLanguages(): void
    {
        $service = $this->createService($this->createCaller(['getWebsiteTranslationLanguagesView' => ['en']]));

        foreach ([[], ['de']] as $view) {
            try {
                $service->updateWebsiteTranslationLanguages([], $view, $this->createUser());
                $this->fail('Expected ForbiddenException for ' . json_encode($view));
            } catch (ForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }

        // with view languages only, the caller cannot edit any language (core semantics), so edit stays empty
        $user = $this->createUser();
        $service->updateWebsiteTranslationLanguages([], ['en'], $user);
        $this->assertSame(['en'], $user->getWebsiteTranslationLanguagesView());
    }

    public function testNonAdminCannotWidenWebsiteTranslationEditLanguages(): void
    {
        $service = $this->createService($this->createCaller(['getWebsiteTranslationLanguagesEdit' => ['en']]));

        foreach ([[[], []], [['de'], []]] as [$edit, $view]) {
            try {
                $service->updateWebsiteTranslationLanguages($edit, $view, $this->createUser());
                $this->fail('Expected ForbiddenException for ' . json_encode($edit));
            } catch (ForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }

        $user = $this->createUser();
        $service->updateWebsiteTranslationLanguages(['en'], [], $user);
        $this->assertSame(['en'], $user->getWebsiteTranslationLanguagesEdit());
    }

    public function testUnrestrictedCallerCanSetAnyWebsiteTranslationLanguages(): void
    {
        $user = $this->createUser();
        $this->createService($this->createCaller())->updateWebsiteTranslationLanguages(['de'], ['fr'], $user);

        $this->assertSame(['de'], $user->getWebsiteTranslationLanguagesEdit());
        $this->assertSame(['fr'], $user->getWebsiteTranslationLanguagesView());
    }

    // --- copies -----------------------------------------------------------------------------------------------

    public function testCopyOfUserWithPermissionCallerLacksIsRefused(): void
    {
        $source = $this->createUser();
        $source->setPermissions(['assets', 'system_settings']);
        $service = $this->createService(
            $this->createCaller(['isAllowed' => static fn (string $key): bool => $key === 'assets'])
        );

        $this->expectException(ForbiddenException::class);
        $service->denyCopyBeyondCallersOwnPrivileges($source);
    }

    public function testCopyOfUserWithRoleCallerDoesNotHoldIsRefused(): void
    {
        $source = $this->createUser();
        $source->setRoles([9]);
        $service = $this->createService($this->createCaller(['getRoles' => [1]]));

        $this->expectException(ForbiddenException::class);
        $service->denyCopyBeyondCallersOwnPrivileges($source);
    }

    public function testCopyOfSourceWithWorkspaceRightCallerLacksIsRefused(): void
    {
        $workspace = new AssetWorkspace();
        $workspace->setCid(1);
        $workspace->setList(true);
        $workspace->setView(true);
        $source = $this->createUser();
        $source->setWorkspacesAsset([$workspace]);
        $service = $this->createService($this->createCaller(), elementRights: [1 => ['list']]);

        $this->expectException(ForbiddenException::class);
        $service->denyCopyBeyondCallersOwnPrivileges($source);
    }

    public function testCopyOfSourceWithClassRestrictionOutsideCallersIsRefused(): void
    {
        $source = $this->createUser();
        $source->setClasses(['2']);
        $service = $this->createService($this->createCaller(['getClasses' => ['1']]));

        $this->expectException(ForbiddenException::class);
        $service->denyCopyBeyondCallersOwnPrivileges($source);
    }

    public function testCopyOfRoleWithPermissionCallerLacksIsRefused(): void
    {
        $source = $this->createRole(4);
        $source->setPermissions(['system_settings']);
        $service = $this->createService($this->createCaller(['isAllowed' => false]));

        $this->expectException(ForbiddenException::class);
        $service->denyCopyBeyondCallersOwnPrivileges($source);
    }

    public function testCopyWithinCallersPrivilegesIsAllowed(): void
    {
        $workspace = new AssetWorkspace();
        $workspace->setCid(1);
        $workspace->setList(true);
        $source = $this->createUser();
        $source->setPermissions(['assets']);
        $source->setRoles([1]);
        $source->setWorkspacesAsset([$workspace]);
        $service = $this->createService(
            $this->createCaller(['getRoles' => [1]]),
            elementRights: [1 => ['list', 'view']]
        );

        $service->denyCopyBeyondCallersOwnPrivileges($source);

        $this->addToAssertionCount(1);
    }

    public function testAdminCanCopyAnything(): void
    {
        $source = $this->createUser();
        $source->setPermissions(['system_settings']);
        $source->setRoles([9]);
        $service = $this->createService($this->createCaller(['isAdmin' => true, 'isAllowed' => false]));

        $service->denyCopyBeyondCallersOwnPrivileges($source);

        $this->addToAssertionCount(1);
    }

    // --- wiring -----------------------------------------------------------------------------------------------

    public function testRoleCloneStopsBeforeCreatingAnythingWhenTheCopyIsRefused(): void
    {
        $source = $this->createRole(4);
        $updateService = $this->makeEmpty(UpdateServiceInterface::class, [
            'denyCopyBeyondCallersOwnPrivileges' => static function (): void {
                throw new ForbiddenException('refused');
            },
        ]);
        $workspaceCloneService = $this->makeEmpty(WorkspaceCloneServiceInterface::class, [
            'cloneAssetWorkspace' => static function (): void {
                throw new LogicException('nothing may be cloned');
            },
        ]);
        $service = new RoleCloneService(
            $this->makeEmpty(RoleRepositoryInterface::class, ['getRoleById' => $source]),
            $this->makeEmpty(EventDispatcherInterface::class),
            $workspaceCloneService,
            $this->makeEmpty(RoleTreeNodeHydratorInterface::class),
            $updateService
        );

        $this->expectException(ForbiddenException::class);
        $service->cloneRole(4, 'copy');
    }

    public function testRoleUpdateStoresNothingWhenARestrictionIsRefused(): void
    {
        $role = $this->createRole(4);
        $stored = false;
        $roleService = new RoleService(
            $this->makeEmpty(RoleRepositoryInterface::class, [
                'getRoleById' => $role,
                'updateRole' => static function () use (&$stored): void {
                    $stored = true;
                },
            ]),
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(RoleTreeNodeHydratorInterface::class),
            $this->makeEmpty(RoleHydratorInterface::class),
            $this->makeEmpty(FolderRepositoryInterface::class),
            $this->createService($this->createCaller(['getDocTypes' => ['page']]))
        );

        try {
            $roleService->updateRoleById(4, $this->createUpdateRoleParameter([]));
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($stored);
        }
    }

    // --- helpers ----------------------------------------------------------------------------------------------

    private function createUpdateRoleParameter(array $docTypes): UpdateRoleParameter
    {
        return new UpdateRoleParameter(
            classes: [],
            parentId: 0,
            permissions: [],
            docTypes: $docTypes,
            websiteTranslationLanguagesEdit: [],
            websiteTranslationLanguagesView: [],
            assetWorkspaces: [],
            dataObjectWorkspaces: [],
            documentWorkspaces: [],
            perspectives: [],
        );
    }

    /**
     * @param array<int, string[]> $elementRights rights the caller holds per element id
     * @param Role[] $roles
     */
    private function createService(
        UserInterface $caller,
        array $elementRights = [],
        array $roles = []
    ): UpdateService {
        $elements = [];
        foreach ($elementRights as $id => $rights) {
            $elements[$id] = $this->makeEmpty(Asset::class, [
                'getId' => $id,
                'getRealFullPath' => '/element-' . $id,
            ]);
        }

        $classDefinitions = array_map(static function (string $id): ClassDefinition {
            $classDefinition = new ClassDefinition();
            $classDefinition->setId($id);

            return $classDefinition;
        }, ['1', '2', '3']);

        return new UpdateService(
            $this->makeEmpty(PermissionRepositoryInterface::class),
            $this->makeEmpty(RoleRepositoryInterface::class, ['getRoles' => $roles]),
            $this->makeEmpty(ClassDefinitionRepositoryInterface::class, ['getClassDefinitions' => $classDefinitions]),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementByPath' => static fn (string $type, string $path) => $elements[(int)substr($path, 1)] ?? null,
                'getElementById' => static fn (string $type, int|string $id) => $elements[(int)$id] ?? null,
            ]),
            $this->makeEmpty(UserPerspectiveServiceInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $caller,
                'hasElementPermission' => static function (Asset $element, UserInterface $user, string $right) use ($elementRights): void {
                    if (!in_array($right, $elementRights[$element->getId()] ?? [], true)) {
                        throw new ForbiddenException('missing right');
                    }
                },
            ]),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createCaller(array $overrides = []): UserInterface
    {
        return $this->makeEmpty(UserInterface::class, array_merge([
            'isAdmin' => false,
            'isAllowed' => true,
            'getRoles' => [],
            'getClasses' => [],
            'getDocTypes' => [],
            'getWebsiteTranslationLanguagesEdit' => [],
            'getWebsiteTranslationLanguagesView' => [],
        ], $overrides));
    }

    /**
     * @param string[] $rights
     */
    private function createWorkspace(int $cid, array $rights): UserWorkspace
    {
        return new UserWorkspace(
            cid: $cid,
            cpath: '/' . $cid,
            list: in_array('list', $rights, true),
            view: in_array('view', $rights, true),
            publish: in_array('publish', $rights, true),
            delete: in_array('delete', $rights, true),
            rename: in_array('rename', $rights, true),
            create: in_array('create', $rights, true),
            settings: in_array('settings', $rights, true),
            versions: in_array('versions', $rights, true),
            properties: in_array('properties', $rights, true),
        );
    }

    private function createDocumentWorkspace(int $cid, bool $save, bool $unpublish): UserDocumentWorkspace
    {
        return new UserDocumentWorkspace(
            save: $save,
            unpublish: $unpublish,
            cid: $cid,
            cpath: '/' . $cid,
            list: true,
            view: true,
            publish: false,
            delete: false,
            rename: false,
            create: false,
            settings: false,
            versions: false,
            properties: false,
        );
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setName('target');
        $user->setId(7);

        return $user;
    }

    private function createRole(int $id): Role
    {
        $role = new Role();
        $role->setName('role-' . $id);
        $role->setId($id);

        return $role;
    }
}
