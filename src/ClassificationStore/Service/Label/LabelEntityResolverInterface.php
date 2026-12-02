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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;

/**
 * @internal
 */
interface LabelEntityResolverInterface
{
    /**
     * The entity type a path segment names.
     *
     * @throws InvalidArgumentException
     */
    public function resolveType(string $entityType): LabelEntityType;

    /**
     * The configuration a label addresses, so that a label cannot be written for an entity that
     * does not exist - the label table carries no foreign key and the model writes either way.
     *
     * @throws NotFoundException
     */
    public function resolveEntity(
        LabelEntityType $entityType,
        int $entityId
    ): StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig;
}
