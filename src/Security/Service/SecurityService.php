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

use Pimcore\Bundle\GenericDataIndexBundle\Service\Permission\ElementPermissionServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\TwoFactor\PendingSessionCheckerInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Workflow\Manager;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use function sprintf;

/**
 * @internal
 */
final readonly class SecurityService implements SecurityServiceInterface
{
    public function __construct(
        private ElementPermissionServiceInterface $elementPermissionService,
        private AuthenticationResolverInterface $authenticationResolver,
        private TokenStorageInterface $tokenStorage,
        private Manager $workflowManager,
        private PendingSessionCheckerInterface $pendingSessionChecker,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @throws UserNotFoundException
     */
    public function getCurrentUser(): UserInterface
    {
        // 1. Try TokenStorage (populated by all firewall authenticators, including PAT)
        $token = $this->tokenStorage->getToken();
        // A login still waiting for its two-factor code already carries the user.
        if ($token instanceof TwoFactorTokenInterface) {
            throw new UserNotFoundException();
        }

        if ($token?->getUser() instanceof SecurityUser) {
            return $token->getUser()->getUser();
        }

        // 2. Fall back to session reading (legacy compatibility); core accepts a pending code there
        if ($this->isSessionCodePending()) {
            throw new UserNotFoundException();
        }

        $pimcoreUser = $this->authenticationResolver->authenticateSession();
        if ($pimcoreUser instanceof User) {
            return $pimcoreUser;
        }

        throw new UserNotFoundException();
    }

    public function isLoggedIn(): bool
    {
        try {
            $this->getCurrentUser();

            return true;
        } catch (UserNotFoundException) {
            return false;
        }
    }

    /**
     * @throws ForbiddenException
     */
    public function hasElementPermission(
        ElementInterface $element,
        UserInterface $user,
        string $permission
    ): void {
        $this->hasElementPermissions($element, $user, [$permission]);
    }

    /**
     * @throws ForbiddenException
     */
    public function hasElementModulePermission(
        ElementInterface $element,
        UserInterface $user
    ): void {
        $elementType = match (true) {
            $element instanceof Asset => ElementTypes::TYPE_ASSET,
            $element instanceof Document => ElementTypes::TYPE_DOCUMENT,
            $element instanceof AbstractObject => ElementTypes::TYPE_DATA_OBJECT,
            default => null,
        };

        $permission = $elementType === null ? null : ElementTypes::TYPE_TO_USER_PERMISSION[$elementType];

        if ($permission === null || !$user->isAllowed($permission)) {
            throw new ForbiddenException(
                sprintf('User does not have permission: %s', $permission ?? 'unknown element type')
            );
        }
    }

    /**
     * @throws ForbiddenException
     *
     * @param array<string> $permissions
     */
    public function hasElementPermissions(
        ElementInterface $element,
        UserInterface $user,
        array $permissions
    ): void {
        foreach ($permissions as $permission) {
            /** @var User $user
             *  Because of isAllowed method in the GDI
             * */
            if (!$this->elementPermissionService->isAllowed($permission, $element, $user)) {
                throw new ForbiddenException(
                    sprintf('You dont have %s permission', $permission)
                );
            }
        }

        // Workflow places can deny any element permission (save, rename, settings, ...), like core isAllowed().
        // Resolved once for all permissions: each resolution scans every workflow and its marking.
        $denied = $this->workflowManager->getDeniedActionsInWorkflow($element, $permissions);
        foreach ($permissions as $permission) {
            if ($denied[$permission] ?? false) {
                throw new ForbiddenException(
                    sprintf('You dont have %s permission', $permission)
                );
            }
        }
    }

    public function getSpecialDataObjectPermissions(
        DataObject $dataObject,
        UserInterface $user,
        string $permission
    ): array {
        /** @var User $user
         *  Because of isAllowed method in the GDI
         * */
        return $this->elementPermissionService->getSpecialPermissions(
            $dataObject,
            $user,
            $permission
        );
    }

    private function isSessionCodePending(): bool
    {
        $request = $this->requestStack->getMainRequest();

        return $request !== null && $this->pendingSessionChecker->isCodePending($request);
    }
}
