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

use Pimcore\Model\UserInterface;

/**
 * @internal
 */
interface ActingUserServiceInterface
{
    /**
     * Runs $callback with $user as the current Pimcore user, as in a Studio API request of that user, and restores the
     * previous security token afterwards, also when $callback throws. Used in messenger workers, which have neither a
     * request nor a token, so that event listeners can resolve the user who started the job.
     *
     * @template T
     *
     * @param-immediately-invoked-callable $callback
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function runAsUser(UserInterface $user, callable $callback): mixed;
}
