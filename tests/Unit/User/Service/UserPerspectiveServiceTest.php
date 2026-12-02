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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Repository\PerspectiveConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Schema\PerspectiveConfig;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Service\PerspectiveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Util\Constant\Perspectives;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\PerspectiveRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserPerspectiveService;
use Pimcore\Model\User\UserRoleInterface;
use Pimcore\Model\UserInterface;

/**
 * Regression coverage for PEES-1390 / GitHub pimcore/platform-version#253:
 * a Superadmin who still has a stale, non-empty perspective assignment stored on their
 * user record must not be restricted by it, since Superadmins bypass all permission checks.
 *
 * @internal
 */
final class UserPerspectiveServiceTest extends Unit
{
    private const OTHER_ID = 'other-perspective';

    private const DELETED_ID = 'deleted-perspective';

    private const OWN_ID = 'my-perspective';

    public function testSuperadminGetsFullAllowedPerspectivesDespiteStaleAssignment(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
        ]);

        // Stale data: the repository still reports one restrictive perspective for this user,
        // as if it had been assigned before the promotion to Superadmin.
        $service = $this->createService(listUserPerspectives: ['stale-perspective']);

        $result = $service->getAllowedPerspectives($user);

        $this->assertCount(3, $result);
    }

    public function testNonAdminGetsOnlyAssignedAllowedPerspectives(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => false,
            'getRoles' => [],
        ]);

        $service = $this->createService(listUserPerspectives: [self::OWN_ID]);

        $result = $service->getAllowedPerspectives($user);

        $this->assertCount(1, $result);
    }

    /**
     * Regression coverage for pimcore/platform-version#842: a Superadmin keeps the perspective
     * they switched to themselves.
     */
    public function testSuperadminGetsStoredActivePerspective(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
            'getRoles' => [],
        ]);

        $service = $this->createService(getUserActivePerspective: self::OTHER_ID);

        $this->assertSame(self::OTHER_ID, $service->getActivePerspective($user));
    }

    /**
     * Regression coverage for pimcore/platform-version#842: a perspective assigned to a Superadmin
     * (or one of their roles) is the one they open with when they have not chosen one yet.
     */
    public function testSuperadminWithoutStoredActivePerspectiveGetsAssignedPerspective(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
            'getRoles' => [],
        ]);

        $service = $this->createService(listUserPerspectives: [self::OTHER_ID]);

        $this->assertSame(self::OTHER_ID, $service->getActivePerspective($user));
    }

    public function testSuperadminWithoutOwnAssignmentGetsRoleAssignedPerspective(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
            'getRoles' => [5],
        ]);

        $service = $this->createService(rolePerspectives: [5 => [self::OTHER_ID]]);

        $this->assertSame(self::OTHER_ID, $service->getActivePerspective($user));
    }

    public function testSuperadminUserAssignmentTakesPrecedenceOverRoleAssignment(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
            'getRoles' => [5],
        ]);

        $service = $this->createService(
            listUserPerspectives: [self::OTHER_ID],
            rolePerspectives: [5 => [Perspectives::DEFAULT_ID->value]],
        );

        $this->assertSame(self::OTHER_ID, $service->getActivePerspective($user));
    }

    public function testSuperadminFallsBackToAssignedPerspectiveWhenStoredOneNoLongerExists(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
            'getRoles' => [],
        ]);

        $service = $this->createService(
            listUserPerspectives: [self::DELETED_ID, self::OTHER_ID],
            getUserActivePerspective: self::DELETED_ID,
        );

        $this->assertSame(self::OTHER_ID, $service->getActivePerspective($user));
    }

    public function testSuperadminFallsBackToDefaultWhenNothingStoredOrAssignedExists(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
            'getRoles' => [],
        ]);

        $service = $this->createService(
            listUserPerspectives: [self::DELETED_ID],
            getUserActivePerspective: self::DELETED_ID,
        );

        $this->assertSame(Perspectives::DEFAULT_ID->value, $service->getActivePerspective($user));
    }

    public function testValidatePerspectiveAccessAllowsSuperadminForAnyPerspective(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => true,
        ]);

        $service = $this->createService(listUserPerspectives: ['stale-perspective']);

        // OTHER_ID is one of the IDs createService() wires up as the full,
        // unrestricted set - i.e. a perspective outside the stale assignment.
        $service->validatePerspectiveAccess($user, self::OTHER_ID);
        $this->addToAssertionCount(1);
    }

    public function testValidatePerspectiveAccessStillThrowsForNonAdminOutsideAssignedList(): void
    {
        $user = $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => false,
            'getRoles' => [],
        ]);

        $service = $this->createService(listUserPerspectives: [self::OWN_ID]);

        $this->expectException(ForbiddenException::class);
        $service->validatePerspectiveAccess($user, 'some-other-perspective');
    }

    /**
     * A deleted perspective stays stored on the user. It must not make the allowed list fail.
     */
    public function testDeletedAssignedPerspectiveIsSkippedInAllowedPerspectives(): void
    {
        $user = $this->createNonAdmin();
        $service = $this->createService(listUserPerspectives: [self::DELETED_ID, self::OTHER_ID]);

        $this->assertSame([self::OTHER_ID], $this->getIds($service->getAllowedPerspectives($user)));
    }

    public function testDeletedRolePerspectiveIsSkippedInAllowedPerspectives(): void
    {
        $user = $this->createNonAdmin([5]);
        $service = $this->createService(rolePerspectives: [
            1 => [self::OTHER_ID],
            5 => [self::DELETED_ID],
        ]);

        $this->assertSame([self::OTHER_ID], $this->getIds($service->getAllowedPerspectives($user)));
    }

    public function testAllAssignedPerspectivesDeletedBehavesLikeNoAssignment(): void
    {
        $user = $this->createNonAdmin();
        $service = $this->createService(
            listUserPerspectives: [self::DELETED_ID],
            getUserActivePerspective: self::DELETED_ID,
        );

        $this->assertSame(
            [Perspectives::DEFAULT_ID->value, self::OTHER_ID, self::OWN_ID],
            $this->getIds($service->getAllowedPerspectives($user))
        );
        $this->assertSame(Perspectives::DEFAULT_ID->value, $service->getActivePerspective($user));
        $service->validatePerspectiveAccess($user, self::OTHER_ID);
    }

    public function testNonAdminActivePerspectiveSkipsDeletedAssignment(): void
    {
        $user = $this->createNonAdmin();
        $service = $this->createService(listUserPerspectives: [self::DELETED_ID, self::OTHER_ID]);

        $this->assertSame(self::OTHER_ID, $service->getActivePerspective($user));
    }

    public function testNonAdminCannotAccessDeletedAssignedPerspective(): void
    {
        $user = $this->createNonAdmin();
        $service = $this->createService(listUserPerspectives: [self::DELETED_ID, self::OTHER_ID]);

        $this->expectException(ForbiddenException::class);
        $service->validatePerspectiveAccess($user, self::DELETED_ID);
    }

    public function testConfigPerspectivesOfUserSkipDeletedOnes(): void
    {
        $service = $this->createService(listUserPerspectives: [self::DELETED_ID, self::OTHER_ID]);

        $result = $service->getConfigPerspectives($this->createNonAdmin());

        $this->assertSame([self::OTHER_ID], $this->getIds($result));
    }

    public function testConfigPerspectivesOfRoleWithOnlyDeletedOnesAreEmpty(): void
    {
        $role = $this->makeEmpty(UserRoleInterface::class, ['getId' => 5]);
        $service = $this->createService(listUserPerspectives: [self::DELETED_ID]);

        $this->assertSame([], $service->getConfigPerspectives($role));
    }

    public function testNonAdminWithoutAnyAssignmentIsUnrestricted(): void
    {
        $user = $this->createNonAdmin();
        $service = $this->createService();

        $this->assertSame(
            [Perspectives::DEFAULT_ID->value, self::OTHER_ID, self::OWN_ID],
            $this->getIds($service->getAllowedPerspectives($user))
        );
        $this->assertSame(Perspectives::DEFAULT_ID->value, $service->getActivePerspective($user));
        $this->assertSame([], $service->getConfigPerspectives($user));
    }

    private function createNonAdmin(array $roles = []): UserInterface
    {
        return $this->makeEmpty(UserInterface::class, [
            'getId' => 1,
            'isAdmin' => false,
            'getRoles' => $roles,
        ]);
    }

    /**
     * @param PerspectiveConfig[] $perspectives
     */
    private function getIds(array $perspectives): array
    {
        return array_map(static fn (PerspectiveConfig $perspective) => $perspective->getId(), $perspectives);
    }

    /**
     * @param array<int, string[]> $rolePerspectives perspectives assigned per role ID
     */
    private function createService(
        array $listUserPerspectives = [],
        ?string $getUserActivePerspective = null,
        array $rolePerspectives = [],
    ): UserPerspectiveService {
        $repository = $this->makeEmpty(PerspectiveRepositoryInterface::class, [
            'listUserPerspectives' => static fn (int $id): array => $rolePerspectives[$id]
                ?? $listUserPerspectives,
            'getUserActivePerspective' => $getUserActivePerspective,
        ]);

        $defaultPerspective = $this->createPerspective(Perspectives::DEFAULT_ID->value);
        $otherPerspective = $this->createPerspective(self::OTHER_ID);
        $configured = [
            Perspectives::DEFAULT_ID->value => $defaultPerspective,
            self::OTHER_ID => $otherPerspective,
            self::OWN_ID => $this->createPerspective(self::OWN_ID),
        ];

        $configRepository = $this->makeEmpty(PerspectiveConfigRepositoryInterface::class, [
            'getConfiguration' => static fn (string $id): array => isset($configured[$id])
                ? ['id' => $id]
                : throw new NotFoundException('Perspective', $id),
        ]);

        $perspectiveService = $this->makeEmpty(PerspectiveServiceInterface::class, [
            'hydrateListEntry' => static fn (array $data): PerspectiveConfig => $configured[$data['id']],
            'listConfigurations' => [$otherPerspective, $configured[self::OWN_ID]],
        ]);

        return new UserPerspectiveService($repository, $configRepository, $perspectiveService);
    }

    private function createPerspective(string $id): PerspectiveConfig
    {
        return $this->makeEmpty(PerspectiveConfig::class, ['getId' => $id]);
    }
}
