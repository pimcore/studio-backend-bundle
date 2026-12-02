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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use function trim;

/**
 * A person's decision that one column of the file carries one language. The column is sent as the
 * file spells it; the canonical form it is held under is the server's to derive.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreLabelLocaleMapConfirm',
    title: 'Classification Store Label Locale Map Confirm',
    required: ['sourceColumn', 'language'],
    type: 'object'
)]
final readonly class LabelLocaleMapConfirm
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        #[Property(
            description: 'The label column as the file spells it; never its canonical form',
            type: 'string',
            example: 'DESCRIPTION_DE'
        )]
        private string $sourceColumn,
        #[Property(
            description: 'Language the column is read as, stored verbatim;'
                . ' it need not be one the installation has enabled yet',
            type: 'string',
            example: 'de'
        )]
        private string $language,
    ) {
        if (trim($this->sourceColumn) === '') {
            throw new InvalidArgumentException('Source column cannot be empty.');
        }

        if (trim($this->language) === '') {
            throw new InvalidArgumentException('Language cannot be empty.');
        }
    }

    public function getSourceColumn(): string
    {
        return trim($this->sourceColumn);
    }

    public function getLanguage(): string
    {
        return trim($this->language);
    }
}
