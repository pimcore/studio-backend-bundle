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

namespace Pimcore\Bundle\StudioBackendBundle\Security\Service;

use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\User\Role\RoleResolverInterface;
use Pimcore\Model\User\Workspace\DataObject as DataObjectWorkspace;
use Pimcore\Model\UserInterface;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_merge;
use function array_values;
use function explode;
use function trim;

/**
 * Computes the localized field languages a user may view across all of its data object workspaces
 * (user and roles). Search input (PQL, sort keys, locale filters) is validated against this list.
 *
 * @internal
 */
final readonly class LocalizedFieldViewPermissionService implements LocalizedFieldViewPermissionServiceInterface
{
    private const DEFAULT_LANGUAGE_PERMISSION = 'default';

    public function __construct(
        private RoleResolverInterface $roleResolver,
        private ToolResolverInterface $toolResolver,
    ) {
    }

    public function getAllowedLanguages(UserInterface $user): ?array
    {
        if ($user->isAdmin()) {
            return null;
        }

        $allowedLanguages = null;
        foreach ($this->getDataObjectWorkspaces($user) as $workspace) {
            if (!$workspace->getList() && !$workspace->getView()) {
                continue;
            }

            $workspaceLanguages = $this->parseLanguagePermission($workspace->getLView());
            if ($workspaceLanguages === null) {
                continue;
            }

            $allowedLanguages = $allowedLanguages === null
                ? $workspaceLanguages
                : array_values(array_intersect($allowedLanguages, $workspaceLanguages));
        }

        if ($allowedLanguages === null) {
            return null;
        }

        return array_values(array_intersect($this->getValidLanguages(), $allowedLanguages));
    }

    public function getValidLanguages(): array
    {
        return $this->toolResolver->getValidLanguages();
    }

    /**
     * @return DataObjectWorkspace[]
     */
    private function getDataObjectWorkspaces(UserInterface $user): array
    {
        $workspaces = $user->getWorkspacesObject();

        foreach ($user->getRoles() as $roleId) {
            $role = $this->roleResolver->getById((int)$roleId);
            if ($role === null) {
                continue;
            }

            $workspaces = array_merge($workspaces, $role->getWorkspacesObject());
        }

        return $workspaces;
    }

    /**
     * @return string[]|null null if the permission does not restrict the languages
     */
    private function parseLanguagePermission(?string $permission): ?array
    {
        if ($permission === null) {
            return null;
        }

        $languages = array_values(
            array_filter(
                array_map(trim(...), explode(',', $permission)),
                static fn (string $language): bool => $language !== ''
            )
        );

        if ($languages === [] || $languages === [self::DEFAULT_LANGUAGE_PERMISSION]) {
            return null;
        }

        return $languages;
    }
}
