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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DomainConfigurationException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\RateLimitException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\SendMailException;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\ResetPassword;

/**
 * @internal
 */
interface UserLoginServiceInterface
{
    /**
     * Validates the URL and queues the reset mail. The answer is the same for every username: whether the
     * account exists is only known to the handler, which logs what it cannot do.
     *
     * @throws InvalidArgumentException|RateLimitException
     */
    public function resetPassword(ResetPassword $resetPassword): void;

    /**
     * @throws ForbiddenException|NotFoundException
     */
    public function getLoginTokenUrl(int $id): string;

    /**
     * Sends a one time login link to the user, so they can set their own password.
     *
     * @throws DomainConfigurationException|ForbiddenException|InvalidArgumentException|NotFoundException
     * @throws SendMailException
     */
    public function sendInvitation(int $id): void;
}
