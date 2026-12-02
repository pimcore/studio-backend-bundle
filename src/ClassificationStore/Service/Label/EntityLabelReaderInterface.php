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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelDetail;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * @internal
 */
interface EntityLabelReaderInterface
{
    /**
     * The labels of several entities of one kind, read in one statement.
     *
     * The read is driven from the store's own entities and the labels are reached through their
     * primary key, so an entity of another store is not answered and a grid of twenty rows costs
     * one round trip rather than twenty. An entity the store holds but no label addresses is
     * answered with an empty list, which is what a store with no labels at all answers for all of
     * its entities.
     *
     * @param int[] $entityIds
     *
     * @return array<int, LabelDetail[]> keyed by entity id, each list ordered by language
     *
     * @throws DatabaseException
     */
    public function getByEntities(int $storeId, LabelEntityType $entityType, array $entityIds): array;
}
