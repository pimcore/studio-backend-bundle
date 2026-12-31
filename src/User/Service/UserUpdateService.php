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

use JsonException;
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ParseException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdatePasswordParameter;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdateUserParameter;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\KeyBinding;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UpdateUserProfile;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\CacheKeys;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use function sprintf;
use function strlen;

/**
 * @internal
 */
final readonly class UserUpdateService implements UserUpdateServiceInterface
{
    public function __construct(
        private AuthenticationResolverInterface $authenticationResolver,
        private CacheResolverInterface $cacheResolver,
        private SecurityServiceInterface $securityService,
        private UserRepositoryInterface $userRepository,
        private UpdateServiceInterface $updateService,
        private UserPerspectiveServiceInterface $userPerspectiveService,
        private OldPasswordServiceInterface $oldPasswordService,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function updateUserById(UpdateUserParameter $updateUserParameter, int $userId): void
    {
        $user = $this->userRepository->getPersonById($userId);

        if ($user->isAdmin() && !$this->securityService->getCurrentUser()->isAdmin()) {
            throw new ForbiddenException('Only admin can update admin user');
        }

        // the password reset goes to the email: the own one needs the current password
        if ($this->securityService->getCurrentUser()->getId() === $user->getId()
            && $this->isEmailChanged($updateUserParameter->getEmail(), $user)
        ) {
            $this->oldPasswordService->validateEmailChange($updateUserParameter->getOldPassword());
        }

        if ($this->securityService->getCurrentUser()->isAdmin()) {
            $user->setAdmin($updateUserParameter->isAdmin());
        }

        // a changed email allows taking over the account through the password reset: admin only for other users
        if ($updateUserParameter->getEmail() !== $user->getEmail()) {
            $this->denyForNonAdminUnlessOwnAccount($user, 'Only admin can change the email of another user');
        }

        // clearing the requirement removes the enforced second factor: admin only, also for the own account
        $isTwoFactorRequired = (bool) $user->getTwoFactorAuthentication('required');
        if ($updateUserParameter->isTwoFactorAuthenticationRequired() !== $isTwoFactorRequired &&
            !$this->securityService->getCurrentUser()->isAdmin()
        ) {
            throw new ForbiddenException('Only admin can change the two-factor authentication requirement');
        }

        $this->revokeLoginTokenOnEmailChange($updateUserParameter->getEmail(), $user);
        $user->setEmail($updateUserParameter->getEmail());
        $user->setFirstName($updateUserParameter->getFirstName());
        $user->setLastName($updateUserParameter->getLastName());
        $user->setActive($updateUserParameter->isActive());
        $user->setCloseWarning($updateUserParameter->isCloseWarning());
        $user->setLanguage($updateUserParameter->getLanguage());
        $user->setMemorizeTabs($updateUserParameter->isMemorizeTabs());
        $user->setParentId($updateUserParameter->getParentId());
        $user->setAllowDirtyClose($updateUserParameter->isAllowDirtyClose());
        $user->setTwoFactorAuthentication('required', $updateUserParameter->isTwoFactorAuthenticationRequired());
        $user->setWelcomescreen($updateUserParameter->isWelcomescreen());
        $user->setContentLanguages($updateUserParameter->getContentLanguages());
        $this->updateService->updateWebsiteTranslationLanguages(
            $updateUserParameter->getWebsiteTranslationLanguagesEdit(),
            $updateUserParameter->getWebsiteTranslationLanguagesView(),
            $user
        );
        $this->updateService->updateDocTypes($updateUserParameter->getDocTypes(), $user);
        $user->setKeyBindings(
            $this->getKeyBindingsString($updateUserParameter->getKeyBindings())
        );
        if ($user instanceof User) {
            $user->setDatetimeLocale($updateUserParameter->getDatetimeLocale());
            $user->setTheme($updateUserParameter->getTheme());
            $this->updateWelcomeScreenTarget($user, $updateUserParameter->getWelcomeScreenTarget());
        }

        $user = $this->updateService->updatePermissions($updateUserParameter->getPermissions(), $user);
        $user = $this->updateService->updateRoles($updateUserParameter->getRoles(), $user);
        $user = $this->updateService->updateClasses($updateUserParameter->getClasses(), $user);
        $user = $this->updateService->updateAssetWorkspaces($updateUserParameter->getAssetWorkspaces(), $user);
        $user = $this->updateService->updateDataObjectWorkspaces(
            $updateUserParameter->getDataObjectWorkspaces(),
            $user
        );
        $user = $this->updateService->updateDocumentWorkspaces($updateUserParameter->getDocumentWorkspaces(), $user);
        $user = $this->updateService->updatePerspectives($updateUserParameter->getPerspectives(), $user);

        $this->userRepository->updateUser($user);

        $this->cacheResolver->remove(CacheKeys::USER_PERMISSIONS->value);

    }

    /**
     * {@inheritdoc}
     */
    public function updateUserProfile(User $user, UpdateUserProfile $params): void
    {
        if ($this->isEmailChanged($params->getEmail(), $user)) {
            $this->oldPasswordService->validateEmailChange($params->getOldPassword());
        }

        $user->setFirstName($params->getFirstName());
        $user->setLastName($params->getLastName());
        $this->revokeLoginTokenOnEmailChange($params->getEmail(), $user);
        $user->setEmail($params->getEmail());
        $user->setLanguage($params->getLanguage());
        $user->setDatetimeLocale($params->getDatetimeLocale());
        $user->setTheme($params->getTheme());
        $user->setWelcomescreen($params->isWelcomeScreen());
        $user->setMemorizeTabs($params->isMemorizeTabs());
        $user->setContentLanguages($params->getContentLanguages());
        $user->setKeyBindings(
            $this->getKeyBindingsString($params->getKeyBindings())
        );
        $this->updateWelcomeScreenTarget($user, $params->getWelcomeScreenTarget());

        $this->userRepository->updateUser($user);
    }

    /**
     * {@inheritdoc}
     */
    public function updatePasswordById(UpdatePasswordParameter $updateParameter, int $userId): void
    {
        $user = $this->userRepository->getPersonById($userId);

        if ($user->getName() === 'system') {
            throw new ForbiddenException('System user password cannot be changed');
        }

        if ($user->isAdmin() && !$this->securityService->getCurrentUser()->isAdmin()) {
            throw new ForbiddenException('Only admin can update admin user');
        }

        // setting a password allows logging in as that user: admin only for other users
        $this->denyForNonAdminUnlessOwnAccount($user, 'Only admin can change the password of another user');

        if ($updateParameter->getPassword() !== $updateParameter->getPasswordConfirmation()) {
            throw new InvalidArgumentException('Passwords do not match');
        }

        if (strlen($updateParameter->getPassword()) < 10) {
            throw new InvalidArgumentException('Passwords have to be at least 10 characters long');
        }

        $this->oldPasswordService->validate($updateParameter, $user);

        // with an old password the call above has compared them already
        if ($updateParameter->getOldPassword() === null) {
            $this->validatePasswordDiffers($updateParameter, $user);
        }

        $passwordHash = $this->authenticationResolver->getPasswordHash(
            $user->getName(),
            $updateParameter->getPassword()
        );

        $user->setPassword($passwordHash);
        // a login link issued before the change (reset or invitation mail) must not outlive the old password
        $this->revokeLoginToken($user);
        $this->userRepository->updateUser($user);
        $this->oldPasswordService->passwordChanged($user);
    }

    /**
     * {@inheritdoc}
     */
    public function updateActivePerspective(string $perspectiveId): void
    {
        $user = $this->securityService->getCurrentUser();
        $this->userPerspectiveService->updateActivePerspective($perspectiveId, $user);
    }

    private function updateWelcomeScreenTarget(User $user, ?string $welcomeScreenTarget): void
    {
        // an omitted field arrives as null and keeps the stored target
        if ($welcomeScreenTarget !== null) {
            $user->setWelcomeScreenTarget($welcomeScreenTarget === '' ? null : $welcomeScreenTarget);
        }
    }

    /**
     * No email and an empty one are the same.
     */
    private function isEmailChanged(?string $email, UserInterface $user): bool
    {
        return (string) $email !== (string) $user->getEmail();
    }

    /**
     * A login link issued for the old email stays with the old mailbox: drop it when the email really changes.
     * An unchanged email keeps it, as the update endpoints receive the whole user and may save it unchanged.
     */
    private function revokeLoginTokenOnEmailChange(?string $email, UserInterface $user): void
    {
        if ($this->isEmailChanged($email, $user)) {
            $this->revokeLoginToken($user);
        }
    }

    private function revokeLoginToken(UserInterface $user): void
    {
        if ($user instanceof User) {
            $user->setPasswordRecoveryToken(null);
        }
    }

    /**
     * @throws ForbiddenException
     */
    private function denyForNonAdminUnlessOwnAccount(UserInterface $target, string $message): void
    {
        $currentUser = $this->securityService->getCurrentUser();

        if (!$currentUser->isAdmin() && $currentUser->getId() !== $target->getId()) {
            throw new ForbiddenException($message);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validatePasswordDiffers(UpdatePasswordParameter $parameter, UserInterface $user): void
    {
        /** @var User $user */
        if ($this->authenticationResolver->verifyPassword($user, $parameter->getPassword())) {
            throw new InvalidArgumentException('New password cannot be the same as the old password');
        }
    }

    /**
     * @param KeyBinding[] $keyBindings
     *
     * @throws ParseException
     */
    private function getKeyBindingsString(array $keyBindings): string
    {
        $keyBindingString = [];
        foreach ($keyBindings as $keyBinding) {
            $bindings['key'] = $keyBinding->getKey();
            $bindings['action'] = $keyBinding->getAction();
            $bindings['ctrl'] = $keyBinding->getCtrl();
            $bindings['alt'] = $keyBinding->getAlt();
            $bindings['shift'] = $keyBinding->getShift();

            $keyBindingString[] = $bindings;
        }

        try {
            return json_encode($keyBindingString, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ParseException(sprintf('Error parsing key bindings: %s', $e->getMessage()));
        }
    }
}
