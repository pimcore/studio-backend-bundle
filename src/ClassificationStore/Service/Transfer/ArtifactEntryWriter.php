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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SearchIndexRemapTriggerInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use function array_key_exists;
use function array_map;
use function count;
use function is_string;

/**
 * Writes the entity sections itself - sub groups, collections, groups and keys - and composes the
 * relation writer ({@see ArtifactRelationWriterInterface}) for the two join sections, which are
 * written from a resolved pair of endpoint identifiers rather than from a walked row of one level
 * and are the only writes that read a key.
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
        private ArtifactParserInterface $artifactParser,
        private ArtifactTargetMatcherInterface $matcher,
        private ApplyDiagnosticsInterface $diagnostics,
        private ApplyRefusalsInterface $refusals,
        private ArtifactRelationWriterInterface $relationWriter,
        private ArtifactLabelWriterInterface $labelWriter,
        private KeyRepositoryInterface $keyRepository,
        private SearchIndexRemapTriggerInterface $searchIndexRemapTrigger,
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
                $this->writeNamedEntity($context, $section, $target, $entry, $save);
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
        $keyEntry = $this->artifactParser->readKeyEntry($entry);
        $label = $this->diagnostics->label(ArtifactSection::KEYS, $keyEntry->getName());

        // the file declares it, which is what a reference to it from a later section asks about
        $context->plan(ArtifactSection::KEYS, $keyEntry->getIdentifier());

        if (!$keyEntry->isEnabled()) {
            $context->markKeyDisabled($keyEntry->getIdentifier());
        }

        $outcome = match (true) {
            $target === null => ApplyOutcome::CREATED,
            $target->getIdentifier() === null => ApplyOutcome::ADOPTED,
            $this->matcher->describesSameKey($target, $keyEntry) => ApplyOutcome::MATCHED_UNCHANGED,
            default => ApplyOutcome::UPDATED,
        };

        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED
            && $target !== null
            && !$keyEntry->isEnabled()
            && $this->refusals->refuseDisablingAnAssignedKey($context, $target, $keyEntry->getName())) {
            return;
        }

        // core's order: withdrawn, then the delegate, then what the engine holds, then what it addresses
        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED
            && ($this->refusals->refuseWithdrawnKeyType($context, $target, $keyEntry, $label)
                || $this->refusals->refuseDelegateThatIsNotAKeyType($context, $keyEntry, $label)
                || $this->refusals->refuseKeyTypeTheEngineCannotHold($context, $keyEntry, $label)
                || $this->refusals->refuseDeclarationTheEngineCannotAddress($context, $target, $keyEntry, $label))) {
            return;
        }

        $context->record($outcome, $label);

        $id = $target?->getId();

        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED && !$context->isDryRun()) {
            $write = $this->keyRepository->saveFromArtifact($target, (int) $context->getStoreId(), $keyEntry);
            $saved = $write->getConfig();
            $id = $saved->getId();

            // a key the file creates is in no mapping yet and holds no value, so it changes no index
            if ($outcome !== ApplyOutcome::CREATED) {
                // the definition the row carried when the write took its lock, never the one this
                // instance held before the apply read the rest of its sections: an apply runs long
                // enough for a key endpoint to have committed over it in between, and comparing
                // against the stale blob would drop that writer's flag change
                $this->searchIndexRemapTrigger->noteFlagChange(
                    $saved->getStoreId(),
                    $write->getDefinitionBefore(),
                    $saved->getDefinition()
                );
            }
        }

        if ($id !== null) {
            $context->register(ArtifactSection::KEYS, $keyEntry->getIdentifier(), $id);
            $this->labelWriter->writeLabels($context, ArtifactSection::KEYS, $id, $entry);
        }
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

    /**
     * @param array<string, mixed> $entry
     */
    private function writeNamedEntity(
        ApplyContext $context,
        ArtifactSection $section,
        SubGroupConfig|CollectionConfig|GroupConfig|null $target,
        array $entry,
        Closure $save,
    ): void {
        $identifier = (string) $entry[ArtifactField::IDENTIFIER->value];
        $name = (string) $entry[ArtifactField::NAME->value];
        $description = $this->matcher->readNullableString($entry, ArtifactField::DESCRIPTION->value);
        $customMetadataSupplied = array_key_exists(ArtifactField::CUSTOM_METADATA->value, $entry);
        // the reserved label pairs are routed out here: the column is written wholesale, so leaving
        // them in would make a one language file replace the map and drop the other languages
        $customMetadata = $this->artifactParser->readCustomMetadata($entry, $section);
        $label = $this->diagnostics->label($section, $name);

        // the file declares it, which is what a reference to it from a later section asks about
        $context->plan($section, $identifier);

        $unchanged = $target !== null && $this->matcher->describesSameEntity(
            $target->getName(),
            $target->getDescription(),
            $name,
            $description,
            $target->getCustomMetadata(),
            $customMetadataSupplied,
            $customMetadata
        );

        $outcome = match (true) {
            $target === null => ApplyOutcome::CREATED,
            $target->getIdentifier() === null => ApplyOutcome::ADOPTED,
            $unchanged => ApplyOutcome::MATCHED_UNCHANGED,
            default => ApplyOutcome::UPDATED,
        };

        if ($this->refusals->refuseTakenName(
            $context,
            $section,
            $outcome,
            $name,
            $target === null ? null : new MatchedRow((int) $target->getId(), $target->getName()),
            $label,
            $identifier
        )) {
            return;
        }

        $context->record($outcome, $label);

        $id = $target?->getId();

        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED && !$context->isDryRun()) {
            $id = $save(
                $target,
                $identifier,
                $name,
                $description,
                $customMetadataSupplied,
                $customMetadata
            );
        }

        if ($id !== null) {
            $context->register($section, $identifier, $id);
            $this->labelWriter->writeLabels($context, $section, $id, $entry);
        }
    }
}
