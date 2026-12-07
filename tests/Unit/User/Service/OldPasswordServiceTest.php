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
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdatePasswordParameter;
use Pimcore\Bundle\StudioBackendBundle\User\Service\OldPasswordService;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
final class OldPasswordServiceTest extends Unit
{
    private const int OWN_ID = 42;

    private const string REQUIRED = 'Old password is required';

    private const string NEW_PASSWORD = 'very-long-password-1';

    private const string CURRENT_PASSWORD = 'current-password';

    private const string EMAIL_REQUIRED = 'Current password is required to change the email';

    public function testOwnPasswordNeedsTheOldOne(): void
    {
        $this->assertRefused($this->createService(), null, self::REQUIRED);
    }

    public function testCorrectOldPasswordIsAccepted(): void
    {
        $this->createService()->validate($this->createParameter('current-password'), $this->createTarget());

        $this->expectNotToPerformAssertions();
    }

    /**
     * @dataProvider wrongOldPasswords
     */
    public function testWrongOrEmptyOldPasswordIsRefusedEvenAfterATokenLogin(string $oldPassword): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('invalid', null, [], null, null, $oldPassword),
        ]);
        $service = $this->createService(violations: $violations);
        $service->markTokenLogin(self::OWN_ID);

        $this->assertRefused($service, $oldPassword, 'Old password is incorrect');
    }

    public static function wrongOldPasswords(): array
    {
        return [
            'wrong' => ['not-the-current-password'],
            'empty' => [''],
        ];
    }

    public function testNewPasswordCannotEqualTheOldOne(): void
    {
        $this->assertRefused(
            $this->createService(isCurrentPassword: true),
            'current-password',
            'New password cannot be the same as the old password'
        );
    }

    /**
     * Administrators and user managers are allowed everything this mock is asked for: it changes nothing for the own
     * account.
     */
    public function testOwnPasswordNeedsTheOldOneWithEveryPermission(): void
    {
        $this->assertRefused($this->createService(allowed: true), null, self::REQUIRED);
    }

    public function testPasswordOfAnotherUserNeedsNoOldPassword(): void
    {
        $this->createService(currentUserId: 7)->validate($this->createParameter(null), $this->createTarget());

        $this->expectNotToPerformAssertions();
    }

    public function testTokenLoginAllowsOneChangeWithoutTheOldPassword(): void
    {
        $service = $this->createService();
        $service->markTokenLogin(self::OWN_ID);

        $service->validate($this->createParameter(null), $this->createTarget());
        // checking alone does not end the allowance: the change can still fail afterwards
        $service->validate($this->createParameter(null), $this->createTarget());
        $service->passwordChanged($this->createTarget());

        $this->assertRefused($service, null, self::REQUIRED);
    }

    public function testChangingAnotherPasswordKeepsTheTokenLogin(): void
    {
        $service = $this->createService();
        $service->markTokenLogin(self::OWN_ID);

        $service->passwordChanged((new User())->setId(7));

        $service->validate($this->createParameter(null), $this->createTarget());

        $this->expectNotToPerformAssertions();
    }

    public function testTokenLoginOfAnotherUserDoesNotCount(): void
    {
        $service = $this->createService();
        $service->markTokenLogin(7);

        $this->assertRefused($service, null, self::REQUIRED);
    }

    public function testEmailChangeNeedsTheCurrentPassword(): void
    {
        $this->assertEmailChangeRefused($this->createService(), null, self::EMAIL_REQUIRED);
    }

    public function testEmailChangeWithTheCurrentPasswordIsAccepted(): void
    {
        $this->createService()->validateEmailChange(self::CURRENT_PASSWORD);

        $this->expectNotToPerformAssertions();
    }

    public function testEmailChangeChecksTheSentValueAgainstTheUserPassword(): void
    {
        $checked = [];
        $validator = $this->makeEmpty(ValidatorInterface::class, [
            'validate' => static function (mixed $value, mixed $constraints) use (&$checked): ConstraintViolationList {
                $checked[] = [$value, array_map(get_class(...), $constraints)];

                return new ConstraintViolationList();
            },
        ]);

        $this->createService(validator: $validator)->validateEmailChange(self::CURRENT_PASSWORD);

        $this->assertSame([[self::CURRENT_PASSWORD, [UserPassword::class]]], $checked);
    }

    /**
     * @dataProvider wrongOldPasswords
     */
    public function testEmailChangeWithAWrongOrEmptyPasswordIsRefused(string $oldPassword): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('invalid', null, [], null, null, $oldPassword),
        ]);

        // a sent password is checked for administrators and user managers too
        foreach ([false, true] as $allowed) {
            $this->assertEmailChangeRefused(
                $this->createService(allowed: $allowed, violations: $violations),
                $oldPassword,
                'Current password is incorrect'
            );
        }
    }

    public function testEmailChangeNeedsTheCurrentPasswordWithEveryPermission(): void
    {
        $this->assertEmailChangeRefused($this->createService(allowed: true), null, self::EMAIL_REQUIRED);
    }

    public function testTokenLoginDoesNotReplaceThePasswordForAnEmailChange(): void
    {
        $service = $this->createService();
        $service->markTokenLogin(self::OWN_ID);

        $this->assertEmailChangeRefused($service, null, self::EMAIL_REQUIRED);
    }

    private function assertEmailChangeRefused(
        OldPasswordService $service,
        ?string $oldPassword,
        string $message
    ): void {
        try {
            $service->validateEmailChange($oldPassword);
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function assertRefused(OldPasswordService $service, ?string $oldPassword, string $message): void
    {
        try {
            $service->validate($this->createParameter($oldPassword), $this->createTarget());
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function createParameter(?string $oldPassword): UpdatePasswordParameter
    {
        return new UpdatePasswordParameter(self::NEW_PASSWORD, self::NEW_PASSWORD, $oldPassword);
    }

    private function createTarget(): User
    {
        return (new User())->setId(self::OWN_ID);
    }

    private function createService(
        int $currentUserId = self::OWN_ID,
        bool $allowed = false,
        bool $isCurrentPassword = false,
        ?ConstraintViolationList $violations = null,
        ?ValidatorInterface $validator = null
    ): OldPasswordService {
        $currentUser = $this->makeEmpty(UserInterface::class, [
            'getId' => $currentUserId,
            'isAdmin' => $allowed,
            'isAllowed' => $allowed,
        ]);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new OldPasswordService(
            $this->makeEmpty(AuthenticationResolverInterface::class, ['verifyPassword' => $isCurrentPassword]),
            $requestStack,
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => $currentUser]),
            $validator ?? $this->makeEmpty(ValidatorInterface::class, [
                'validate' => $violations ?? new ConstraintViolationList(),
            ]),
        );
    }
}
