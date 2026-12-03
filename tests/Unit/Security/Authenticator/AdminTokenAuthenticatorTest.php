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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * @internal
 */
final class AdminTokenAuthenticatorTest extends Unit
{
    public function testSuccessfulTokenLoginMarksTheSessionForTheUser(): void
    {
        $marked = [];
        $authenticator = new AdminTokenAuthenticator(
            $this->makeEmpty(OldPasswordServiceInterface::class, [
                'markTokenLogin' => static function (int $userId) use (&$marked): void {
                    $marked[] = $userId;
                },
            ])
        );

        $token = $this->makeEmpty(TokenInterface::class, [
            'getUser' => new User((new PimcoreUser())->setId(42)),
        ]);

        $this->assertNull($authenticator->onAuthenticationSuccess(new Request(), $token, 'studio'));
        $this->assertSame([42], $marked);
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
}
