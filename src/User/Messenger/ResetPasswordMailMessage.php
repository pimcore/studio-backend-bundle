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

/**
 * A request for a password reset mail, as the anonymous reset-password endpoint received it.
 * It carries no token: the handler looks the user up and generates it, so no login credential
 * is ever written to the message transport. Scalars only, it rides the pimcore_core transport.
 *
 * @internal
 */
final readonly class ResetPasswordMailMessage
{
    public function __construct(
        private string $username,
        private string $resetPasswordUrl,
    ) {
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getResetPasswordUrl(): string
    {
        return $this->resetPasswordUrl;
    }
}
