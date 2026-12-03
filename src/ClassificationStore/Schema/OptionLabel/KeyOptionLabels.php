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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel;

use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * Every option label one key carries, which is what an authoring dialog opens on and what a write
 * hands back.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreKeyOptionLabels',
    title: 'Classification Store Key Option Labels',
    required: ['keyId', 'authorsOwnOptions', 'optionLabels'],
    type: 'object'
)]
final readonly class KeyOptionLabels
{
    /**
     * @param OptionLabelDetail[] $optionLabels
     */
    public function __construct(
        #[Property(description: 'ID of the key the option labels belong to', type: 'integer', example: 42)]
        private int $keyId,
        #[Property(
            description: 'Whether the option list is authored on the key; false for provider- or locale-backed lists',
            type: 'boolean',
            example: true
        )]
        private bool $authorsOwnOptions,
        #[Property(
            description: 'One entry per stored option/language pair, ordered by value then language',
            type: 'array',
            items: new Items(ref: OptionLabelDetail::class)
        )]
        private array $optionLabels = [],
    ) {
    }

    public function getKeyId(): int
    {
        return $this->keyId;
    }

    public function getAuthorsOwnOptions(): bool
    {
        return $this->authorsOwnOptions;
    }

    /**
     * @return OptionLabelDetail[]
     */
    public function getOptionLabels(): array
    {
        return $this->optionLabels;
    }
}
