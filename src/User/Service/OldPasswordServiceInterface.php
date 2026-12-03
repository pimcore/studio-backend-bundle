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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NoRequestException;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdatePasswordParameter;
use Pimcore\Model\UserInterface;

/**
 * Rules for the old (current) password of the own account. Everybody needs it to change the own password or email,
 * administrators and user managers included. A session opened by a login token (password reset, invitation or login
 * link) may set the password of that user once without it; an email change needs it there too.
 *
 * @internal
 */
interface OldPasswordServiceInterface
{
    /**
     * Checks a sent old password. Without one, the change of the own password is refused unless the session was opened
     * by a login token.
     *
     * @throws InvalidArgumentException|NoRequestException
     */
    public function validate(UpdatePasswordParameter $parameter, UserInterface $user): void;

    /**
     * Checks the current password for a change of the own email. Without the correct one the change is refused.
     *
     * @throws InvalidArgumentException
     */
    public function validateEmailChange(?string $oldPassword): void;

    /**
     * Remembers in the session that it was opened by a login token of this user.
     *
     * @throws NoRequestException
     */
    public function markTokenLogin(int $userId): void;

    /**
     * Ends what the token login allowed, once the own password has been changed.
     *
     * @throws NoRequestException
     */
    public function passwordChanged(UserInterface $user): void;
}
