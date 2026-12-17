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

namespace Pimcore\Bundle\StudioBackendBundle\User\Service;

use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ParseException;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\RoleRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\PermissionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserDataObjectWorkspace;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserDocumentWorkspace;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserWorkspace;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Model\User\Role;
use Pimcore\Model\User\UserRoleInterface;
use Pimcore\Model\User\Workspace\AbstractWorkspace;
use Pimcore\Model\User\Workspace\Asset as AssetWorkspace;
use Pimcore\Model\User\Workspace\DataObject as DataObjectWorkspace;
use Pimcore\Model\User\Workspace\Document as DocumentWorkspace;
use Pimcore\Model\UserInterface;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function explode;
use function get_debug_type;
use function in_array;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class UpdateService implements UpdateServiceInterface
{
    /**
     * Workspace columns of data objects that hold a comma separated list. An empty value means "unrestricted".
     */
    private const array SPECIAL_WORKSPACE_VALUES = [
        'lEdit' => 'localized edit language',
        'lView' => 'localized view language',
        'layouts' => 'custom layout',
    ];

    public function __construct(
        private PermissionRepositoryInterface $permissionRepository,
        private RoleRepositoryInterface $roleRepository,
        private ClassDefinitionRepositoryInterface $classDefinitionRepository,
        private ServiceResolverInterface $elementServiceResolver,
        private UserPerspectiveServiceInterface $userPerspectiveService,
        private SecurityServiceInterface $securityService,
    ) {
    }

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param T $user
     *
     * @throws ForbiddenException|NotFoundException
     *
     * @return T
     */
    public function updatePermissions(
        array $permissionsToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface {
        $availablePermissions = $this->getAvailablePermissionKeys();

        // Permission definitions can disappear (e.g. when a bundle gets uninstalled) while the key stays
        // assigned to the user/role. Those orphaned keys are read from the database and sent back on the
        // next save, so rejecting them would make unrelated changes (language, perspectives, ...)
        // unsavable. They are dropped instead - keys the client made up are still reported as not found.
        $orphanedPermissions = array_diff($user->getPermissions(), $availablePermissions);

        $permissions = [];
        foreach ($permissionsToSet as $permission) {
            if (in_array($permission, $availablePermissions, true)) {
                $permissions[] = $permission;

                continue;
            }

            if (!in_array($permission, $orphanedPermissions, true)) {
                throw new NotFoundException('Permission', $permission, 'Key');
            }
        }

        $this->denyEscalationBeyondCallersOwnPermissions($permissions);

        $user->setPermissions($permissions);

        return $user;
    }

    /**
     * A non-admin may only assign roles they hold themselves (and therefore also every permission
     * of such a role). Superusers are exempt.
     *
     * @throws ForbiddenException|NotFoundException
     */
    public function updateRoles(array $rolesToSet, UserInterface $user): UserInterface
    {
        $availableRoles = $this->roleRepository->getRoles();
        $currentUser = $this->securityService->getCurrentUser();
        $callersRoleIds = array_map('intval', $currentUser->getRoles());

        foreach ($rolesToSet as $roleId) {
            // ids arrive untyped from the request body; anything but an integer cannot match a role
            if (!is_int($roleId) || !$this->findRoleById($availableRoles, $roleId) instanceof Role) {
                throw new NotFoundException(
                    'Role',
                    is_int($roleId) || is_string($roleId) ? $roleId : get_debug_type($roleId)
                );
            }

            if (!$currentUser->isAdmin() && !in_array($roleId, $callersRoleIds, true)) {
                throw new ForbiddenException(
                    sprintf('Cannot assign role %d that you do not hold yourself', $roleId)
                );
            }
        }

        $user->setRoles($rolesToSet);

        return $user;
    }

    /**
     * @return string[]
     */
    private function getAvailablePermissionKeys(): array
    {
        return array_map(static function ($permission) {
            return $permission->getKey();
        }, $this->permissionRepository->getAvailablePermissions());
    }

    /**
     * @param Role[] $roles
     */
    private function findRoleById(array $roles, int $roleId): ?Role
    {
        foreach ($roles as $role) {
            if ($role->getId() === $roleId) {
                return $role;
            }
        }

        return null;
    }

    /**
     * A caller must already hold every permission they set on a user or role themselves (directly or
     * through a role), also when the target already carries it - so an update can never leave a target
     * more privileged than the caller. Superusers are exempt.
     *
     * @param string[] $permissions
     *
     * @throws ForbiddenException
     */
    private function denyEscalationBeyondCallersOwnPermissions(array $permissions): void
    {
        $currentUser = $this->securityService->getCurrentUser();
        if ($currentUser->isAdmin()) {
            return;
        }

        foreach ($permissions as $permission) {
            if (!$currentUser->isAllowed($permission)) {
                throw new ForbiddenException(
                    sprintf('Cannot grant permission "%s" that you do not hold yourself', $permission)
                );
            }
        }
    }

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param T $user
     *
     * @throws ForbiddenException|NotFoundException
     *
     * @return T
     */
    public function updateClasses(
        array $classesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface {
        $classes = array_map(static function ($class) {
            return $class->getId();
        }, $this->classDefinitionRepository->getClassDefinitions());

        // Deleting a class definition does not remove its ID from the users/roles it was assigned to.
        // Those stale IDs are read from the database and sent back on the next save, so rejecting them
        // would make the user/role unsavable. They are dropped instead - IDs the client made up are still
        // reported as not found.
        $deletedClasses = array_diff($user->getClasses(), $classes);

        $classesToStore = [];
        foreach ($classesToSet as $class) {
            if (in_array($class, $classes, true)) {
                $classesToStore[] = $class;

                continue;
            }

            if (!in_array($class, $deletedClasses, true)) {
                throw new NotFoundException('Class', $class);
            }
        }

        $this->denyRestrictionWideningBeyondCaller(
            $classesToStore,
            static fn (UserRoleInterface $userOrRole): array => $userOrRole->getClasses(),
            'class'
        );

        $user->setClasses($classesToStore);

        return $user;
    }

    /**
     * {@inheritdoc}
     */
    public function updateDocTypes(array $docTypesToSet, UserInterface|UserRoleInterface $user): void
    {
        $this->denyRestrictionWideningBeyondCaller(
            $docTypesToSet,
            static fn (UserRoleInterface $userOrRole): array => $userOrRole->getDocTypes(),
            'document type'
        );

        $user->setDocTypes($docTypesToSet);
    }

    /**
     * {@inheritdoc}
     */
    public function updateWebsiteTranslationLanguages(
        array $languagesEditToSet,
        array $languagesViewToSet,
        UserInterface|UserRoleInterface $user
    ): void {
        $this->denyWebsiteTranslationLanguageWidening($languagesEditToSet, $languagesViewToSet);

        $user->setWebsiteTranslationLanguagesEdit($languagesEditToSet);
        $user->setWebsiteTranslationLanguagesView($languagesViewToSet);
    }

    /**
     * {@inheritdoc}
     */
    public function denyCopyBeyondCallersOwnPrivileges(UserInterface|UserRoleInterface $source): void
    {
        $currentUser = $this->securityService->getCurrentUser();
        if ($currentUser->isAdmin()) {
            return;
        }

        $this->denyEscalationBeyondCallersOwnPermissions($source->getPermissions());

        if ($source instanceof UserInterface) {
            $callersRoleIds = array_map('intval', $currentUser->getRoles());
            foreach ($source->getRoles() as $roleId) {
                if (!in_array((int)$roleId, $callersRoleIds, true)) {
                    throw new ForbiddenException(
                        sprintf('Cannot assign role %d that you do not hold yourself', (int)$roleId)
                    );
                }
            }
        }

        // the copy keeps the source's roles, so its restrictions are the merged ones, like the caller's
        $getClasses = static fn (UserRoleInterface $userOrRole): array => $userOrRole->getClasses();
        $getDocTypes = static fn (UserRoleInterface $userOrRole): array => $userOrRole->getDocTypes();
        $getLanguagesEdit = static fn (UserRoleInterface $userOrRole): array
            => $userOrRole->getWebsiteTranslationLanguagesEdit();
        $getLanguagesView = static fn (UserRoleInterface $userOrRole): array
            => $userOrRole->getWebsiteTranslationLanguagesView();

        $this->denyRestrictionWideningBeyondCaller($this->getMergedValues($source, $getClasses), $getClasses, 'class');
        $this->denyRestrictionWideningBeyondCaller(
            $this->getMergedValues($source, $getDocTypes),
            $getDocTypes,
            'document type'
        );
        $this->denyWebsiteTranslationLanguageWidening(
            $this->getMergedValues($source, $getLanguagesEdit),
            $this->getMergedValues($source, $getLanguagesView)
        );

        $this->denyExistingWorkspacesBeyondCaller(ElementTypes::TYPE_ASSET, $source->getWorkspacesAsset());
        $this->denyExistingWorkspacesBeyondCaller(ElementTypes::TYPE_DOCUMENT, $source->getWorkspacesDocument());
        $this->denyExistingWorkspacesBeyondCaller(ElementTypes::TYPE_OBJECT, $source->getWorkspacesObject());
    }

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param UserWorkspace[] $assetWorkspacesToSet
     * @param T $user
     *
     * @throws ForbiddenException|ParseException
     *
     * @return T
     */
    public function updateAssetWorkspaces(
        array $assetWorkspacesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface {
        $this->checkForDuplicateWorkspaces($assetWorkspacesToSet);

        $resolved = $this->resolveWorkspaceElements(ElementTypes::TYPE_ASSET, $assetWorkspacesToSet);

        $workspaces = [];
        foreach ($resolved as [$workspace, $element]) {
            $workspaces[] = $this->setWorkspaceValues($workspace, $element, new AssetWorkspace(), $user->getId());
        }

        /** @var AssetWorkspace[] $workspaces */
        $user->setWorkspacesAsset($workspaces);

        return $user;
    }

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param UserDataObjectWorkspace[] $objectWorkspacesToSet
     * @param T $user
     *
     * @throws ForbiddenException|ParseException
     *
     * @return T
     */
    public function updateDataObjectWorkspaces(
        array $objectWorkspacesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface {
        $this->checkForDuplicateWorkspaces($objectWorkspacesToSet);

        $resolved = $this->resolveWorkspaceElements(ElementTypes::TYPE_OBJECT, $objectWorkspacesToSet);

        $workspaces = [];
        foreach ($resolved as [$workspace, $element]) {
            $hydrated = $this->setWorkspaceValues(
                $workspace,
                $element,
                new DataObjectWorkspace(),
                $user->getId()
            );

            $workspaces[] = $this->setDataObjectWorkspaceValues($workspace, $hydrated);
        }

        /** @var DataObjectWorkspace[] $workspaces */
        $user->setWorkspacesObject($workspaces);

        return $user;
    }

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param UserDocumentWorkspace[] $documentWorkspacesToSet
     * @param T $user
     *
     * @throws ForbiddenException|ParseException
     *
     * @return T
     */
    public function updateDocumentWorkspaces(
        array $documentWorkspacesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface {
        $this->checkForDuplicateWorkspaces($documentWorkspacesToSet);

        $resolved = $this->resolveWorkspaceElements(ElementTypes::TYPE_DOCUMENT, $documentWorkspacesToSet);

        $workspaces = [];
        foreach ($resolved as [$workspace, $element]) {
            $hydrated = $this->setWorkspaceValues(
                $workspace,
                $element,
                new DocumentWorkspace(),
                $user->getId()
            );

            $workspaces[] = $this->setDocumentWorkspaceValues($workspace, $hydrated);
        }

        /** @var DocumentWorkspace[] $workspaces */
        $user->setWorkspacesDocument($workspaces);

        return $user;
    }

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param T $user
     *
     * @return T
     */
    public function updatePerspectives(
        array $perspectivesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface {
        $this->userPerspectiveService->updatePerspectives($perspectivesToSet, $user);

        return $user;
    }

    /**
     * @param UserWorkspace[] $assetWorkspacesToSet
     *
     * @throws ParseException
     */
    private function checkForDuplicateWorkspaces(array $assetWorkspacesToSet): void
    {
        $paths = array_map(static function ($workspace) {
            return $workspace->getCpath();
        }, $assetWorkspacesToSet);

        if (array_unique($paths) !== $paths) {
            throw new ParseException(
                "Duplicate workspaces are not allowed. User can't have the same workspace multiple times."
            );
        }
    }

    /**
     * Resolves the element of every submitted workspace. For a non-admin caller, every right a workspace grants
     * must be held by the caller on that element - checked for the full submitted set and before anything is
     * set on the target, so an update can never leave a target more privileged than the caller.
     *
     * @template W of UserWorkspace
     *
     * @param W[] $workspacesToSet
     *
     * @throws ForbiddenException
     *
     * @return array<int, array{W, ElementInterface}>
     */
    private function resolveWorkspaceElements(string $elementType, array $workspacesToSet): array
    {
        $resolved = [];
        foreach ($workspacesToSet as $workspace) {
            $element = $this->elementServiceResolver->getElementByPath($elementType, $workspace->getCpath());
            if ($element instanceof ElementInterface) {
                $resolved[] = [$workspace, $element];
            }
        }

        $currentUser = $this->securityService->getCurrentUser();
        if ($currentUser->isAdmin()) {
            return $resolved;
        }

        foreach ($resolved as [$workspace, $element]) {
            $this->denyWorkspaceRightsBeyondCaller(
                $currentUser,
                $element,
                $this->getRequestedWorkspaceRights($workspace)
            );

            if ($workspace instanceof UserDataObjectWorkspace) {
                $this->denySpecialWorkspaceValuesBeyondCaller($currentUser, $element, [
                    'lEdit' => $workspace->getLocalizedEdit() ?? [],
                    'lView' => $workspace->getLocalizedView() ?? [],
                    'layouts' => $workspace->getLayouts() ?? [],
                ]);
            }
        }

        return $resolved;
    }

    /**
     * @param AbstractWorkspace[] $workspaces
     *
     * @throws ForbiddenException
     */
    private function denyExistingWorkspacesBeyondCaller(string $elementType, array $workspaces): void
    {
        $currentUser = $this->securityService->getCurrentUser();

        foreach ($workspaces as $workspace) {
            $element = $this->elementServiceResolver->getElementById($elementType, $workspace->getCid());
            if (!$element instanceof ElementInterface) {
                continue;
            }

            $rights = [
                ElementPermissions::LIST_PERMISSION => $workspace->getList(),
                ElementPermissions::VIEW_PERMISSION => $workspace->getView(),
                ElementPermissions::PUBLISH_PERMISSION => $workspace->getPublish(),
                ElementPermissions::DELETE_PERMISSION => $workspace->getDelete(),
                ElementPermissions::RENAME_PERMISSION => $workspace->getRename(),
                ElementPermissions::CREATE_PERMISSION => $workspace->getCreate(),
                ElementPermissions::SETTINGS_PERMISSION => $workspace->getSettings(),
                ElementPermissions::VERSIONS_PERMISSION => $workspace->getVersions(),
                ElementPermissions::PROPERTIES_PERMISSION => $workspace->getProperties(),
            ];
            if ($workspace instanceof DocumentWorkspace || $workspace instanceof DataObjectWorkspace) {
                $rights[ElementPermissions::SAVE_PERMISSION] = $workspace->getSave();
                $rights[ElementPermissions::UNPUBLISH_PERMISSION] = $workspace->getUnpublish();
            }

            $this->denyWorkspaceRightsBeyondCaller($currentUser, $element, $this->getGrantedRights($rights));

            if ($workspace instanceof DataObjectWorkspace) {
                $this->denySpecialWorkspaceValuesBeyondCaller($currentUser, $element, [
                    'lEdit' => $this->splitSpecialValues($workspace->getLEdit()),
                    'lView' => $this->splitSpecialValues($workspace->getLView()),
                    'layouts' => $this->splitSpecialValues($workspace->getLayouts()),
                ]);
            }
        }
    }

    /**
     * @return string[]
     */
    private function getRequestedWorkspaceRights(UserWorkspace $workspace): array
    {
        $rights = [
            ElementPermissions::LIST_PERMISSION => $workspace->hasList(),
            ElementPermissions::VIEW_PERMISSION => $workspace->hasView(),
            ElementPermissions::PUBLISH_PERMISSION => $workspace->hasPublish(),
            ElementPermissions::DELETE_PERMISSION => $workspace->hasDelete(),
            ElementPermissions::RENAME_PERMISSION => $workspace->hasRename(),
            ElementPermissions::CREATE_PERMISSION => $workspace->hasCreate(),
            ElementPermissions::SETTINGS_PERMISSION => $workspace->hasSettings(),
            ElementPermissions::VERSIONS_PERMISSION => $workspace->hasVersions(),
            ElementPermissions::PROPERTIES_PERMISSION => $workspace->hasProperties(),
        ];

        if ($workspace instanceof UserDocumentWorkspace || $workspace instanceof UserDataObjectWorkspace) {
            $rights[ElementPermissions::SAVE_PERMISSION] = $workspace->isSave();
            $rights[ElementPermissions::UNPUBLISH_PERMISSION] = $workspace->isUnpublish();
        }

        return $this->getGrantedRights($rights);
    }

    /**
     * @param array<string, bool> $rights
     *
     * @return string[]
     */
    private function getGrantedRights(array $rights): array
    {
        return array_keys(array_filter($rights, static fn (bool $granted): bool => $granted));
    }

    /**
     * @param string[] $rights
     *
     * @throws ForbiddenException
     */
    private function denyWorkspaceRightsBeyondCaller(
        UserInterface $currentUser,
        ElementInterface $element,
        array $rights
    ): void {
        foreach ($rights as $right) {
            try {
                $this->securityService->hasElementPermission($element, $currentUser, $right);
            } catch (ForbiddenException) {
                throw new ForbiddenException(
                    sprintf(
                        'Cannot grant workspace right "%s" on "%s" that you do not hold yourself',
                        $right,
                        $element->getRealFullPath()
                    )
                );
            }
        }
    }

    /**
     * Localized view/edit languages and custom layouts of a data object workspace. An empty list means
     * "unrestricted", so it is only accepted if the caller is unrestricted on that element as well.
     *
     * @param array<string, string[]> $valuesByType
     *
     * @throws ForbiddenException
     */
    private function denySpecialWorkspaceValuesBeyondCaller(
        UserInterface $currentUser,
        ElementInterface $element,
        array $valuesByType
    ): void {
        if (!$element instanceof AbstractObject) {
            return;
        }

        /** @var User $caller the DAO of the data object expects the model */
        $caller = $currentUser;

        foreach (self::SPECIAL_WORKSPACE_VALUES as $type => $label) {
            $permissions = $element->getPermissions($type, $caller);

            $this->denyValuesOutsideOf(
                $valuesByType[$type] ?? [],
                $this->splitSpecialValues($permissions[$type] ?? null),
                $label
            );
        }
    }

    /**
     * @return string[]
     */
    private function splitSpecialValues(mixed $value): array
    {
        return is_string($value) && $value !== '' ? explode(',', $value) : [];
    }

    /**
     * An empty list means "unrestricted". A non-admin caller who is restricted in this dimension themselves
     * (directly or through a role) may only set a non-empty subset of their own allowed values.
     *
     * @param callable(UserRoleInterface): array $getValues
     *
     * @throws ForbiddenException
     */
    private function denyRestrictionWideningBeyondCaller(array $valuesToSet, callable $getValues, string $label): void
    {
        $currentUser = $this->securityService->getCurrentUser();
        if ($currentUser->isAdmin()) {
            return;
        }

        $this->denyValuesOutsideOf($valuesToSet, $this->getMergedValues($currentUser, $getValues), $label);
    }

    /**
     * @param string[] $callersValues an empty list means the caller is unrestricted
     *
     * @throws ForbiddenException
     */
    private function denyValuesOutsideOf(array $valuesToSet, array $callersValues, string $label): void
    {
        if ($callersValues === []) {
            return;
        }

        if ($valuesToSet === []) {
            throw new ForbiddenException(
                sprintf('Cannot remove the %s restriction that applies to you yourself', $label)
            );
        }

        foreach ($valuesToSet as $value) {
            $this->denyValueOutsideOf($value, $callersValues, $label);
        }
    }

    /**
     * @param string[] $callersValues
     *
     * @throws ForbiddenException
     */
    private function denyValueOutsideOf(mixed $value, array $callersValues, string $label): void
    {
        if ((is_string($value) || is_int($value)) && in_array((string)$value, $callersValues, true)) {
            return;
        }

        throw new ForbiddenException(
            sprintf(
                'Cannot grant %s "%s" that you do not hold yourself',
                $label,
                is_string($value) || is_int($value) ? $value : get_debug_type($value)
            )
        );
    }

    /**
     * Mirrors the core semantics (User::getAllowedLanguagesFor*WebsiteTranslations()): viewing is unrestricted
     * if no view languages are set; editing is unrestricted only if neither edit nor view languages are set and
     * limited to the edit languages otherwise.
     *
     * @throws ForbiddenException
     */
    private function denyWebsiteTranslationLanguageWidening(array $languagesEditToSet, array $languagesViewToSet): void
    {
        $currentUser = $this->securityService->getCurrentUser();
        if ($currentUser->isAdmin()) {
            return;
        }

        $callersEdit = $this->getMergedValues(
            $currentUser,
            static fn (UserRoleInterface $userOrRole): array => $userOrRole->getWebsiteTranslationLanguagesEdit()
        );
        $callersView = $this->getMergedValues(
            $currentUser,
            static fn (UserRoleInterface $userOrRole): array => $userOrRole->getWebsiteTranslationLanguagesView()
        );

        $this->denyValuesOutsideOf($languagesViewToSet, $callersView, 'website translation view language');

        if ($callersEdit === [] && $callersView === []) {
            return;
        }

        if ($languagesEditToSet === [] && $languagesViewToSet === []) {
            throw new ForbiddenException(
                'Cannot remove the website translation edit language restriction that applies to you yourself'
            );
        }

        foreach ($languagesEditToSet as $language) {
            $this->denyValueOutsideOf($language, $callersEdit, 'website translation edit language');
        }
    }

    /**
     * Values of a user merged with those of all its roles, like core does for its restrictions.
     *
     * @param callable(UserRoleInterface): array $getValues
     *
     * @return string[]
     */
    private function getMergedValues(UserInterface|UserRoleInterface $userOrRole, callable $getValues): array
    {
        $values = $getValues($userOrRole);

        $roleIds = $userOrRole instanceof UserInterface ? array_map('intval', $userOrRole->getRoles()) : [];
        if ($roleIds !== []) {
            foreach ($this->roleRepository->getRoles() as $role) {
                if (in_array($role->getId(), $roleIds, true)) {
                    $values = array_merge($values, $getValues($role));
                }
            }
        }

        return array_values(array_unique(array_map('strval', $values)));
    }

    private function setWorkspaceValues(
        UserWorkspace $params,
        ElementInterface $element,
        AssetWorkspace|DataObjectWorkspace|DocumentWorkspace $workspace,
        int $userId
    ): AssetWorkspace|DataObjectWorkspace|DocumentWorkspace {
        $workspace->setUserId($userId);
        $workspace->setCpath($element->getRealFullPath());
        $workspace->setCid($element->getId());
        $workspace->setList($params->hasList());
        $workspace->setView($params->hasView());
        $workspace->setPublish($params->hasPublish());
        $workspace->setDelete($params->hasDelete());
        $workspace->setRename($params->hasRename());
        $workspace->setCreate($params->hasCreate());
        $workspace->setSettings($params->hasSettings());
        $workspace->setVersions($params->hasVersions());
        $workspace->setProperties($params->hasProperties());

        return $workspace;
    }

    private function setDataObjectWorkspaceValues(
        UserDataObjectWorkspace $params,
        DataObjectWorkspace $workspace
    ): DataObjectWorkspace {
        $hydrated = $this->setSpecialWorkspaceValues($params, $workspace);
        $hydrated->setLEdit($this->transformLocalizedValues($params->getLocalizedEdit()));
        $hydrated->setLView($this->transformLocalizedValues($params->getLocalizedView()));
        $hydrated->setLayouts($this->transformLocalizedValues($params->getLayouts()));

        return $hydrated;
    }

    private function setDocumentWorkspaceValues(
        UserDocumentWorkspace $params,
        DocumentWorkspace $workspace
    ): DocumentWorkspace {

        return $this->setSpecialWorkspaceValues($params, $workspace);
    }

    private function setSpecialWorkspaceValues(
        UserDocumentWorkspace|UserDataObjectWorkspace $params,
        DataObjectWorkspace|DocumentWorkspace $workspace
    ): DataObjectWorkspace|DocumentWorkspace {
        $workspace->setUnpublish($params->isUnpublish());
        $workspace->setSave($params->isSave());

        return $workspace;
    }

    private function transformLocalizedValues(?array $workspaceValue): ?string
    {
        return empty($workspaceValue) ? null : implode(',', $workspaceValue);
    }
}
