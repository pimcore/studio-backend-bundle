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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_map;
use function is_array;
use function strval;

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

    /**
     * The label columns the entries of this document carry that {@see self::getLabelColumns()} does
     * not name, in the order they are first met.
     *
     * The declared list is what an apply binds, reports and writes labels by, and the entries carry
     * their labels regardless of it: a document whose two lists have come apart - one built by hand,
     * or one rebuilt by a transform that dropped the columns - writes none of those labels and, left
     * to itself, would say nothing about them either.
     *
     * @return list<string>
     */
    public function findUndeclaredLabelColumns(): array
    {
        $seen = array_flip($this->labelColumns);
        $undeclared = [];
        $levels = $this->sections;
        $levels[ArtifactSection::STORE->value] = [$this->storeEntry];

        foreach ($levels as $entries) {
            foreach ($entries as $entry) {
                foreach ($this->labelColumnsOf($entry) as $column) {
                    if (!array_key_exists($column, $seen)) {
                        $seen[$column] = true;
                        $undeclared[] = $column;
                    }
                }
            }
        }

        return $undeclared;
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

    /**
     * The columns one entry writes labels under; a numeric column name arrives as an integer key.
     *
     * @param array<string, mixed> $entry
     *
     * @return list<string>
     */
    private function labelColumnsOf(array $entry): array
    {
        $labels = $entry[ArtifactField::LABELS->value] ?? null;

        return is_array($labels) ? array_map(strval(...), array_keys($labels)) : [];
    }
}
