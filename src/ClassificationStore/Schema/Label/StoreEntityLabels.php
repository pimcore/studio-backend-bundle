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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label;

use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * The labels of one page of one entity kind, which is what a language-column grid reads instead of
 * asking per row.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreStoreEntityLabels',
    title: 'Classification Store Labels Of Several Entities',
    required: ['storeId', 'entityType', 'items'],
    type: 'object'
)]
final readonly class StoreEntityLabels
{
    /**
     * @param EntityLabels[] $items
     */
    public function __construct(
        #[Property(description: 'ID of the store the entities belong to', type: 'integer', example: 1)]
        private int $storeId,
        #[Property(description: 'Kind of entity the labels address', type: 'string', example: 'key')]
        private string $entityType,
        #[Property(
            description: 'One entry per entity that was asked for and belongs to this store, in the'
                . ' order of their ids; an entity carrying no label is answered with an empty list',
            type: 'array',
            items: new Items(ref: EntityLabels::class)
        )]
        private array $items = [],
    ) {
    }

    public function getStoreId(): int
    {
        return $this->storeId;
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    /**
     * @return EntityLabels[]
     */
    public function getItems(): array
    {
        return $this->items;
    }
}
