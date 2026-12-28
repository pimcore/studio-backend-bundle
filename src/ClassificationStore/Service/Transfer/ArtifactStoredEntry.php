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
 * One entry as the spill hands it back: the key it is held under, the row that has claimed it - null
 * while nobody has - and the entry itself.
 *
 * @internal
 */
final readonly class ArtifactStoredEntry
{
    /**
     * @param array<string, mixed> $entry
     */
    public function __construct(
        private string $entryKey,
        private ?int $claimedBy,
        private array $entry,
    ) {
    }

    public function getEntryKey(): string
    {
        return $this->entryKey;
    }

    public function getClaimedBy(): ?int
    {
        return $this->claimedBy;
    }

    /**
     * @return array<string, mixed>
     */
    public function getEntry(): array
    {
        return $this->entry;
    }
}
