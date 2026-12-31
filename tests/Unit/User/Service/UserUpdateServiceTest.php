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
use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\RoleRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdatePasswordParameter;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdateUserParameter;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\PermissionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UpdateUserProfile;
use Pimcore\Bundle\StudioBackendBundle\User\Service\OldPasswordService;
use Pimcore\Bundle\StudioBackendBundle\User\Service\OldPasswordServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UpdateService;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UpdateServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserPerspectiveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserUpdateService;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
final class UserUpdateServiceTest extends Unit
{
    private const string WELCOME_SCREEN_TARGET = 'studio-dashboards:019c7555_49f6_712b_af5f_bd0c22b3d1f7';

    public function testNonAdminCannotUpdateAdminUser(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: true);
        $currentUser = $this->makeEmpty(UserInterface::class, [
            'isAdmin' => false,
        ]);

        $service = $this->createService($targetUser, $currentUser);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Only admin can update admin user');
        $service->updateUserById($this->createUpdateParams(), 42);
    }

    public function testAdminCanUpdateAdminUser(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: true);
        $currentUser = $this->makeEmpty(UserInterface::class, [
            'isAdmin' => true,
        ]);

        $service = $this->createService($targetUser, $currentUser);

        $service->updateUserById($this->createUpdateParams(), 42);
    }

    public function testOnlyAdminCanSetAdminFlag(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: false);
        $currentUser = $this->makeEmpty(UserInterface::class, [
            'isAdmin' => false,
        ]);

        $service = $this->createService($targetUser, $currentUser);

        $params = $this->createUpdateParams(admin: true);
        $service->updateUserById($params, 42);

        $this->assertFalse($targetUser->isAdmin());
    }

    public function testAdminCanPromoteUserToAdmin(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: false);
        $currentUser = $this->makeEmpty(UserInterface::class, [
            'isAdmin' => true,
        ]);

        $service = $this->createService($targetUser, $currentUser);

        $params = $this->createUpdateParams(admin: true);
        $service->updateUserById($params, 42);

        $this->assertTrue($targetUser->isAdmin());
    }

    public function testNonAdminCanUpdateNonAdminUser(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: false);
        $currentUser = $this->makeEmpty(UserInterface::class, [
            'isAdmin' => false,
        ]);

        $service = $this->createService($targetUser, $currentUser);

        $service->updateUserById($this->createUpdateParams(), 42);
    }

    public function testPasswordResetWithoutOldPasswordRejectsUnchangedPassword(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: false);
        $authenticationResolver = $this->createAuthenticationResolver(isSamePassword: true, expectedUser: $targetUser);
        $service = $this->createService(
            $targetUser,
            $this->createNonAdmin(id: 42),
            $authenticationResolver
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('New password cannot be the same as the old password');
        $service->updatePasswordById(new UpdatePasswordParameter('new-password-1', 'new-password-1'), 42);
    }

    public function testPasswordResetWithoutOldPasswordAcceptsDifferentPassword(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: false);
        $service = $this->createService(
            $targetUser,
            $this->createNonAdmin(id: 42),
            $this->createAuthenticationResolver(isSamePassword: false)
        );

        $service->updatePasswordById(new UpdatePasswordParameter('new-password-1', 'new-password-1'), 42);

        $this->assertSame('hash-of-new-password', $targetUser->getPassword());
    }

    public function testPasswordChangeWithCorrectOldPasswordAcceptsDifferentPassword(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: false);
        $service = $this->createService(
            $targetUser,
            $this->createNonAdmin(id: 42),
            $this->createAuthenticationResolver(isSamePassword: false),
            $this->createValidator(violations: 0)
        );

        $service->updatePasswordById(
            new UpdatePasswordParameter('new-password-1', 'new-password-1', 'old-password-1'),
            42
        );

        $this->assertSame('hash-of-new-password', $targetUser->getPassword());
    }

    public function testPasswordChangeWithWrongOldPasswordIsRejected(): void
    {
        $targetUser = $this->createTargetUser(isAdmin: false);
        $service = $this->createService(
            $targetUser,
            $this->createNonAdmin(id: 42),
            $this->createAuthenticationResolver(isSamePassword: false),
            $this->createValidator(violations: 1)
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Old password is incorrect');
        $service->updatePasswordById(
            new UpdatePasswordParameter('new-password-1', 'new-password-1', 'wrong-password'),
            42
        );
    }

    /**
     * @dataProvider welcomeScreenTargetProvider
     */
    public function testUpdateUserAppliesTheWelcomeScreenTarget(
        ?string $stored,
        ?string $sent,
        ?string $expected
    ): void {
        $targetUser = $this->createTargetUser(isAdmin: false)->setWelcomeScreenTarget($stored);
        $service = $this->createService($targetUser, $this->makeEmpty(UserInterface::class, ['isAdmin' => true]));

        $service->updateUserById($this->createUpdateParams(welcomeScreenTarget: $sent), 42);

        $this->assertSame($expected, $targetUser->getWelcomeScreenTarget());
    }

    /**
     * @dataProvider welcomeScreenTargetProvider
     */
    public function testUpdateProfileAppliesTheWelcomeScreenTarget(
        ?string $stored,
        ?string $sent,
        ?string $expected
    ): void {
        $user = $this->createTargetUser(isAdmin: false)->setWelcomeScreenTarget($stored);
        $service = $this->createService($user, $user);

        $service->updateUserProfile($user, $this->createProfileParams($sent));

        $this->assertSame($expected, $user->getWelcomeScreenTarget());
    }

    public static function welcomeScreenTargetProvider(): array
    {
        return [
            'a new target is stored' => [null, self::WELCOME_SCREEN_TARGET, self::WELCOME_SCREEN_TARGET],
            'an empty string clears it' => [self::WELCOME_SCREEN_TARGET, '', null],
            'an omitted field keeps it' => [self::WELCOME_SCREEN_TARGET, null, self::WELCOME_SCREEN_TARGET],
        ];
    }

    private function createValidator(int $violations): ValidatorInterface
    {
        $list = new ConstraintViolationList();
        for ($i = 0; $i < $violations; $i++) {
            $list->add(new ConstraintViolation('invalid', null, [], null, '', null));
        }

        return $this->makeEmpty(ValidatorInterface::class, [
            'validate' => Expected::once($list),
        ]);
    }

    private function createAuthenticationResolver(
        bool $isSamePassword,
        ?User $expectedUser = null
    ): AuthenticationResolverInterface {
        $verifyPassword = $expectedUser === null
            ? $isSamePassword
            : Expected::once(function (User $user, string $password) use ($expectedUser, $isSamePassword): bool {
                $this->assertSame($expectedUser, $user);
                $this->assertSame('new-password-1', $password);

                return $isSamePassword;
            });

        return $this->makeEmpty(AuthenticationResolverInterface::class, [
            'verifyPassword' => $verifyPassword,
            'getPasswordHash' => 'hash-of-new-password',
        ]);
    }

    public function testNonAdminCannotUpdatePasswordOfAnotherUser(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $service = $this->createPasswordService($target, $this->createNonAdmin(id: 7));

        try {
            $service->updatePasswordById($this->createPasswordParams(), 42);
            $this->fail('Expected a ForbiddenException');
        } catch (ForbiddenException $exception) {
            $this->assertSame('Only admin can change the password of another user', $exception->getMessage());
        }

        $this->assertNull($target->getPassword());
    }

    public function testNonAdminCanUpdateOwnPassword(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $service = $this->createPasswordService($target, $this->createNonAdmin(id: 42));

        $service->updatePasswordById($this->createPasswordParams(), 42);

        $this->assertSame('hashed-password', $target->getPassword());
    }

    public function testPasswordIsNotSavedWhenTheOldPasswordRulesRefuseIt(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $changed = 0;
        $service = $this->createPasswordService(
            $target,
            $this->createNonAdmin(id: 42),
            $this->makeEmpty(OldPasswordServiceInterface::class, [
                'validate' => static fn () => throw new InvalidArgumentException('Old password is required'),
                'passwordChanged' => static function () use (&$changed): void {
                    ++$changed;
                },
            ])
        );

        try {
            $service->updatePasswordById($this->createPasswordParams(), 42);
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->assertNull($target->getPassword());
            $this->assertSame(0, $changed);
        }
    }

    public function testSavedPasswordIsReportedToTheOldPasswordRules(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $changed = [];
        $service = $this->createPasswordService(
            $target,
            $this->createNonAdmin(id: 42),
            $this->makeEmpty(OldPasswordServiceInterface::class, [
                'passwordChanged' => static function (UserInterface $user) use (&$changed): void {
                    $changed[] = $user->getPassword();
                },
            ])
        );

        $service->updatePasswordById($this->createPasswordParams(), 42);

        $this->assertSame(['hashed-password'], $changed);
    }

    public function testAdminCanUpdatePasswordOfAnotherUser(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true, 'getId' => 1]);
        $service = $this->createPasswordService($target, $admin);

        $service->updatePasswordById($this->createPasswordParams(), 42);

        $this->assertSame('hashed-password', $target->getPassword());
    }

    public function testNonAdminCannotUpdatePasswordOfAdminUser(): void
    {
        $service = $this->createPasswordService(
            $this->createTargetUser(isAdmin: true),
            $this->createNonAdmin(id: 7)
        );

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('Only admin can update admin user');
        $service->updatePasswordById($this->createPasswordParams(), 42);
    }

    public function testNonAdminCannotChangeEmailOfAnotherUser(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $service = $this->createService($target, $this->createNonAdmin(id: 7));

        try {
            $service->updateUserById($this->createUpdateParams(email: 'attacker@example.com'), 42);
            $this->fail('Expected a ForbiddenException');
        } catch (ForbiddenException $exception) {
            $this->assertSame('Only admin can change the email of another user', $exception->getMessage());
        }

        $this->assertSame('test@example.com', $target->getEmail());
    }

    public function testNonAdminCanSaveAnotherUserWithUnchangedEmail(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $service = $this->createService($target, $this->createNonAdmin(id: 7));

        $service->updateUserById($this->createUpdateParams(), 42);

        $this->assertSame('test@example.com', $target->getEmail());
    }

    public function testNonAdminCanChangeOwnEmail(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $service = $this->createService($target, $this->createNonAdmin(id: 42));

        $service->updateUserById($this->createUpdateParams(email: 'new@example.com'), 42);

        $this->assertSame('new@example.com', $target->getEmail());
    }

    public function testAdminCanChangeEmailOfAnotherUser(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true, 'getId' => 1]);
        $service = $this->createService($target, $admin);

        $service->updateUserById($this->createUpdateParams(email: 'new@example.com'), 42);

        $this->assertSame('new@example.com', $target->getEmail());
    }

    public function testPasswordChangeRevokesAnIssuedLoginToken(): void
    {
        $target = $this->createTargetUser(isAdmin: false)->setPasswordRecoveryToken('issued-token');
        $service = $this->createPasswordService($target, $this->createNonAdmin(id: 42));

        $service->updatePasswordById($this->createPasswordParams(), 42);

        $this->assertNull($target->getPasswordRecoveryToken());
    }

    public function testPasswordChangeOfAnotherUserByAnAdminRevokesAnIssuedLoginToken(): void
    {
        $target = $this->createTargetUser(isAdmin: false)->setPasswordRecoveryToken('issued-token');
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true, 'getId' => 1]);
        $service = $this->createPasswordService($target, $admin);

        $service->updatePasswordById($this->createPasswordParams(), 42);

        $this->assertNull($target->getPasswordRecoveryToken());
    }

    public function testRefusedPasswordChangeKeepsTheLoginToken(): void
    {
        $target = $this->createTargetUser(isAdmin: false)->setPasswordRecoveryToken('issued-token');
        $service = $this->createPasswordService($target, $this->createNonAdmin(id: 7));

        try {
            $service->updatePasswordById($this->createPasswordParams(), 42);
            $this->fail('Expected a ForbiddenException');
        } catch (ForbiddenException) {
        }

        $this->assertSame('issued-token', $target->getPasswordRecoveryToken());
    }

    public function testEmailChangeByUserUpdateRevokesAnIssuedLoginToken(): void
    {
        $target = $this->createTargetUser(isAdmin: false)->setPasswordRecoveryToken('issued-token');
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true, 'getId' => 1]);
        $service = $this->createService($target, $admin);

        $service->updateUserById($this->createUpdateParams(email: 'new@example.com'), 42);

        $this->assertNull($target->getPasswordRecoveryToken());
    }

    public function testSaveWithUnchangedEmailKeepsTheLoginToken(): void
    {
        $target = $this->createTargetUser(isAdmin: false)->setPasswordRecoveryToken('issued-token');
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true, 'getId' => 1]);
        $service = $this->createService($target, $admin);

        $service->updateUserById($this->createUpdateParams(), 42);

        $this->assertSame('issued-token', $target->getPasswordRecoveryToken());
    }

    /**
     * @dataProvider emptyEmailsProvider
     */
    public function testSaveWithAnEmptyEmailEquivalentKeepsTheLoginToken(?string $stored, string $sent): void
    {
        $target = $this->createTargetUser(isAdmin: false)
            ->setEmail($stored)
            ->setPasswordRecoveryToken('issued-token');
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true, 'getId' => 1]);
        $service = $this->createService($target, $admin);

        $service->updateUserById($this->createUpdateParams(email: $sent), 42);

        $this->assertSame('issued-token', $target->getPasswordRecoveryToken());
    }

    public static function emptyEmailsProvider(): array
    {
        return [
            'none stored, empty sent' => [null, ''],
            'empty stored, empty sent' => ['', ''],
        ];
    }

    public function testEmailChangeInTheProfileRevokesAnIssuedLoginToken(): void
    {
        $user = $this->createTargetUser(isAdmin: false)->setPasswordRecoveryToken('issued-token');
        $service = $this->createService($user, $user);

        $service->updateUserProfile($user, $this->createProfileParams(null, 'new@example.com'));

        $this->assertNull($user->getPasswordRecoveryToken());
    }

    public function testProfileSaveWithUnchangedEmailKeepsTheLoginToken(): void
    {
        $user = $this->createTargetUser(isAdmin: false)->setPasswordRecoveryToken('issued-token');
        $service = $this->createService($user, $user);

        $service->updateUserProfile($user, $this->createProfileParams(null));

        $this->assertSame('issued-token', $user->getPasswordRecoveryToken());
    }

    public function testNonAdminCannotClearRequiredTwoFactorOfAnotherUser(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $target->setTwoFactorAuthentication('required', true);
        $service = $this->createService($target, $this->createNonAdmin(id: 7));

        try {
            $service->updateUserById($this->createUpdateParams(twoFactorRequired: false), 42);
            $this->fail('Expected a ForbiddenException');
        } catch (ForbiddenException $exception) {
            $this->assertSame(
                'Only admin can change the two-factor authentication requirement',
                $exception->getMessage()
            );
        }

        $this->assertTrue((bool)$target->getTwoFactorAuthentication('required'));
    }

    public function testNonAdminCannotClearRequiredTwoFactorOfOwnAccount(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $target->setTwoFactorAuthentication('required', true);
        $service = $this->createService($target, $this->createNonAdmin(id: 42));

        try {
            $service->updateUserById($this->createUpdateParams(twoFactorRequired: false), 42);
            $this->fail('Expected a ForbiddenException');
        } catch (ForbiddenException $exception) {
            $this->assertSame(
                'Only admin can change the two-factor authentication requirement',
                $exception->getMessage()
            );
        }

        $this->assertTrue((bool)$target->getTwoFactorAuthentication('required'));
    }

    public function testNonAdminCanSaveWithUnchangedRequiredTwoFactor(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $target->setTwoFactorAuthentication('required', true);
        $service = $this->createService($target, $this->createNonAdmin(id: 7));

        $service->updateUserById($this->createUpdateParams(twoFactorRequired: true), 42);

        $this->assertTrue((bool)$target->getTwoFactorAuthentication('required'));
    }

    public function testAdminCanChangeRequiredTwoFactor(): void
    {
        $target = $this->createTargetUser(isAdmin: false);
        $target->setTwoFactorAuthentication('required', true);
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true, 'getId' => 1]);
        $service = $this->createService($target, $admin);

        $service->updateUserById($this->createUpdateParams(twoFactorRequired: false), 42);
        $this->assertFalse((bool)$target->getTwoFactorAuthentication('required'));

        $service->updateUserById($this->createUpdateParams(twoFactorRequired: true), 42);
        $this->assertTrue((bool)$target->getTwoFactorAuthentication('required'));
    }

    private function createNonAdmin(int $id): UserInterface
    {
        return $this->makeEmpty(UserInterface::class, [
            'isAdmin' => false,
            'getId' => $id,
        ]);
    }

    private function createPasswordParams(): UpdatePasswordParameter
    {
        return new UpdatePasswordParameter('very-long-password-1', 'very-long-password-1', null);
    }

    private function createPasswordService(
        User $targetUser,
        UserInterface $currentUser,
        ?OldPasswordServiceInterface $oldPasswordService = null
    ): UserUpdateService {
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $currentUser,
        ]);

        return new UserUpdateService(
            $this->makeEmpty(AuthenticationResolverInterface::class, [
                'getPasswordHash' => 'hashed-password',
            ]),
            $this->makeEmpty(CacheResolverInterface::class),
            $securityService,
            $this->makeEmpty(UserRepositoryInterface::class, [
                'getPersonById' => $targetUser,
            ]),
            new UpdateService(
                $this->makeEmpty(PermissionRepositoryInterface::class),
                $this->makeEmpty(RoleRepositoryInterface::class),
                $this->makeEmpty(ClassDefinitionRepositoryInterface::class),
                $this->makeEmpty(ServiceResolverInterface::class),
                $this->makeEmpty(UserPerspectiveServiceInterface::class),
                $securityService,
            ),
            $this->makeEmpty(UserPerspectiveServiceInterface::class),
            $oldPasswordService ?? $this->makeEmpty(OldPasswordServiceInterface::class),
        );
    }

    private function createTargetUser(bool $isAdmin): User
    {
        $user = new User();
        $user->setAdmin($isAdmin);
        $user->setActive(true);
        $user->setName('targetuser');
        $user->setId(42);
        $user->setEmail('test@example.com');

        return $user;
    }

    private function createUpdateParams(
        bool $admin = false,
        string $email = 'test@example.com',
        bool $twoFactorRequired = false,
        ?string $welcomeScreenTarget = null
    ): UpdateUserParameter {
        return new UpdateUserParameter(
            email: $email,
            firstname: 'Test',
            lastname: 'User',
            active: true,
            admin: $admin,
            classes: [],
            docTypes: [],
            closeWarning: false,
            allowDirtyClose: false,
            contentLanguages: [],
            keyBindings: [],
            language: 'en',
            dateTimeLocale: null,
            memorizeTabs: false,
            parentId: 0,
            permissions: [],
            roles: [],
            twoFactorAuthenticationRequired: $twoFactorRequired,
            websiteTranslationLanguagesEdit: [],
            websiteTranslationLanguagesView: [],
            welcomeScreen: false,
            assetWorkspaces: [],
            dataObjectWorkspaces: [],
            documentWorkspaces: [],
            welcomeScreenTarget: $welcomeScreenTarget,
        );
    }

    private function createProfileParams(
        ?string $welcomeScreenTarget,
        string $email = 'test@example.com'
    ): UpdateUserProfile {
        return new UpdateUserProfile(
            firstname: 'Test',
            lastname: 'User',
            email: $email,
            language: 'en',
            dateTimeLocale: null,
            welcomeScreen: true,
            memorizeTabs: false,
            contentLanguages: [],
            keyBindings: [],
            welcomeScreenTarget: $welcomeScreenTarget,
        );
    }

    private function createService(
        User $targetUser,
        UserInterface $currentUser,
        ?AuthenticationResolverInterface $authenticationResolver = null,
        ?ValidatorInterface $validator = null
    ): UserUpdateService {
        $updateService = $this->makeEmpty(UpdateServiceInterface::class, [
            'updatePermissions' => $targetUser,
            'updateRoles' => $targetUser,
            'updateClasses' => $targetUser,
            'updateAssetWorkspaces' => $targetUser,
            'updateDataObjectWorkspaces' => $targetUser,
            'updateDocumentWorkspaces' => $targetUser,
            'updatePerspectives' => $targetUser,
        ]);

        return new UserUpdateService(
            $authenticationResolver ?? $this->makeEmpty(AuthenticationResolverInterface::class),
            $this->makeEmpty(CacheResolverInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $currentUser,
            ]),
            $this->makeEmpty(UserRepositoryInterface::class, [
                'getPersonById' => $targetUser,
            ]),
            $updateService,
            $this->makeEmpty(UserPerspectiveServiceInterface::class),
            $validator === null
                ? $this->makeEmpty(OldPasswordServiceInterface::class)
                : new OldPasswordService(
                    $authenticationResolver ?? $this->makeEmpty(AuthenticationResolverInterface::class),
                    new RequestStack(),
                    $this->makeEmpty(SecurityServiceInterface::class),
                    $validator,
                ),
        );
    }
}
