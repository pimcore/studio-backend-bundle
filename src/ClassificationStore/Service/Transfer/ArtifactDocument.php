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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;

/**
 * A parsed store configuration artifact: the store entry, and every section keyed by what matches
 * an entry to a row - the identifier for an entity, the identifier pair for a relation.
 *
 * @internal
 */
final readonly class ArtifactDocument
{
    /**
     * @param array<string, array<string, array<string, mixed>>> $sections
     * @param list<string> $labelColumns
     * @param array<string, mixed> $storeEntry
     */
    public function __construct(
        private string $storeIdentifier,
        private string $storeName,
        private ?string $storeDescription,
        private array $sections,
        private array $labelColumns = [],
        private array $storeEntry = [],
    ) {
    }

    /**
     * The store entry as the file writes it; the one level with no section, so its labels live here.
     *
     * @return array<string, mixed>
     */
    public function getStoreEntry(): array
    {
        return $this->storeEntry;
    }

    /**
     * Every label column the file uses, in the order it first uses one.
     *
     * @return list<string>
     */
    public function getLabelColumns(): array
    {
        return $this->labelColumns;
    }

    public function getStoreIdentifier(): string
    {
        return $this->storeIdentifier;
    }

    public function getStoreName(): string
    {
        return $this->storeName;
    }

    public function getStoreDescription(): ?string
    {
        return $this->storeDescription;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getEntries(ArtifactSection $section): array
    {
        return $this->sections[$section->value] ?? [];
    }
}
