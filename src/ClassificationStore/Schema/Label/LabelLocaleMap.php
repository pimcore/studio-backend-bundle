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
 * Everything one store has confirmed about its imported label columns, which is what a confirm
 * hands back so the dialog that sent it needs no second read.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreLabelLocaleMap',
    title: 'Classification Store Label Locale Map',
    required: ['storeId', 'entries'],
    type: 'object'
)]
final readonly class LabelLocaleMap
{
    /**
     * @param LabelLocaleMapEntry[] $entries
     */
    public function __construct(
        #[Property(description: 'ID of the store the map belongs to', type: 'integer', example: 1)]
        private int $storeId,
        #[Property(
            description: 'One entry per confirmed label column, ordered by canonical column;'
                . ' a column nothing confirms is left out',
            type: 'array',
            items: new Items(ref: LabelLocaleMapEntry::class)
        )]
        private array $entries = [],
    ) {
    }

    public function getStoreId(): int
    {
        return $this->storeId;
    }

    /**
     * @return LabelLocaleMapEntry[]
     */
    public function getEntries(): array
    {
        return $this->entries;
    }
}
