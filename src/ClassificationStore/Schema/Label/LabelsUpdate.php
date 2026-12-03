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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Symfony\Component\Validator\Constraints as Assert;
use function sprintf;

/**
 * Bulk by design: the authoring dialog shows every language of one entity at once and saves them
 * in one request. A language the body does not name is left as it stands, so a client that renders
 * a subset cannot clear what it never showed.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreLabelsUpdate',
    title: 'Classification Store Labels Update',
    required: ['labels'],
    type: 'object'
)]
final readonly class LabelsUpdate
{
    /**
     * @param LabelWrite[] $labels
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        #[Assert\Valid]
        #[Property(
            description: 'One entry per language to write; an entry with neither title nor'
                . ' description removes that language',
            type: 'array',
            items: new Items(ref: LabelWrite::class)
        )]
        private array $labels = [],
    ) {
        $seen = [];

        foreach ($this->labels as $label) {
            $language = $label->getLanguage();

            // two entries for one language would let the order of the body decide what is stored
            if (isset($seen[$language])) {
                throw new InvalidArgumentException(
                    sprintf('Language "%s" is named more than once.', $language)
                );
            }

            $seen[$language] = true;
        }
    }

    /**
     * @return LabelWrite[]
     */
    public function getLabels(): array
    {
        return $this->labels;
    }
}
