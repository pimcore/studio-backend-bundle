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

use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

/**
 * What the import decided about one label column of the file, as fields rather than as a sentence:
 * the column as the file spells it, which of the three states it is in, the language a bound one
 * writes, and the readings a proposal offers for an ambiguous one.
 *
 * `bound` is the only state the import writes. Inference proposes a reading and never binds one, so
 * a column with a single candidate is `ambiguous` like any other, and skipped with it.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreConfigurationImportReportLabelColumn',
    title: 'Classification Store Configuration Import Report Label Column',
    required: ['sourceColumn', 'state', 'proposals'],
    type: 'object'
)]
final readonly class ImportReportLabelColumn
{
    public const string STATE_BOUND = 'bound';

    public const string STATE_AMBIGUOUS = 'ambiguous';

    public const string STATE_UNMAPPED = 'unmapped';

    /**
     * @param list<ImportReportLabelProposal> $proposals
     */
    public function __construct(
        #[Property(
            description: 'The label column as the file spells it, which is the form a confirmation is sent in',
            type: 'string',
            example: 'DESCRIPTION_DE'
        )]
        private string $sourceColumn,
        #[Property(
            description: 'What the store\'s confirmed locale map made of the column; only a bound one is written',
            type: 'string',
            enum: ['bound', 'ambiguous', 'unmapped'],
            example: 'bound'
        )]
        private string $state,
        #[Property(
            description: 'The language a bound column is written into, and null for every column nothing confirms',
            type: 'string',
            example: 'de',
            nullable: true
        )]
        private ?string $language = null,
        #[Property(
            description: 'The readings proposed for an ambiguous column; empty for a bound or an unmapped one,'
                . ' and never in effect',
            type: 'array',
            items: new Items(ref: ImportReportLabelProposal::class)
        )]
        private array $proposals = [],
    ) {
    }

    public function getSourceColumn(): string
    {
        return $this->sourceColumn;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    /**
     * @return list<ImportReportLabelProposal>
     */
    public function getProposals(): array
    {
        return $this->proposals;
    }
}
