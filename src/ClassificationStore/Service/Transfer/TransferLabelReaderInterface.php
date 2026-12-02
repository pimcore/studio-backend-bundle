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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * The read side of the two label tables, taken one chunk of rows at a time rather than one entity
 * at a time: an export walks its sections in chunks, and a read per entity would turn a store of
 * ETIM shape into tens of thousands of queries.
 *
 * @internal
 */
interface TransferLabelReaderInterface
{
    /**
     * The stored labels of the named entities, keyed by entity id and ordered by language.
     *
     * @param list<int> $entityIds
     *
     * @return array<int, list<ArtifactLabelText>>
     *
     * @throws DatabaseException
     */
    public function readEntityLabels(LabelEntityType $entityType, array $entityIds): array;

    /**
     * The stored option labels of the named keys, keyed by key id, then by option value, then by
     * language. A row whose label is null is left out: it says nothing to carry.
     *
     * @param list<int> $keyIds
     *
     * @return array<int, array<string, array<string, string>>>
     *
     * @throws DatabaseException
     */
    public function readOptionLabels(array $keyIds): array;
}
