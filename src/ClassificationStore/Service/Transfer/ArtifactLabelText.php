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
 * One label column of the file, and the translated title and description it carries for one entry.
 *
 * @internal
 */
final readonly class ArtifactLabelText
{
    public function __construct(
        private string $sourceColumn,
        private ?string $title,
        private ?string $description,
    ) {
    }

    /**
     * The column exactly as the file spells it, which is what the map is asked with and reported.
     */
    public function getSourceColumn(): string
    {
        return $this->sourceColumn;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Whether the column says nothing about this entry, in which case no row is written.
     */
    public function isEmpty(): bool
    {
        return $this->title === null && $this->description === null;
    }
}
