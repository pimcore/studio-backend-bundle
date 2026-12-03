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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Security\Authenticator;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\AccessDeniedException;
use Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\AdminTokenAuthenticator;
use Pimcore\Bundle\StudioBackendBundle\User\Service\OldPasswordServiceInterface;
use Pimcore\Model\User as PimcoreUser;
use Pimcore\Security\User\User;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\EventListener\SessionStrategyListener;
use Symfony\Component\Security\Http\Session\SessionAuthenticationStrategy;

/**
 * @internal
 */
final class AdminTokenAuthenticatorTest extends Unit
{
    public function testSuccessfulTokenLoginMarksTheSessionForTheUser(): void
    {
        $this->assertSame(42, $this->logIn(SessionAuthenticationStrategy::MIGRATE, true));
    }

    public function testMarkSurvivesTheInvalidateSessionStrategy(): void
    {
        $this->assertSame(42, $this->logIn(SessionAuthenticationStrategy::INVALIDATE, true));
    }

    public function testLoginOfAnotherAuthenticatorDoesNotMarkTheSession(): void
    {
        $this->assertNull($this->logIn(SessionAuthenticationStrategy::MIGRATE, false));
    }

    public function testSuccessWithoutPimcoreUserIsDenied(): void
    {
        $authenticator = new AdminTokenAuthenticator(
            $this->makeEmpty(OldPasswordServiceInterface::class)
        );

        $this->expectException(AccessDeniedException::class);
        $authenticator->onAuthenticationSuccess(
            new Request(),
            $this->makeEmpty(TokenInterface::class, ['getUser' => null]),
            'studio'
        );
    }

    /**
     * Runs the login in Symfony's order: success handler of the authenticator, then the LoginSuccessEvent listeners.
     */
    private function logIn(string $strategy, bool $withToken): ?int
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = new Request(cookies: [$session->getName() => $session->getId()]);
        $request->setSession($session);

        $authenticator = new AdminTokenAuthenticator(
            $this->makeEmpty(OldPasswordServiceInterface::class, [
                'markTokenLogin' => static function (int $userId) use ($session): void {
                    $session->set('mark', $userId);
                },
            ])
        );
        $token = $this->makeEmpty(TokenInterface::class, [
            'getUser' => new User((new PimcoreUser())->setId(42)),
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($authenticator);
        $dispatcher->addSubscriber(new SessionStrategyListener(new SessionAuthenticationStrategy($strategy)));

        if ($withToken) {
            $this->assertNull($authenticator->onAuthenticationSuccess($request, $token, 'studio'));
        }
        $dispatcher->dispatch(new LoginSuccessEvent(
            $authenticator,
            new SelfValidatingPassport(new UserBadge('user')),
            $token,
            $request,
            null,
            'studio'
        ));

        return $session->get('mark');
    }
}
