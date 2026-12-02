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
 * Every language one classification store entity carries a label in, which is what an authoring
 * dialog opens on and what a write hands back.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreEntityLabels',
    title: 'Classification Store Entity Labels',
    required: ['entityType', 'entityId', 'labels'],
    type: 'object'
)]
final readonly class EntityLabels
{
    /**
     * @param LabelDetail[] $labels
     */
    public function __construct(
        #[Property(description: 'Kind of entity the labels address', type: 'string', example: 'key')]
        private string $entityType,
        #[Property(description: 'ID of the entity the labels address', type: 'integer', example: 42)]
        private int $entityId,
        #[Property(
            description: 'One entry per language a label is stored in, ordered by language;'
                . ' a language with nothing stored is left out',
            type: 'array',
            items: new Items(ref: LabelDetail::class)
        )]
        private array $labels = [],
    ) {
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    public function getEntityId(): int
    {
        return $this->entityId;
    }

    /**
     * @return LabelDetail[]
     */
    public function getLabels(): array
    {
        return $this->labels;
    }
}
