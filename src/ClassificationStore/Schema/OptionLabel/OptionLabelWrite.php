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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use function trim;

/**
 * The label of one option of one key in one language, as a client writes it.
 *
 * The option is addressed by the `value` it writes onto the object, never by the authored label
 * or by its position: the label is the thing being replaced and the order is editorial.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreOptionLabelWrite',
    title: 'Classification Store Option Label Write',
    required: ['optionValue', 'language'],
    type: 'object'
)]
final readonly class OptionLabelWrite
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        #[Property(
            description: 'Value of the option the label belongs to, as the key\'s definition spells it',
            type: 'string',
            example: 'stainless_steel'
        )]
        private string $optionValue,
        #[Property(
            description: 'Language the label is written in, stored as given;'
                . ' it need not be one the installation has enabled yet',
            type: 'string',
            example: 'de'
        )]
        private string $language,
        #[Property(
            description: 'Label to store; null or empty removes the stored label and falls back again',
            type: 'string',
            example: 'Edelstahl',
            nullable: true
        )]
        private ?string $label = null,
    ) {
        if (trim($this->optionValue) === '') {
            throw new InvalidArgumentException('Option value cannot be empty.');
        }

        if (trim($this->language) === '') {
            throw new InvalidArgumentException('Language cannot be empty.');
        }
    }

    /**
     * Untrimmed: the value is an address into the key's own option list, and a list may spell one
     * with surrounding space. Only its emptiness is judged above, on a trimmed copy.
     */
    public function getOptionValue(): string
    {
        return $this->optionValue;
    }

    public function getLanguage(): string
    {
        return trim($this->language);
    }

    /**
     * Whitespace is not a translation, and an empty string the resolver skips would be a stored
     * row that reads as one.
     */
    public function getLabel(): ?string
    {
        if ($this->label === null) {
            return null;
        }

        $trimmed = trim($this->label);

        return $trimmed === '' ? null : $trimmed;
    }
}
