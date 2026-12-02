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
 * The column a person wants unbound again, sent as the file spells it for the same reason a
 * confirm is.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreLabelLocaleMapForget',
    title: 'Classification Store Label Locale Map Forget',
    required: ['sourceColumn'],
    type: 'object'
)]
final readonly class LabelLocaleMapForget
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
    ) {
        if (trim($this->sourceColumn) === '') {
            throw new InvalidArgumentException('Source column cannot be empty.');
        }
    }

    public function getSourceColumn(): string
    {
        return trim($this->sourceColumn);
    }
}
