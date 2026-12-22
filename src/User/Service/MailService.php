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

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DomainConfigurationException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\SendMailException;
use Pimcore\Bundle\StudioBackendBundle\Setting\Provider\SettingsProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Event\LostPasswordEvent;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use function sprintf;

/**
 * @internal
 */
final readonly class MailService implements MailServiceInterface
{
    private const string RESET_MAIL_TEXT = 'Login to pimcore and change your password using the following link. ' .
        "This temporary login link will expire in 24 hours: \r\n\r\n%s";

    private string $domain;

    public function __construct(
        private SettingsProviderInterface $systemSettingsProvider,
        private RouterInterface $router,
        private EventDispatcherInterface $eventDispatcher,
        private ToolResolverInterface $toolResolver,
        private string $fromEmail,
    ) {
        $settings = $this->systemSettingsProvider->getSettings();
        $this->domain = $settings['main_domain'];
    }

    /**
     * @throws DomainConfigurationException|SendMailException
     */
    public function sendResetPasswordMail(UserInterface $user, string $token, ?string $loginUrl = null): void
    {
        if (!$this->domain) {
            throw new DomainConfigurationException();
        }

        $context = $this->router->getContext();
        $context->setHost($this->domain);

        if ($loginUrl === null) {
            $loginUrl = $this->router->generate(
                'pimcore_admin_login',
                [
                    'token' => $token,
                    'reset' => 'true',
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            );
        }

        /** @var User $user */
        $event = new LostPasswordEvent($user, $loginUrl);
        $this->eventDispatcher->dispatch($event, LostPasswordEvent::EVENT_NAME);

        // only send mail if it wasn't prevented in the event
        if ($event->getSendMail()) {
            try {
                $mail = $this->toolResolver->getMail([$user->getEmail()], 'Pimcore lost password service');
                $mail->setIgnoreDebugMode(true);
                // The body holds a login credential (the reset link with its token), it must never reach email_log.
                $mail->disableLogging();
                $mail->addFrom($this->fromEmail);
                $mail->text(sprintf(self::RESET_MAIL_TEXT, $loginUrl));
                // The text holds a link the caller has a say in, it must never be compiled as a Twig template.
                $mail->sendWithoutRendering();
            } catch (Exception $exception) {
                throw new SendMailException($exception);
            }
        }
    }
}
