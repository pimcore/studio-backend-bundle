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

namespace Pimcore\Bundle\StudioBackendBundle\Security\Service;

use Pimcore\Model\UserInterface;

/**
 * @internal
 */
interface LocalizedFieldViewPermissionServiceInterface
{
    /**
     * Languages of localized fields the user may view in every data object workspace a query can reach.
     *
     * @return string[]|null null if the user is not restricted to any languages
     */
    public function getAllowedLanguages(UserInterface $user): ?array;

    /**
     * @return string[]
     */
    public function getValidLanguages(): array;
}
