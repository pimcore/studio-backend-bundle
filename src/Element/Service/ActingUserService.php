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

namespace Pimcore\Bundle\StudioBackendBundle\Element\Service;

use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Security\User\UserLoader;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The user loader keeps its user until the messenger worker resets the services after the message. It is therefore set
 * explicitly for every call, so that a user kept from an earlier job is never used.
 *
 * @internal
 */
final readonly class ActingUserService implements ActingUserServiceInterface
{
    private const string FIREWALL_NAME = 'pimcore_studio';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private UserLoader $userLoader,
    ) {
    }

    public function runAsUser(UserInterface $user, callable $callback): mixed
    {
        if (!$user instanceof User) {
            return $callback();
        }

        $previousToken = $this->tokenStorage->getToken();
        $securityUser = new SecurityUser($user);
        $this->tokenStorage->setToken(
            new UsernamePasswordToken($securityUser, self::FIREWALL_NAME, $securityUser->getRoles())
        );
        $this->userLoader->setUser($user);

        try {
            return $callback();
        } finally {
            $this->tokenStorage->setToken($previousToken);
        }
    }
}
