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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreLabelLanguages;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;

/**
 * What languages a store already holds labels in, which is the set a language picker may read from.
 *
 * @internal
 */
interface StoreLanguageServiceInterface
{
    /**
     * @throws NotFoundException
     * @throws DatabaseException
     */
    public function getStoreLanguages(int $storeId): StoreLabelLanguages;
}
