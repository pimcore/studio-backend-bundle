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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\User\Messenger;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DomainConfigurationException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\SendMailException;
use Pimcore\Bundle\StudioBackendBundle\User\Messenger\ResetPasswordMailHandler;
use Pimcore\Bundle\StudioBackendBundle\User\Messenger\ResetPasswordMailMessage;
use Pimcore\Bundle\StudioBackendBundle\User\Service\MailServiceInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * @internal
 */
final class ResetPasswordMailHandlerTest extends Unit
{
    private const string URL = 'https://mysite.com/reset-password/';

    /**
     * @var list<array{0: string, 1: string}>
     */
    private array $sent = [];

    /**
     * @var list<array{0: string, 1: array}>
     */
    private array $logged = [];

    public function testTheMailIsSentWithAFreshTokenAndTheLink(): void
    {
        $this->createHandler($this->createUser())(new ResetPasswordMailMessage('testuser', self::URL));

        $this->assertSame([['test-token-123', self::URL . '?token=test-token-123']], $this->sent);
        $this->assertSame([], $this->logged);
    }

    /**
     * @dataProvider unmailableUsers
     */
    public function testAUserThatCannotBeMailedIsLoggedAndGetsNoToken(?User $user, string $error): void
    {
        $tokens = 0;
        $handler = $this->createHandler($user, tokens: $tokens);

        $handler(new ResetPasswordMailMessage('testuser', self::URL));

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $tokens);
        $this->assertSame([['Reset password failed', ['error' => $error]]], $this->logged);
    }

    public static function unmailableUsers(): array
    {
        $user = static fn (?string $email, bool $active, ?string $password): User => (new User())
            ->setName('testuser')
            ->setEmail($email)
            ->setActive($active)
            ->setPassword($password);

        return [
            'unknown' => [null, 'user_unknown'],
            'inactive' => [$user('test@example.com', false, 'hash'), 'user_inactive'],
            'no email' => [$user(null, true, 'hash'), 'user_no_email_address'],
            'malformed email' => [$user('not-an-email', true, 'hash'), 'user_no_email_address'],
            'no password' => [$user('test@example.com', true, null), 'user_no_password'],
        ];
    }

    public function testAFailedMailIsLoggedWithItsCauseAndDoesNotEscape(): void
    {
        $exception = new SendMailException(new RuntimeException('SMTP connection refused'));
        $handler = $this->createHandler($this->createUser(), mailError: $exception);

        $handler(new ResetPasswordMailMessage('testuser', self::URL));

        $this->assertSame(
            [['Error sending password recovery email', ['error' => 'SMTP connection refused']]],
            $this->logged
        );
    }

    public function testAMissingMainDomainIsLoggedAndDoesNotEscape(): void
    {
        $handler = $this->createHandler($this->createUser(), mailError: new DomainConfigurationException());

        $handler(new ResetPasswordMailMessage('testuser', self::URL));

        $this->assertCount(1, $this->logged);
        $this->assertSame('Error sending password recovery email', $this->logged[0][0]);
    }

    private function createUser(): User
    {
        return (new User())
            ->setName('testuser')
            ->setEmail('test@example.com')
            ->setActive(true)
            ->setPassword('hashed-password');
    }

    private function createHandler(
        ?User $user,
        ?Throwable $mailError = null,
        int &$tokens = 0,
    ): ResetPasswordMailHandler {
        return new ResetPasswordMailHandler(
            $this->makeEmpty(AuthenticationResolverInterface::class, [
                'generateTokenByUser' => static function () use (&$tokens): string {
                    ++$tokens;

                    return 'test-token-123';
                },
            ]),
            $this->makeEmpty(LoggerInterface::class, [
                'error' => function (string $message, array $context = []): void {
                    $this->logged[] = [$message, $context];
                },
            ]),
            $this->makeEmpty(MailServiceInterface::class, [
                'sendResetPasswordMail' => function (
                    UserInterface $user,
                    string $token,
                    ?string $loginUrl = null
                ) use ($mailError): void {
                    if ($mailError !== null) {
                        throw $mailError;
                    }

                    $this->sent[] = [$token, (string) $loginUrl];
                },
            ]),
            $this->makeEmpty(UserResolverInterface::class, [
                'getByName' => $user,
            ]),
        );
    }
}
