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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Throwable;
use function array_key_exists;
use function count;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class ArtifactDuplicator implements ArtifactDuplicatorInterface
{
    /**
     * The sections whose entries own an identifier, which is what is regenerated.
     */
    private const int RELATION_CHUNK = 200;

    private const array ENTITY_SECTIONS = [
        ArtifactSection::SUB_GROUPS,
        ArtifactSection::COLLECTIONS,
        ArtifactSection::GROUPS,
        ArtifactSection::KEYS,
    ];

    /**
     * The fields each relation section names an entity by, and the section that entity lives in.
     */
    private const array RELATION_REFERENCES = [
        ArtifactSection::COLLECTION_GROUP_RELATIONS->value => [
            ArtifactField::COLLECTION->value => ArtifactSection::COLLECTIONS,
            ArtifactField::GROUP->value => ArtifactSection::GROUPS,
        ],
        ArtifactSection::KEY_GROUP_RELATIONS->value => [
            ArtifactField::GROUP->value => ArtifactSection::GROUPS,
            ArtifactField::KEY->value => ArtifactSection::KEYS,
            ArtifactField::SUB_GROUP->value => ArtifactSection::SUB_GROUPS,
        ],
    ];

    /**
     * The two fields each relation section is keyed by, in the order the parser joins them.
     */
    private const array RELATION_ENTRY_KEY = [
        ArtifactSection::COLLECTION_GROUP_RELATIONS->value => [
            ArtifactField::COLLECTION->value,
            ArtifactField::GROUP->value,
        ],
        ArtifactSection::KEY_GROUP_RELATIONS->value => [
            ArtifactField::GROUP->value,
            ArtifactField::KEY->value,
        ],
    ];

    public function __construct(
        private IdentifierGeneratorInterface $identifierGenerator,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function duplicate(ArtifactDocument $document): ArtifactDocument
    {
        $source = $document->getEntryStore();
        $duplicate = $source->open();
        $regenerated = null;

        try {
            // old identifier => fresh one, in a spill of its own: a PHP map of it is one member per entity
            $regenerated = $source->open();

            foreach (self::ENTITY_SECTIONS as $section) {
                $this->rewriteEntities($source, $duplicate, $section, $regenerated);
            }

            foreach (self::RELATION_REFERENCES as $section => $references) {
                $this->rewriteRelations(
                    $source,
                    $duplicate,
                    ArtifactSection::from($section),
                    $references,
                    self::RELATION_ENTRY_KEY[$section],
                    $regenerated
                );
            }
        } catch (Throwable $e) {
            $duplicate->close();
            $regenerated?->close();

            throw $e;
        }

        $regenerated->close();

        // what was read is not read again: the duplicate answers for the file from here on
        $document->close();

        return new ArtifactDocument(
            $document->getStoreIdentifier(),
            $document->getStoreName(),
            $document->getStoreDescription(),
            $duplicate
        );
    }

    /**
     * One fresh identifier per entity, generated as the entity is rewritten and kept in `$regenerated`
     * for the relations that name it.
     */
    private function rewriteEntities(
        ArtifactEntryStoreInterface $source,
        ArtifactEntryStoreInterface $duplicate,
        ArtifactSection $section,
        ArtifactEntryStoreInterface $regenerated,
    ): void {
        foreach ($source->entries($section) as $identifier => $entry) {
            $fresh = $this->identifierGenerator->generate();
            $regenerated->add($section, (string) $identifier, null, [ArtifactField::IDENTIFIER->value => $fresh]);
            $entry[ArtifactField::IDENTIFIER->value] = $fresh;
            $name = $entry[ArtifactField::NAME->value] ?? null;

            $this->spill($duplicate, $section, $fresh, is_string($name) ? $name : null, $entry);
        }
    }

    /**
     * The relations a chunk at a time: the identifiers a chunk names are looked up in one query per
     * section they point into.
     *
     * @param array<string, ArtifactSection> $references
     * @param array<int, string> $entryKeyFields
     */
    private function rewriteRelations(
        ArtifactEntryStoreInterface $source,
        ArtifactEntryStoreInterface $duplicate,
        ArtifactSection $section,
        array $references,
        array $entryKeyFields,
        ArtifactEntryStoreInterface $regenerated,
    ): void {
        $chunk = [];

        foreach ($source->entries($section) as $entry) {
            $chunk[] = $entry;

            if (count($chunk) === self::RELATION_CHUNK) {
                $this->spillRelations($duplicate, $section, $references, $entryKeyFields, $regenerated, $chunk);
                $chunk = [];
            }
        }

        $this->spillRelations($duplicate, $section, $references, $entryKeyFields, $regenerated, $chunk);
    }

    /**
     * @param array<string, ArtifactSection> $references
     * @param array<int, string> $entryKeyFields
     * @param list<array<string, mixed>> $chunk
     */
    private function spillRelations(
        ArtifactEntryStoreInterface $duplicate,
        ArtifactSection $section,
        array $references,
        array $entryKeyFields,
        ArtifactEntryStoreInterface $regenerated,
        array $chunk,
    ): void {
        $fresh = $this->regeneratedReferences($regenerated, $references, $chunk);

        foreach ($chunk as $entry) {
            foreach ($references as $field => $target) {
                // a field the entry leaves out stays left out: supplying it is what makes a write of it
                if (array_key_exists($field, $entry) && is_string($entry[$field])
                    && isset($fresh[$field][$entry[$field]])) {
                    $entry[$field] = $fresh[$field][$entry[$field]]->getEntry()[ArtifactField::IDENTIFIER->value];
                }
            }

            $this->spill($duplicate, $section, $this->buildEntryKey($entry, $entryKeyFields), null, $entry);
        }
    }

    /**
     * What each referencing field of the chunk was regenerated to, one lookup per field.
     *
     * @param array<string, ArtifactSection> $references
     * @param list<array<string, mixed>> $chunk
     *
     * @return array<string, array<string, ArtifactStoredEntry>>
     */
    private function regeneratedReferences(
        ArtifactEntryStoreInterface $regenerated,
        array $references,
        array $chunk,
    ): array {
        $fresh = [];

        foreach ($references as $field => $target) {
            $named = [];
            foreach ($chunk as $entry) {
                if (isset($entry[$field]) && is_string($entry[$field])) {
                    $named[] = $entry[$field];
                }
            }

            $fresh[$field] = $named === [] ? [] : $regenerated->findByKeys($target, $named);
        }

        return $fresh;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function spill(
        ArtifactEntryStoreInterface $duplicate,
        ArtifactSection $section,
        string $entryKey,
        ?string $name,
        array $entry,
    ): void {
        if (!$duplicate->add($section, $entryKey, $name, $entry)) {
            throw new InvalidArgumentException(
                sprintf('The "%s" section names the same entry twice.', $section->value)
            );
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<int, string> $fields
     */
    private function buildEntryKey(array $entry, array $fields): string
    {
        return (string) $entry[$fields[0]]
            . ArtifactParserInterface::ENTRY_KEY_SEPARATOR
            . (string) $entry[$fields[1]];
    }
}
