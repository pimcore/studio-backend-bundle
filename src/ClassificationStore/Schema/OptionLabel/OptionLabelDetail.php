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

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreOptionLabelDetail',
    title: 'Classification Store Option Label Detail',
    required: ['optionValue', 'language', 'label'],
    type: 'object'
)]
final readonly class OptionLabelDetail
{
    public function __construct(
        #[Property(description: 'Value of the option the label belongs to', type: 'string', example: 'stainless_steel')]
        private string $optionValue,
        #[Property(description: 'Language the label is written in', type: 'string', example: 'de')]
        private string $language,
        #[Property(
            description: 'Label stored for this option in this language; null where none is stored',
            type: 'string',
            example: 'Edelstahl',
            nullable: true
        )]
        private ?string $label = null,
    ) {
    }

    public function getOptionValue(): string
    {
        return $this->optionValue;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }
}
