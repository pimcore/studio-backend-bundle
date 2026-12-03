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

use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdatePasswordParameter;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\RequestTrait;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use function count;

/**
 * @internal
 */
final readonly class OldPasswordService implements OldPasswordServiceInterface
{
    use RequestTrait;

    private const string TOKEN_LOGIN_SESSION_KEY = 'pimcore_studio_token_login_user';

    public function __construct(
        private AuthenticationResolverInterface $authenticationResolver,
        private RequestStack $requestStack,
        private SecurityServiceInterface $securityService,
        private ValidatorInterface $validator,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function validate(UpdatePasswordParameter $parameter, UserInterface $user): void
    {
        if ($parameter->getOldPassword() !== null) {
            $this->verify($parameter->getOldPassword(), 'Old password is incorrect');
            $this->denyUnchangedPassword($parameter, $user);

            return;
        }

        if ($this->isRequired($user)) {
            throw new InvalidArgumentException('Old password is required');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function validateEmailChange(?string $oldPassword): void
    {
        if ($oldPassword === null) {
            throw new InvalidArgumentException('Current password is required to change the email');
        }

        $this->verify($oldPassword, 'Current password is incorrect');
    }

    /**
     * {@inheritdoc}
     */
    public function markTokenLogin(int $userId): void
    {
        $this->getCurrentSession($this->requestStack)->set(self::TOKEN_LOGIN_SESSION_KEY, $userId);
    }

    /**
     * {@inheritdoc}
     */
    public function passwordChanged(UserInterface $user): void
    {
        if ($this->securityService->getCurrentUser()->getId() === $user->getId()) {
            $this->getCurrentSession($this->requestStack)->remove(self::TOKEN_LOGIN_SESSION_KEY);
        }
    }

    private function isRequired(UserInterface $user): bool
    {
        return $this->securityService->getCurrentUser()->getId() === $user->getId()
            && $this->getCurrentSession($this->requestStack)->get(self::TOKEN_LOGIN_SESSION_KEY) !== $user->getId();
    }

    /**
     * Checks the password against the one of the current user.
     *
     * @throws InvalidArgumentException
     */
    private function verify(string $password, string $message): void
    {
        $errors = $this->validator->validate($password, [new UserPassword()]);
        if (count($errors) > 0) {
            throw new InvalidArgumentException($message);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function denyUnchangedPassword(UpdatePasswordParameter $parameter, UserInterface $user): void
    {
        /** @var User $user */
        if ($this->authenticationResolver->verifyPassword($user, $parameter->getPassword())) {
            throw new InvalidArgumentException('New password cannot be the same as the old password');
        }
    }
}
