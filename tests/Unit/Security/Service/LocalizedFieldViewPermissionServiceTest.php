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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Security\Service;

use Codeception\Test\Unit;
use PHPUnit\Framework\Attributes\DataProvider;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\User\Role\RoleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionService;
use Pimcore\Model\User\Role;
use Pimcore\Model\User\Workspace\DataObject as DataObjectWorkspace;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class LocalizedFieldViewPermissionServiceTest extends Unit
{
    private const VALID_LANGUAGES = ['en', 'de', 'fr'];

    public function testAdminIsNotRestricted(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'isAdmin' => true,
            'getWorkspacesObject' => [$this->workspace('en')],
        ]);

        $this->assertNull($this->service()->getAllowedLanguages($user));
    }

    public function testUserWithoutWorkspacesIsNotRestricted(): void
    {
        $this->assertNull($this->service()->getAllowedLanguages($this->user([])));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function unrestrictedPermissionProvider(): array
    {
        return [
            'not set' => [null],
            'empty' => [''],
            'blank entries' => [' , '],
            'default' => ['default'],
        ];
    }

    /**
     * @dataProvider unrestrictedPermissionProvider
     */
    #[DataProvider('unrestrictedPermissionProvider')]
    public function testWorkspaceWithoutLanguageRestrictionDoesNotRestrict(?string $permission): void
    {
        $user = $this->user([$this->workspace($permission)]);

        $this->assertNull($this->service()->getAllowedLanguages($user));
    }

    public function testSingleWorkspaceRestrictsToItsLanguages(): void
    {
        $user = $this->user([$this->workspace('fr, en')]);

        $this->assertSame(['en', 'fr'], $this->service()->getAllowedLanguages($user));
    }

    public function testLanguagesMustBeViewableInEveryWorkspace(): void
    {
        $user = $this->user([$this->workspace('en,de'), $this->workspace('fr,en')]);

        $this->assertSame(['en'], $this->service()->getAllowedLanguages($user));
    }

    public function testNoCommonLanguageLeavesNoLanguage(): void
    {
        $user = $this->user([$this->workspace('de'), $this->workspace('fr')]);

        $this->assertSame([], $this->service()->getAllowedLanguages($user));
    }

    public function testRestrictedWorkspaceWinsOverUnrestrictedOne(): void
    {
        $user = $this->user([$this->workspace(null), $this->workspace('en')]);

        $this->assertSame(['en'], $this->service()->getAllowedLanguages($user));
    }

    public function testWorkspaceWithoutListAndViewIsIgnored(): void
    {
        $user = $this->user([$this->workspace('de', list: false, view: false), $this->workspace('en')]);

        $this->assertSame(['en'], $this->service()->getAllowedLanguages($user));
    }

    public function testWorkspacesOfRolesAreIncluded(): void
    {
        $role = $this->makeEmpty(Role::class, [
            'getWorkspacesObject' => [$this->workspace('en,de')],
        ]);
        $user = $this->user([$this->workspace('de,fr')], [7]);

        $this->assertSame(['de'], $this->service([7 => $role])->getAllowedLanguages($user));
    }

    public function testUnknownRoleIsIgnored(): void
    {
        $user = $this->user([$this->workspace('en')], [99]);

        $this->assertSame(['en'], $this->service()->getAllowedLanguages($user));
    }

    public function testUnknownLanguagesAreDropped(): void
    {
        $user = $this->user([$this->workspace('xx,en')]);

        $this->assertSame(['en'], $this->service()->getAllowedLanguages($user));
    }

    public function testValidLanguagesComeFromTheSystemSettings(): void
    {
        $this->assertSame(self::VALID_LANGUAGES, $this->service()->getValidLanguages());
    }

    /**
     * @param array<int, Role> $roles
     */
    private function service(array $roles = []): LocalizedFieldViewPermissionService
    {
        $roleResolver = $this->makeEmpty(RoleResolverInterface::class, [
            'getById' => static fn (int $id): ?Role => $roles[$id] ?? null,
        ]);
        $toolResolver = $this->makeEmpty(ToolResolverInterface::class, [
            'getValidLanguages' => self::VALID_LANGUAGES,
        ]);

        return new LocalizedFieldViewPermissionService($roleResolver, $toolResolver);
    }

    /**
     * @param DataObjectWorkspace[] $workspaces
     * @param int[] $roleIds
     */
    private function user(array $workspaces, array $roleIds = []): UserInterface
    {
        return $this->makeEmpty(UserInterface::class, [
            'isAdmin' => false,
            'getWorkspacesObject' => $workspaces,
            'getRoles' => $roleIds,
        ]);
    }

    private function workspace(?string $languageView, bool $list = true, bool $view = true): DataObjectWorkspace
    {
        return $this->makeEmpty(DataObjectWorkspace::class, [
            'getList' => $list,
            'getView' => $view,
            'getLView' => $languageView,
        ]);
    }
}
