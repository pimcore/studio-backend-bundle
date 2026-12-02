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
 * The label of one entity in one language, as a client writes it.
 *
 * @internal
 */
#[Schema(
    schema: 'ClassificationStoreLabelWrite',
    title: 'Classification Store Label Write',
    required: ['language'],
    type: 'object'
)]
final readonly class LabelWrite
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        #[Property(
            description: 'Language the texts are written in, stored as given;'
                . ' it need not be one the installation has enabled yet',
            type: 'string',
            example: 'de'
        )]
        private string $language,
        #[Property(
            description: 'Title to store; null or empty removes the stored title and falls back again',
            type: 'string',
            example: 'Gewicht',
            nullable: true
        )]
        private ?string $title = null,
        #[Property(
            description: 'Description to store; null or empty removes the stored description',
            type: 'string',
            example: 'Das Gewicht in Kilogramm',
            nullable: true
        )]
        private ?string $description = null,
    ) {
        if (trim($this->language) === '') {
            throw new InvalidArgumentException('Language cannot be empty.');
        }
    }

    public function getLanguage(): string
    {
        return trim($this->language);
    }

    public function getTitle(): ?string
    {
        return self::textOrNull($this->title);
    }

    public function getDescription(): ?string
    {
        return self::textOrNull($this->description);
    }

    /**
     * Whitespace is not a translation, and an empty string the resolver skips would be a stored
     * row that reads as one.
     */
    private static function textOrNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
