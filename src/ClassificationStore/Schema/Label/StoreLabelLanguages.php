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
 * Every language one store already holds a label in, which is what a language picker opens on: the
 * editor offers what exists, and import is the only door an arbitrary locale comes through.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreStoreLabelLanguages',
    title: 'Classification Store Label Languages Of A Store',
    required: ['storeId', 'languages'],
    type: 'object'
)]
final readonly class StoreLabelLanguages
{
    /**
     * @param string[] $languages
     */
    public function __construct(
        #[Property(description: 'ID of the store the languages were read for', type: 'integer', example: 1)]
        private int $storeId,
        #[Property(
            description: 'Every language a label row of this store\'s collections, groups, sub groups'
                . ' or keys is stored in, each once and ordered by language; the store level itself'
                . ' carries no labels and is not read',
            type: 'array',
            items: new Items(type: 'string', example: 'de')
        )]
        private array $languages = [],
    ) {
    }

    public function getStoreId(): int
    {
        return $this->storeId;
    }

    /**
     * @return string[]
     */
    public function getLanguages(): array
    {
        return $this->languages;
    }
}
