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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\EntityLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelsUpdate;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;

/**
 * The authoring side of classification store labels: what one entity has stored in each language,
 * and the writes that change it.
 *
 * @internal
 */
interface LabelServiceInterface
{
    /**
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws DatabaseException
     */
    public function getLabels(string $entityType, int $entityId): EntityLabels;

    /**
     * Applies every language of the body as one unit of work and hands back what the entity
     * carries afterwards, so the dialog that sent it needs no second read.
     *
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws DatabaseException
     * @throws ElementSavingFailedException
     */
    public function updateLabels(string $entityType, int $entityId, LabelsUpdate $parameters): EntityLabels;

    /**
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws ElementSavingFailedException
     */
    public function deleteLabel(string $entityType, int $entityId, string $language): void;
}
