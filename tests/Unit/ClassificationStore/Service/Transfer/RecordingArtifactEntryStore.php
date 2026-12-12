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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use function count;

/**
 * Another spill with a log of what was asked of it: every call, in order, in a log it shares with the
 * spills it opens. The one place a test can see that the spill exists before a transaction and is
 * gone after it, and how many lookups a walk issued.
 *
 * @internal
 */
final class RecordingArtifactEntryStore implements ArtifactEntryStoreInterface
{
    /**
     * @param list<string> $log
     */
    public function __construct(
        private readonly ArtifactEntryStoreInterface $inner,
        private array &$log,
    ) {
    }

    public function open(): ArtifactEntryStoreInterface
    {
        $this->log[] = 'spill.open';

        return new self($this->inner->open(), $this->log);
    }

    public function add(ArtifactSection $section, string $entryKey, ?string $name, array $entry): bool
    {
        $this->log[] = 'spill.add:' . $section->value;

        return $this->inner->add($section, $entryKey, $name, $entry);
    }

    public function flush(): bool
    {
        return $this->inner->flush();
    }

    public function clearSection(ArtifactSection $section): void
    {
        $this->log[] = 'spill.clearSection:' . $section->value;
        $this->inner->clearSection($section);
    }

    public function findByKeys(ArtifactSection $section, array $entryKeys): array
    {
        $this->log[] = 'spill.findByKeys:' . $section->value . ':' . count($entryKeys);

        return $this->inner->findByKeys($section, $entryKeys);
    }

    public function findByNames(ArtifactSection $section, array $names): array
    {
        $this->log[] = 'spill.findByNames:' . $section->value . ':' . count($names);

        return $this->inner->findByNames($section, $names);
    }

    public function claim(ArtifactSection $section, array $claims): void
    {
        $this->log[] = 'spill.claim:' . $section->value;
        $this->inner->claim($section, $claims);
    }

    public function remember(array $values): void
    {
        $this->log[] = 'spill.remember:' . count($values);
        $this->inner->remember($values);
    }

    public function recall(array $keys): array
    {
        $this->log[] = 'spill.recall:' . count($keys);

        return $this->inner->recall($keys);
    }

    public function entries(ArtifactSection $section): Generator
    {
        $this->log[] = 'spill.entries:' . $section->value;

        return $this->inner->entries($section);
    }

    public function unclaimed(ArtifactSection $section): Generator
    {
        $this->log[] = 'spill.unclaimed:' . $section->value;

        return $this->inner->unclaimed($section);
    }

    public function close(): void
    {
        $this->log[] = 'spill.close';
        $this->inner->close();
    }
}
