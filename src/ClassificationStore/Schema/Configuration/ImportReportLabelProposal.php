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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Configuration;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * One system language inference offers for a label column, and the reading that got there; `BE` is
 * Belarusian and Belgium, so the reading is reported beside the language. Nothing here is in effect.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreConfigurationImportReportLabelProposal',
    title: 'Classification Store Configuration Import Report Label Proposal',
    required: ['language', 'reading'],
    type: 'object'
)]
final readonly class ImportReportLabelProposal
{
    public function __construct(
        #[Property(
            description: 'The system language the column could mean; proposed, never confirmed',
            type: 'string',
            example: 'nl_BE'
        )]
        private string $language,
        #[Property(
            description: 'How the column was read to get there, one of "language subtag", "region code"'
                . ' and "language name"',
            type: 'string',
            example: 'region code'
        )]
        private string $reading,
    ) {
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getReading(): string
    {
        return $this->reading;
    }
}
