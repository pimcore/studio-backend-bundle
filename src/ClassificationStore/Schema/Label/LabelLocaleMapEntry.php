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
 * One confirmed binding of the store: the form an import looks a label column up under, and the
 * language that column is then read as.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreLabelLocaleMapEntry',
    title: 'Classification Store Label Locale Map Entry',
    required: ['canonicalColumn', 'language'],
    type: 'object'
)]
final readonly class LabelLocaleMapEntry
{
    public function __construct(
        #[Property(
            description: 'The canonical form of the confirmed source column, derived by the server;'
                . ' every spelling of the same column reaches this one entry',
            type: 'string',
            example: 'description_de'
        )]
        private string $canonicalColumn,
        #[Property(
            description: 'Language the column is read as, stored as it was confirmed',
            type: 'string',
            example: 'de'
        )]
        private string $language,
    ) {
    }

    public function getCanonicalColumn(): string
    {
        return $this->canonicalColumn;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }
}
