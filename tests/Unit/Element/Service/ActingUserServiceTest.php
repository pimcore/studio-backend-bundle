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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Element\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ActingUserService;
use Pimcore\Http\RequestHelper;
use Pimcore\Model\User;
use Pimcore\Security\User\TokenStorageUserResolver;
use Pimcore\Security\User\User as SecurityUser;
use Pimcore\Security\User\UserLoader;
use RuntimeException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * @internal
 */
final class ActingUserServiceTest extends Unit
{
    private TokenStorage $tokenStorage;

    private TokenStorageUserResolver $userResolver;

    private UserLoader $userLoader;

    private ActingUserService $service;

    protected function _before(): void
    {
        $this->tokenStorage = new TokenStorage();
        $this->userResolver = new TokenStorageUserResolver($this->tokenStorage);
        $this->userLoader = new UserLoader(
            $this->userResolver,
            new RequestHelper(new RequestStack(), new RequestContext())
        );
        $this->service = new ActingUserService($this->tokenStorage, $this->userLoader);
    }

    public function testListenersResolveUserWithoutRequest(): void
    {
        $user = $this->createUser(5, 'first');

        $this->assertSame([$user, $user], $this->service->runAsUser($user, $this->resolveUsers(...)));
        $this->assertNull($this->tokenStorage->getToken());
    }

    public function testNextJobOfTheSameWorkerSeesItsOwnUser(): void
    {
        $first = $this->createUser(5, 'first');
        $second = $this->createUser(6, 'second');

        $this->service->runAsUser($first, $this->resolveUsers(...));

        $this->assertSame([$second, $second], $this->service->runAsUser($second, $this->resolveUsers(...)));
    }

    public function testRestoresPreviousTokenWhenCallbackThrows(): void
    {
        $previousToken = new UsernamePasswordToken(new SecurityUser($this->createUser(7, 'previous')), 'test');
        $this->tokenStorage->setToken($previousToken);

        try {
            $this->service->runAsUser($this->createUser(5, 'first'), static function (): void {
                throw new RuntimeException('save failed');
            });
            $this->fail('The exception of the callback must not be swallowed');
        } catch (RuntimeException $exception) {
            $this->assertSame('save failed', $exception->getMessage());
        }

        $this->assertSame($previousToken, $this->tokenStorage->getToken());
    }

    /**
     * @return array{?User, ?User}
     */
    private function resolveUsers(): array
    {
        return [$this->userResolver->getUser(), $this->userLoader->getUser()];
    }

    private function createUser(int $id, string $name): User
    {
        $user = new User();
        $user->setId($id);
        $user->setName($name);

        return $user;
    }
}
