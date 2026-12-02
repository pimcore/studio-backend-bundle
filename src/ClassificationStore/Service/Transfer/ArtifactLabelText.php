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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

/**
 * One language of one entry, and the translated title and description it carries there - the same
 * value both directions use: import reads it out of the reserved metadata pairs, export writes it
 * back into them.
 *
 * @internal
 */
final readonly class ArtifactLabelText
{
    public function __construct(
        private string $language,
        private ?string $title,
        private ?string $description,
    ) {
    }

    /**
     * The locale exactly as the file spells it, which is what the label row is written under.
     */
    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }
}
