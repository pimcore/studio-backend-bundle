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

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreLabelDetail',
    title: 'Classification Store Label Detail',
    required: ['language', 'title', 'description'],
    type: 'object'
)]
final readonly class LabelDetail
{
    public function __construct(
        #[Property(description: 'Language the texts are written in', type: 'string', example: 'de')]
        private string $language,
        #[Property(
            description: 'Title stored for this language; null where none is stored',
            type: 'string',
            example: 'Gewicht',
            nullable: true
        )]
        private ?string $title = null,
        #[Property(
            description: 'Description stored for this language; null where none is stored',
            type: 'string',
            example: 'Das Gewicht in Kilogramm',
            nullable: true
        )]
        private ?string $description = null,
    ) {
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }
}
