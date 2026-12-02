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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Symfony\Component\Validator\Constraints as Assert;
use function sprintf;

/**
 * Bulk by design, the way {@see \Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelsUpdate}
 * is: the authoring dialog shows every option of one key in every language at once and saves them
 * in one request. A pair the body does not name is left as it stands, so a client that renders a
 * subset cannot clear what it never showed.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreOptionLabelsUpdate',
    title: 'Classification Store Option Labels Update',
    required: ['optionLabels'],
    type: 'object'
)]
final readonly class OptionLabelsUpdate
{
    /**
     * @param OptionLabelWrite[] $optionLabels
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        #[Assert\Valid]
        #[Property(
            description: 'One entry per option and language to write;'
                . ' an entry whose label is empty removes that row',
            type: 'array',
            items: new Items(ref: OptionLabelWrite::class)
        )]
        private array $optionLabels = [],
    ) {
        $seen = [];

        foreach ($this->optionLabels as $optionLabel) {
            $address = $optionLabel->getOptionValue() . "\0" . $optionLabel->getLanguage();

            // two entries for one pair would let the order of the body decide what is stored
            if (isset($seen[$address])) {
                throw new InvalidArgumentException(sprintf(
                    'Option "%s" is named more than once in language "%s".',
                    $optionLabel->getOptionValue(),
                    $optionLabel->getLanguage()
                ));
            }

            $seen[$address] = true;
        }
    }

    /**
     * @return OptionLabelWrite[]
     */
    public function getOptionLabels(): array
    {
        return $this->optionLabels;
    }
}
