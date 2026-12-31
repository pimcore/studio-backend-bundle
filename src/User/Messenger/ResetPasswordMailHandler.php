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

namespace Pimcore\Bundle\StudioBackendBundle\User\Messenger;

use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\Authentication\AuthenticationResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DomainConfigurationException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\SendMailException;
use Pimcore\Bundle\StudioBackendBundle\User\Service\MailServiceInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use function is_string;

/**
 * Sends the password reset mail on the pimcore_core worker, outside the anonymous request, so the
 * answer of the endpoint does not depend on the account. A user that cannot be mailed and a mail that
 * cannot be sent are logged and end the message: neither is ever reported back to the caller.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class ResetPasswordMailHandler
{
    public function __construct(
        private AuthenticationResolverInterface $authenticationResolver,
        private LoggerInterface $pimcoreLogger,
        private MailServiceInterface $mailService,
        private UserResolverInterface $userResolver,
    ) {
    }

    public function __invoke(ResetPasswordMailMessage $message): void
    {
        $user = $this->userResolver->getByName($message->getUsername());

        $error = $this->getUserError($user);
        if ($error !== null) {
            $this->pimcoreLogger->error('Reset password failed', ['error' => $error]);

            return;
        }

        /** @var User $user */
        $token = $this->authenticationResolver->generateTokenByUser($user);
        $loginUrl = $message->getResetPasswordUrl() . '?token=' . $token;

        try {
            $this->mailService->sendResetPasswordMail($user, $token, $loginUrl);
        } catch (DomainConfigurationException|SendMailException $exception) {
            $this->pimcoreLogger->error(
                'Error sending password recovery email',
                ['error' => $exception->getPrevious()?->getMessage() ?? $exception->getMessage()]
            );
        }
    }

    private function getUserError(?UserInterface $user): ?string
    {
        if (!$user) {
            return 'user_unknown';
        }

        $email = $user->getEmail();
        if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'user_no_email_address';
        }

        if (!$user->isActive()) {
            return 'user_inactive';
        }

        if (!$user->getPassword()) {
            return 'user_no_password';
        }

        return null;
    }
}
