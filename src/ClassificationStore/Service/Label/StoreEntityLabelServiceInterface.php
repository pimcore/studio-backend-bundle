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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreEntityLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreEntityLabelsParameters;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;

/**
 * The labels of one page of one entity kind, which is the read behind a language-column grid.
 *
 * @internal
 */
interface StoreEntityLabelServiceInterface
{
    /**
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws DatabaseException
     */
    public function getEntityLabels(
        int $storeId,
        string $entityType,
        StoreEntityLabelsParameters $parameters,
    ): StoreEntityLabels;
}
