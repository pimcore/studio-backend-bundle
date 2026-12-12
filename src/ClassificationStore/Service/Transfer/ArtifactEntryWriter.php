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

use Closure;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use function array_map;
use function count;
use function is_string;

/**
 * Takes the rows of a level against the entries of its section, and hands each pair to the writer
 * of its kind: {@see ArtifactNamedEntityWriterInterface} for sub groups, collections and groups,
 * {@see ArtifactKeyWriterInterface} for keys, and the relation writer
 * ({@see ArtifactRelationWriterInterface}) for the two join sections, which are written from a
 * resolved pair of endpoint identifiers rather than from a walked row of one level.
 *
 * @internal
 */
final readonly class ArtifactEntryWriter implements ArtifactEntryWriterInterface
{
    /**
     * How many of the entries no row matched are written between two reads of the ledger.
     */
    private const int REMAINDER_CHUNK = 200;

    public function __construct(
        private ArtifactTargetMatcherInterface $matcher,
        private ApplyDiagnosticsInterface $diagnostics,
        private ArtifactRelationWriterInterface $relationWriter,
        private ArtifactNamedEntityWriterInterface $namedEntityWriter,
        private ArtifactKeyWriterInterface $keyWriter,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function reconcileNamedEntities(
        ApplyContext $context,
        ArtifactSection $section,
        ArtifactDocument $document,
        Closure $walk,
        Closure $save,
    ): void {
        $walks = [];

        // the rows that own an identifier before the rows a name may adopt, which is what
        // ArtifactTargetMatcherInterface::IDENTIFIER_PHASES is for
        foreach (ArtifactTargetMatcherInterface::IDENTIFIER_PHASES as $withIdentifier) {
            $walks[] = static fn (int $afterId, int $limit): array => $walk($withIdentifier, $afterId, $limit);
        }

        $this->reconcileWalkedTargets(
            $context,
            $section,
            $document->getEntryStore(),
            $walks,
            function (
                SubGroupConfig|CollectionConfig|GroupConfig|null $target,
                array $entry,
            ) use ($context, $section, $save): void {
                $this->namedEntityWriter->write($context, $section, $target, $entry, $save);
            }
        );
    }

    /**
     * {@inheritdoc}
     *
     * A chunk of rows is matched against the spill with one lookup, so the claims the chunk's own
     * rows make are kept in `$claims` and read over what the lookup found: a claim made by one row
     * has to be seen by the next row of the same chunk, and it is only written to the spill - and so
     * only seen by the lookups that follow - when the chunk is done.
     */
    public function reconcileWalkedTargets(
        ApplyContext $context,
        ArtifactSection $section,
        ArtifactEntryStoreInterface $entries,
        array $walks,
        Closure $write,
    ): void {
        $reportUnmatched = function (
            SubGroupConfig|CollectionConfig|GroupConfig|KeyConfig $target,
        ) use ($context, $section): void {
            $this->diagnostics->recordUnmatchedTarget($context, $section, $target);
        };

        foreach ($walks as $walk) {
            foreach ($this->matcher->walkTargetChunksByIdCursor($context, $walk) as $targets) {
                $claims = [];
                $found = $this->matcher->matchEntries($entries, $section, $targets);
                $foundEntries = array_map(
                    static fn (?ArtifactStoredEntry $stored): ?array => $stored?->getEntry(),
                    $found
                );
                $this->startChunk($context, $section, $foundEntries);

                foreach ($targets as $position => $target) {
                    $entry = $this->claimEntry($found[$position], $target, $claims, $reportUnmatched);

                    if ($entry !== null) {
                        $write($target, $entry);
                    }
                }

                $entries->claim($section, $claims);
            }
        }

        $remainder = [];
        foreach ($entries->unclaimed($section) as $entry) {
            $remainder[] = $entry;

            if (count($remainder) === self::REMAINDER_CHUNK) {
                $this->writeRemainder($context, $section, $remainder, $write);
                $remainder = [];
            }
        }

        $this->writeRemainder($context, $section, $remainder, $write);
    }

    /**
     * @param list<array<string, mixed>> $remainder
     */
    private function writeRemainder(
        ApplyContext $context,
        ArtifactSection $section,
        array $remainder,
        Closure $write,
    ): void {
        $this->startChunk($context, $section, $remainder);

        foreach ($remainder as $entry) {
            $write(null, $entry);
        }
    }

    /**
     * Opens a chunk of the ledger and reads ahead the names the chunk's entries are about to claim. The
     * keys have no name to claim.
     *
     * @param array<array<string, mixed>|null> $entries
     */
    private function startChunk(ApplyContext $context, ArtifactSection $section, array $entries): void
    {
        $context->startChunk();

        if ($section === ArtifactSection::KEYS) {
            return;
        }

        $names = [];
        foreach ($entries as $entry) {
            if (is_string($entry[ArtifactField::NAME->value] ?? null)) {
                $names[] = $entry[ArtifactField::NAME->value];
            }
        }

        $context->preload($section, names: $names);
    }

    /**
     * The entry one walked row claims, or null where it claims nothing: a row whose entry is already
     * another row's, and a row the section describes nothing of, are both left in place as the
     * target they are - the first because the file is then naming one row under two identifiers,
     * the second because an apply never deletes.
     *
     * A row reached twice is the one case that is neither, and is silent: stamping an identifier
     * onto an adopted row moves it into the walk that follows, where the entry it has already
     * answered for would otherwise read as claimed by somebody else.
     *
     * `$claims` is the claim ledger of the chunk, and the claim is recorded in it. A row that
     * claims nothing and is not the same row twice is handed to `$reportUnmatched`, which decides
     * whether the level can answer for it yet.
     *
     * @param array<string, int> $claims
     * @param Closure(SubGroupConfig|CollectionConfig|GroupConfig|KeyConfig): void $reportUnmatched
     *
     * @return array<string, mixed>|null
     */
    private function claimEntry(
        ?ArtifactStoredEntry $found,
        SubGroupConfig|CollectionConfig|GroupConfig|KeyConfig $target,
        array &$claims,
        Closure $reportUnmatched,
    ): ?array {
        $claimedBy = $found === null ? null : ($claims[$found->getEntryKey()] ?? $found->getClaimedBy());

        if ($claimedBy !== null && $claimedBy === (int) $target->getId()) {
            // the same row reached twice, in a walk its own write moved it into
            return null;
        }

        if ($found === null || $claimedBy !== null) {
            $reportUnmatched($target);

            return null;
        }

        $claims[$found->getEntryKey()] = (int) $target->getId();

        return $found->getEntry();
    }


    /**
     * {@inheritdoc}
     */
    public function writeKey(ApplyContext $context, ?KeyConfig $target, array $entry): void
    {
        $this->keyWriter->write($context, $target, $entry);
    }

    /**
     * {@inheritdoc}
     */
    public function reconcileCollectionRelations(ApplyContext $context, ArtifactDocument $document): void
    {
        $this->relationWriter->reconcileCollectionRelations($context, $document);
    }

    /**
     * {@inheritdoc}
     */
    public function reconcileKeyAssignments(ApplyContext $context, ArtifactDocument $document): void
    {
        $this->relationWriter->reconcileKeyAssignments($context, $document);
    }

    /**
     * {@inheritdoc}
     */
    public function createCollectionRelation(ApplyContext $context, string $entryKey, array $entry): void
    {
        $this->relationWriter->createCollectionRelation($context, $entryKey, $entry);
    }

    /**
     * {@inheritdoc}
     */
    public function writeKeyAssignment(
        ApplyContext $context,
        ?KeyGroupRelation $target,
        array $entry,
        string $entryKey,
    ): void {
        $this->relationWriter->writeKeyAssignment($context, $target, $entry, $entryKey);
    }
}
