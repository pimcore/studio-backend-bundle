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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Transfer;

use Generator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryStoreInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactStoredEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use function array_key_exists;
use function mb_strtolower;

/**
 * The spill held in arrays, for the Unit suite: the same contract as the temporary table, with the
 * entries in PHP. Never wired in production, where that is the 224 MB path the spill exists to remove.
 *
 * @internal
 */
final class InMemoryArtifactEntryStore implements ArtifactEntryStoreInterface
{
    /**
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $entries = [];

    /**
     * @var array<string, array<string, string>>
     */
    private array $firstByName = [];

    /**
     * @var array<string, array<string, int>>
     */
    private array $claimed = [];

    /**
     * @var array<string, string>
     */
    private array $ledger = [];

    private bool $closed = false;

    public function open(): ArtifactEntryStoreInterface
    {
        return new self();
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function add(ArtifactSection $section, string $entryKey, ?string $name, array $entry): bool
    {
        if (array_key_exists($entryKey, $this->entries[$section->value] ?? [])) {
            return false;
        }

        $this->entries[$section->value][$entryKey] = $entry;

        if ($name !== null) {
            $this->firstByName[$section->value][mb_strtolower($name)] ??= $entryKey;
        }

        return true;
    }

    public function flush(): bool
    {
        return true;
    }

    public function clearSection(ArtifactSection $section): void
    {
        unset($this->entries[$section->value], $this->firstByName[$section->value], $this->claimed[$section->value]);
    }

    public function findByKeys(ArtifactSection $section, array $entryKeys): array
    {
        $found = [];

        foreach ($entryKeys as $entryKey) {
            if (array_key_exists($entryKey, $this->entries[$section->value] ?? [])) {
                $found[$entryKey] = $this->hydrate($section, (string) $entryKey);
            }
        }

        return $found;
    }

    public function findByNames(ArtifactSection $section, array $names): array
    {
        $found = [];

        foreach ($names as $name) {
            $entryKey = $this->firstByName[$section->value][mb_strtolower($name)] ?? null;

            if ($entryKey !== null) {
                $found[$name] = $this->hydrate($section, (string) $entryKey);
            }
        }

        return $found;
    }

    public function claim(ArtifactSection $section, array $claims): void
    {
        foreach ($claims as $entryKey => $claimedBy) {
            $this->claimed[$section->value][$entryKey] = $claimedBy;
        }
    }

    public function remember(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->ledger[$key] = $value;
        }
    }

    public function recall(array $keys): array
    {
        $found = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $this->ledger)) {
                $found[$key] = $this->ledger[$key];
            }
        }

        return $found;
    }

    public function entries(ArtifactSection $section): Generator
    {
        foreach ($this->entries[$section->value] ?? [] as $entryKey => $entry) {
            yield (string) $entryKey => $entry;
        }
    }

    public function unclaimed(ArtifactSection $section): Generator
    {
        foreach ($this->entries[$section->value] ?? [] as $entryKey => $entry) {
            if (!array_key_exists($entryKey, $this->claimed[$section->value] ?? [])) {
                yield (string) $entryKey => $entry;
            }
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }

    private function hydrate(ArtifactSection $section, string $entryKey): ArtifactStoredEntry
    {
        return new ArtifactStoredEntry(
            $entryKey,
            $this->claimed[$section->value][$entryKey] ?? null,
            $this->entries[$section->value][$entryKey]
        );
    }
}
