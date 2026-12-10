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
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdateUserParameter;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UpdateUserProfile;
use Pimcore\Bundle\StudioBackendBundle\User\Service\OldPasswordService;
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
 * Changing the own email, in the profile and through the user update, with the real old password rules.
 *
 * @internal
 */
final class UserProfileUpdateServiceTest extends Unit
{
    private const string CURRENT_PASSWORD = 'current-password';

    private const string STORED_EMAIL = 'test@example.com';

    private const string NEW_EMAIL = 'new@example.com';

    private const string REQUIRED = 'Current password is required to change the email';

    private const int OWN_ID = 42;

    private int $saved = 0;

    public function testEmailIsNotChangedWithoutTheCurrentPassword(): void
    {
        $user = $this->createUser(self::STORED_EMAIL);

        try {
            $this->createService()->updateUserProfile($user, $this->createParams(self::NEW_EMAIL));
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(self::REQUIRED, $exception->getMessage());
        }

        $this->assertSame(self::STORED_EMAIL, $user->getEmail());
        $this->assertNull($user->getFirstname());
        $this->assertSame(0, $this->saved);
    }

    public function testAdministratorsAndUserManagersNeedTheCurrentPasswordToo(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::REQUIRED);

        $this->createService(allowed: true)->updateUserProfile(
            $this->createUser(self::STORED_EMAIL),
            $this->createParams(self::NEW_EMAIL)
        );
    }

    /**
     * @dataProvider refusedPasswords
     */
    public function testUserUpdateKeepsTheOwnEmailWithoutTheCorrectPassword(?string $password, string $message): void
    {
        $user = $this->createUser(self::STORED_EMAIL);

        try {
            $this->createService($user, allowed: true)->updateUserById(
                $this->createUpdateParams(self::NEW_EMAIL, $password),
                self::OWN_ID
            );
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertSame(self::STORED_EMAIL, $user->getEmail());
        $this->assertNull($user->getFirstname());
        $this->assertSame(0, $this->saved);
    }

    public static function refusedPasswords(): array
    {
        return [
            'none' => [null, self::REQUIRED],
            'empty' => ['', 'Current password is incorrect'],
            'wrong' => ['not-the-current-password', 'Current password is incorrect'],
        ];
    }

    public function testUserUpdateChangesTheOwnEmailWithTheCurrentPassword(): void
    {
        $user = $this->createUser(self::STORED_EMAIL);

        $this->createService($user, allowed: true)->updateUserById(
            $this->createUpdateParams(self::NEW_EMAIL, self::CURRENT_PASSWORD),
            self::OWN_ID
        );

        $this->assertSame(self::NEW_EMAIL, $user->getEmail());
        $this->assertSame(1, $this->saved);
    }

    /**
     * @dataProvider unchangedEmails
     */
    public function testUserUpdateWithTheStoredEmailNeedsNoPassword(?string $stored, ?string $sent): void
    {
        $this->createService($this->createUser($stored), allowed: true)->updateUserById(
            $this->createUpdateParams($sent),
            self::OWN_ID
        );

        $this->assertSame(1, $this->saved);
    }

    public function testEmailOfAnotherUserIsChangedWithoutAPassword(): void
    {
        $user = $this->createUser(self::STORED_EMAIL);

        $this->createService($user, allowed: true, currentUserId: 7)->updateUserById(
            $this->createUpdateParams(self::NEW_EMAIL),
            self::OWN_ID
        );

        $this->assertSame(self::NEW_EMAIL, $user->getEmail());
        $this->assertSame(1, $this->saved);
    }

    /**
     * @dataProvider changedEmails
     */
    public function testEveryEmailChangeInTheProfileNeedsTheCurrentPassword(?string $stored, ?string $sent): void
    {
        $user = $this->createUser($stored);

        try {
            $this->createService()->updateUserProfile($user, $this->createParams($sent));
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(self::REQUIRED, $exception->getMessage());
        }

        $this->assertSame($stored, $user->getEmail());
        $this->assertNull($user->getFirstname());
        $this->assertSame(0, $this->saved);
    }

    public static function changedEmails(): array
    {
        return [
            'removed' => [self::STORED_EMAIL, null],
            'emptied' => [self::STORED_EMAIL, ''],
            'first one set' => [null, self::NEW_EMAIL],
            'only the case differs' => [self::STORED_EMAIL, 'Test@example.com'],
        ];
    }

    public function testProfileKeepsTheEmailWithAWrongPassword(): void
    {
        $user = $this->createUser(self::STORED_EMAIL);

        try {
            $this->createService()->updateUserProfile(
                $user,
                $this->createParams(self::NEW_EMAIL, 'not-the-current-password')
            );
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Current password is incorrect', $exception->getMessage());
        }

        $this->assertSame(self::STORED_EMAIL, $user->getEmail());
        $this->assertSame(0, $this->saved);
    }

    public function testEmailIsChangedWithTheCurrentPassword(): void
    {
        $user = $this->createUser(self::STORED_EMAIL);

        $this->createService()->updateUserProfile(
            $user,
            $this->createParams(self::NEW_EMAIL, self::CURRENT_PASSWORD)
        );

        $this->assertSame(self::NEW_EMAIL, $user->getEmail());
        $this->assertSame(1, $this->saved);
    }

    /**
     * @dataProvider unchangedEmails
     */
    public function testProfileWithTheStoredEmailNeedsNoPassword(?string $stored, ?string $sent): void
    {
        $user = $this->createUser($stored);

        $this->createService()->updateUserProfile($user, $this->createParams($sent));

        $this->assertSame('Changed', $user->getFirstname());
        $this->assertSame(1, $this->saved);
    }

    public static function unchangedEmails(): array
    {
        return [
            'same email' => [self::STORED_EMAIL, self::STORED_EMAIL],
            'no email stored, empty sent' => [null, ''],
            'no email stored, none sent' => [null, null],
            'empty stored, none sent' => ['', null],
        ];
    }

    private function createUser(?string $email): User
    {
        return (new User())->setId(self::OWN_ID)->setEmail($email);
    }

    private function createParams(?string $email, ?string $oldPassword = null): UpdateUserProfile
    {
        $params = ['Changed', 'User', $email, 'en', null, false, false, [], [], 'default'];
        if ($oldPassword !== null) {
            $params['oldPassword'] = $oldPassword;
        }

        return new UpdateUserProfile(...$params);
    }

    private function createUpdateParams(?string $email, ?string $oldPassword = null): UpdateUserParameter
    {
        return new UpdateUserParameter(
            email: $email,
            firstname: 'Changed',
            lastname: 'User',
            active: true,
            admin: false,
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
            twoFactorAuthenticationRequired: false,
            websiteTranslationLanguagesEdit: [],
            websiteTranslationLanguagesView: [],
            welcomeScreen: false,
            assetWorkspaces: [],
            dataObjectWorkspaces: [],
            documentWorkspaces: [],
            oldPassword: $oldPassword,
        );
    }

    /**
     * $allowed makes the current user an administrator with every permission.
     */
    private function createService(
        ?User $target = null,
        bool $allowed = false,
        int $currentUserId = self::OWN_ID
    ): UserUpdateService {
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $this->makeEmpty(UserInterface::class, [
                'getId' => $currentUserId,
                'isAdmin' => $allowed,
                'isAllowed' => $allowed,
            ]),
        ]);
        $target ??= $this->createUser(self::STORED_EMAIL);
        $validator = $this->makeEmpty(ValidatorInterface::class, [
            'validate' => static fn (string $value): ConstraintViolationList => new ConstraintViolationList(
                $value === self::CURRENT_PASSWORD
                    ? []
                    : [new ConstraintViolation('invalid', null, [], null, null, $value)]
            ),
        ]);

        return new UserUpdateService(
            $this->makeEmpty(AuthenticationResolverInterface::class),
            $this->makeEmpty(CacheResolverInterface::class),
            $securityService,
            $this->makeEmpty(UserRepositoryInterface::class, [
                'getPersonById' => $target,
                'updateUser' => function (): void {
                    ++$this->saved;
                },
            ]),
            $this->makeEmpty(UpdateServiceInterface::class, [
                'updatePermissions' => $target,
                'updateRoles' => $target,
                'updateClasses' => $target,
                'updateAssetWorkspaces' => $target,
                'updateDataObjectWorkspaces' => $target,
                'updateDocumentWorkspaces' => $target,
                'updatePerspectives' => $target,
            ]),
            $this->makeEmpty(UserPerspectiveServiceInterface::class),
            new OldPasswordService(
                $this->makeEmpty(AuthenticationResolverInterface::class),
                new RequestStack(),
                $securityService,
                $validator,
            ),
        );
    }
}
