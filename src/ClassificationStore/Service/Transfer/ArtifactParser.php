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

use JsonException;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Trait\JsonObjectShapeTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Throwable;
use function array_key_exists;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class ArtifactParser implements ArtifactParserInterface
{
    use JsonObjectShapeTrait;

    public function __construct(
        private ArtifactEntryStoreInterface $entryStore,
        private MetadataLabelCodecInterface $metadataLabelCodec = new MetadataLabelCodec(),
    ) {
    }

    /**
     * The endpoints a relation section names its two sides by, per section.
     */
    private const array RELATION_ENDPOINTS = [
        ArtifactSection::COLLECTION_GROUP_RELATIONS->value => [
            ArtifactField::COLLECTION->value,
            ArtifactField::GROUP->value,
        ],
        ArtifactSection::KEY_GROUP_RELATIONS->value => [
            ArtifactField::GROUP->value,
            ArtifactField::KEY->value,
        ],
    ];

    private const string NO_STORE_ENTRY = 'The configuration file carries no store entry.';

    private const string REQUIRED_STRING = 'a non empty string';

    private const string OPTIONAL_STRING = 'a string or null';

    private const string OPTIONAL_INT = 'an integer or null';

    private const string OPTIONAL_BOOL = 'a boolean or null';

    private const string OPTIONAL_OBJECT = 'an object or null';

    /**
     * Not OPTIONAL_OBJECT: an option value that reads as a number decodes as a JSON list key, so
     * the shape is checked per option rather than on the member as a whole.
     */
    private const string OPTIONAL_OPTION_LABELS = 'an object of option labels or null';

    /**
     * Every field an entry of each section may carry, and the shape it has to arrive in. The whole
     * table is checked while the file is read, because the parser is the only gate in front of
     * apply: a field left out of it is a field a wrongly shaped file reaches a write with, where
     * the value is no longer a refusal but a change - `"enabled": "true"` silently disabling a key,
     * or `"name": 17` renaming a group to "17".
     *
     * Absent and null are the same thing for every optional field, which is what the artifact
     * writes for a column that carries nothing. The one place the two are told apart is the three
     * per assignment columns and the `customMetadata` of the four entity sections, and that is decided
     * on the key being present rather than on its shape ({@see self::readAssignmentEntry()}).
     */
    private const array ENTRY_SHAPE = [
        ArtifactSection::STORE->value => [
            ArtifactField::IDENTIFIER->value => self::REQUIRED_STRING,
            ArtifactField::NAME->value => self::REQUIRED_STRING,
            ArtifactField::DESCRIPTION->value => self::OPTIONAL_STRING,
        ],
        ArtifactSection::SUB_GROUPS->value => [
            ArtifactField::IDENTIFIER->value => self::REQUIRED_STRING,
            ArtifactField::NAME->value => self::REQUIRED_STRING,
            ArtifactField::DESCRIPTION->value => self::OPTIONAL_STRING,
            ArtifactField::CUSTOM_METADATA->value => self::OPTIONAL_OBJECT,
        ],
        ArtifactSection::COLLECTIONS->value => [
            ArtifactField::IDENTIFIER->value => self::REQUIRED_STRING,
            ArtifactField::NAME->value => self::REQUIRED_STRING,
            ArtifactField::DESCRIPTION->value => self::OPTIONAL_STRING,
            ArtifactField::CUSTOM_METADATA->value => self::OPTIONAL_OBJECT,
        ],
        ArtifactSection::GROUPS->value => [
            ArtifactField::IDENTIFIER->value => self::REQUIRED_STRING,
            ArtifactField::NAME->value => self::REQUIRED_STRING,
            ArtifactField::DESCRIPTION->value => self::OPTIONAL_STRING,
            ArtifactField::CUSTOM_METADATA->value => self::OPTIONAL_OBJECT,
        ],
        ArtifactSection::KEYS->value => [
            ArtifactField::IDENTIFIER->value => self::REQUIRED_STRING,
            ArtifactField::NAME->value => self::REQUIRED_STRING,
            ArtifactField::TITLE->value => self::OPTIONAL_STRING,
            ArtifactField::DESCRIPTION->value => self::OPTIONAL_STRING,
            ArtifactField::TYPE->value => self::REQUIRED_STRING,
            ArtifactField::DEFINITION->value => self::OPTIONAL_OBJECT,
            ArtifactField::ENABLED->value => self::OPTIONAL_BOOL,
            ArtifactField::LOCALIZED->value => self::OPTIONAL_BOOL,
            ArtifactField::CUSTOM_METADATA->value => self::OPTIONAL_OBJECT,
            ArtifactField::OPTION_LABELS->value => self::OPTIONAL_OPTION_LABELS,
        ],
        ArtifactSection::COLLECTION_GROUP_RELATIONS->value => [
            ArtifactField::COLLECTION->value => self::REQUIRED_STRING,
            ArtifactField::GROUP->value => self::REQUIRED_STRING,
            ArtifactField::SORTER->value => self::OPTIONAL_INT,
        ],
        ArtifactSection::KEY_GROUP_RELATIONS->value => [
            ArtifactField::GROUP->value => self::REQUIRED_STRING,
            ArtifactField::KEY->value => self::REQUIRED_STRING,
            ArtifactField::SORTER->value => self::OPTIONAL_INT,
            ArtifactField::MANDATORY->value => self::OPTIONAL_BOOL,
            ArtifactField::METADATA->value => self::OPTIONAL_OBJECT,
            ArtifactField::DEFINITION_OVERRIDE->value => self::OPTIONAL_OBJECT,
            ArtifactField::SUB_GROUP->value => self::OPTIONAL_STRING,
        ],
    ];

    /**
     * {@inheritdoc}
     */
    public function parse(string $path): ArtifactDocument
    {
        if (!ArtifactFileReader::canOpen($path)) {
            throw new InvalidArgumentException('The configuration file could not be read.');
        }

        $entries = $this->entryStore->open();

        try {
            return $this->readDocument($path, $entries);
        } catch (Throwable $e) {
            // a refused file leaves no spill behind
            $entries->close();

            throw $e;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function readKeyEntry(array $entry): ArtifactKeyEntry
    {
        $section = ArtifactSection::KEYS->value;
        $this->assertEntryShape($entry, ArtifactSection::KEYS);

        $definition = $entry[ArtifactField::DEFINITION->value] ?? null;
        $enabled = $entry[ArtifactField::ENABLED->value] ?? null;
        $localized = $entry[ArtifactField::LOCALIZED->value] ?? null;

        return new ArtifactKeyEntry(
            $this->requireString($entry, ArtifactField::IDENTIFIER->value, $section),
            $this->requireString($entry, ArtifactField::NAME->value, $section),
            $this->readNullableString($entry, ArtifactField::TITLE->value),
            $this->readNullableString($entry, ArtifactField::DESCRIPTION->value),
            $this->requireString($entry, ArtifactField::TYPE->value, $section),
            is_array($definition) ? $definition : null,
            // a key row whose column was never written reads as disabled, which is what it is
            is_bool($enabled) ? $enabled : false,
            // the one optional column whose own NULL is a state: a key that states no flag
            is_bool($localized) ? $localized : null,
            $this->readCustomMetadata($entry, ArtifactSection::KEYS),
            array_key_exists(ArtifactField::CUSTOM_METADATA->value, $entry)
        );
    }

    /**
     * {@inheritdoc}
     */
    public function readAssignmentEntry(array $entry): ArtifactAssignmentEntry
    {
        $section = ArtifactSection::KEY_GROUP_RELATIONS->value;
        $this->assertEntryShape($entry, ArtifactSection::KEY_GROUP_RELATIONS);

        $mandatory = $entry[ArtifactField::MANDATORY->value] ?? null;

        return new ArtifactAssignmentEntry(
            $this->requireString($entry, ArtifactField::GROUP->value, $section),
            $this->requireString($entry, ArtifactField::KEY->value, $section),
            $this->readSorter($entry, ArtifactSection::KEY_GROUP_RELATIONS),
            is_bool($mandatory) ? $mandatory : false,
            $this->readNullableArray($entry, ArtifactField::METADATA->value, $section),
            $this->readNullableArray($entry, ArtifactField::DEFINITION_OVERRIDE->value, $section),
            $this->readNullableString($entry, ArtifactField::SUB_GROUP->value),
            array_key_exists(ArtifactField::METADATA->value, $entry),
            array_key_exists(ArtifactField::DEFINITION_OVERRIDE->value, $entry),
            array_key_exists(ArtifactField::SUB_GROUP->value, $entry)
        );
    }

    /**
     * {@inheritdoc}
     */
    public function readSorter(array $entry, ArtifactSection $section): int
    {
        $sorter = $entry[ArtifactField::SORTER->value] ?? 0;

        if (!is_int($sorter)) {
            throw $this->invalidField($section->value, ArtifactField::SORTER->value, 'an integer');
        }

        return $sorter;
    }

    /**
     * Reads the file once, in the order it is written: the store entry is shape-checked as it
     * arrives and every entry of every section is shape-checked, keyed and spilled as it arrives, so
     * that a wrongly shaped entry anywhere in the file refuses it before anything is applied.
     *
     * @throws InvalidArgumentException
     */
    private function readDocument(string $path, ArtifactEntryStoreInterface $entries): ArtifactDocument
    {
        $store = null;
        $seen = [];
        $current = null;

        try {
            foreach ((new ArtifactFileReader())->read($path) as [$member, $event, $value]) {
                if ($event === ArtifactFileReaderEventInterface::DOCUMENT) {
                    throw $this->notAnArtifact($value);
                }

                $section = ArtifactSection::tryFrom($member);

                if ($section === null) {
                    continue;
                }

                if ($section === ArtifactSection::STORE) {
                    $store = $this->readStoreEntry($event, $value);

                    continue;
                }

                $current = $this->readSectionEvent($entries, $current, $section, $event, $value, $seen);
            }

            $this->closeSection($entries, $current);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Failed to parse the configuration file: ' . $e->getMessage(), $e);
        }

        if ($store === null) {
            throw new InvalidArgumentException(self::NO_STORE_ENTRY);
        }

        $this->assertEverySectionSeen($seen);

        return new ArtifactDocument(
            $this->requireString($store, ArtifactField::IDENTIFIER->value, ArtifactSection::STORE->value),
            $this->requireString($store, ArtifactField::NAME->value, ArtifactSection::STORE->value),
            $this->readNullableString($store, ArtifactField::DESCRIPTION->value),
            $entries
        );
    }

    /**
     * One event of an entry section, and the section left open after it.
     *
     * @param array<string, true> $seen
     *
     * @throws InvalidArgumentException
     */
    private function readSectionEvent(
        ArtifactEntryStoreInterface $entries,
        ?ArtifactSection $current,
        ArtifactSection $section,
        string $event,
        mixed $value,
        array &$seen,
    ): ?ArtifactSection {
        $member = $section->value;

        if ($event === ArtifactFileReaderEventInterface::BEGIN) {
            $this->beginSection($entries, $current, $section, isset($seen[$member]));
            $seen[$member] = true;

            return $section;
        }

        if ($event === ArtifactFileReaderEventInterface::ELEMENT) {
            $this->spillEntry($entries, $section, $value);

            return $current;
        }

        // the reader ends every list section; the section stays open until the next one begins
        if ($event === ArtifactFileReaderEventInterface::END) {
            return $current;
        }

        // the section carried a plain value, not entries: as the last member it is what the
        // file says, so what an earlier copy spilled is dropped and the section is unseen
        $this->closeSection($entries, $current);

        if (isset($seen[$member])) {
            $entries->clearSection($section);
            unset($seen[$member]);
        }

        return null;
    }

    private function notAnArtifact(mixed $value): InvalidArgumentException
    {
        return new InvalidArgumentException(
            is_array($value) ? self::NO_STORE_ENTRY : 'The configuration file does not carry an artifact.'
        );
    }

    /**
     * A section carried twice is read as json_decode reads it: the later copy replaces the earlier.
     *
     * @throws InvalidArgumentException
     */
    private function beginSection(
        ArtifactEntryStoreInterface $entries,
        ?ArtifactSection $current,
        ArtifactSection $section,
        bool $carriedBefore,
    ): void {
        $this->closeSection($entries, $current);

        if ($carriedBefore) {
            $entries->clearSection($section);
        }
    }

    /**
     * @param array<string, true> $seen
     *
     * @throws InvalidArgumentException
     */
    private function assertEverySectionSeen(array $seen): void
    {
        foreach (ArtifactSection::cases() as $section) {
            if ($section !== ArtifactSection::STORE && !isset($seen[$section->value])) {
                throw new InvalidArgumentException(
                    sprintf('The configuration file carries no "%s" section.', $section->value)
                );
            }
        }
    }

    /**
     * The entries of the section just read are written out, so that a repeat the spill only finds when
     * it writes is refused naming the section it is in.
     *
     * @throws InvalidArgumentException
     */
    private function closeSection(ArtifactEntryStoreInterface $entries, ?ArtifactSection $section): void
    {
        if ($section !== null && !$entries->flush()) {
            throw new InvalidArgumentException(
                sprintf('The "%s" section names the same entry twice.', $section->value)
            );
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function readStoreEntry(string $event, mixed $store): array
    {
        // a store member that is an array arrives as its begin and elements, never as a value
        if ($event !== ArtifactFileReaderEventInterface::VALUE || !is_array($store)) {
            throw new InvalidArgumentException(self::NO_STORE_ENTRY);
        }

        $this->assertEntryShape($store, ArtifactSection::STORE);

        return $store;
    }

    /**
     * Every section is keyed by what matches an entry to a row, so that apply can look an entry up
     * instead of scanning. A key used twice is refused rather than letting one entry drop out.
     *
     * @throws InvalidArgumentException
     */
    private function spillEntry(ArtifactEntryStoreInterface $entries, ArtifactSection $section, mixed $entry): void
    {
        if (!is_array($entry)) {
            throw new InvalidArgumentException(
                sprintf('The "%s" section carries an entry that is not an object.', $section->value)
            );
        }

        $this->assertEntryShape($entry, $section);
        $name = $entry[ArtifactField::NAME->value] ?? null;

        if (!$entries->add(
            $section,
            $this->buildEntryKey($entry, $section),
            is_string($name) ? $name : null,
            $entry
        )) {
            throw new InvalidArgumentException(
                sprintf('The "%s" section names the same entry twice.', $section->value)
            );
        }
    }

    /**
     * Every field of the section's shape, refused where the file supplies one in another shape
     * rather than read as the default an absent field stands for.
     *
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    private function assertEntryShape(array $entry, ArtifactSection $section): void
    {
        foreach (self::ENTRY_SHAPE[$section->value] as $field => $shape) {
            $value = $entry[$field] ?? null;

            $valid = match ($shape) {
                self::REQUIRED_STRING => is_string($value) && $value !== '',
                self::OPTIONAL_STRING => $value === null || is_string($value),
                self::OPTIONAL_INT => $value === null || is_int($value),
                self::OPTIONAL_BOOL => $value === null || is_bool($value),
                self::OPTIONAL_OPTION_LABELS => $value === null || is_array($value),
                // OPTIONAL_OBJECT: an object, not merely an array, which a JSON list is too
                default => $value === null || $this->isJsonObject($value),
            };

            if (!$valid) {
                throw $this->invalidField($section->value, $field, $shape);
            }
        }

        $this->metadataLabelCodec->assertReservedPairs(
            $this->readNullableArray($entry, ArtifactField::CUSTOM_METADATA->value, $section->value),
            $section->value
        );
        $this->assertOptionLabelShape($entry, $section);
    }

    /**
     * Every option label of a key entry: an object per option value, a string per language inside
     * it. The option is addressed by the value it writes onto the object, which is why it is a
     * member of its own rather than a reserved metadata prefix - `0.001 Ix` and `Automatic cut off`
     * carry the dots and spaces a prefixed key would have to be parsed back out of.
     *
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    private function assertOptionLabelShape(array $entry, ArtifactSection $section): void
    {
        $optionLabels = $entry[ArtifactField::OPTION_LABELS->value] ?? null;

        if (!is_array($optionLabels)) {
            return;
        }

        foreach ($optionLabels as $optionValue => $texts) {
            if (!$this->isJsonObject($texts)) {
                throw $this->invalidOptionLabels(
                    sprintf('carries something other than an object under "%s"', (string) $optionValue)
                );
            }

            foreach ($texts as $language => $label) {
                if (!$this->metadataLabelCodec->isLocale((string) $language)) {
                    throw $this->invalidOptionLabels(sprintf(
                        'names "%s" under "%s", which is not a locale',
                        (string) $language,
                        (string) $optionValue
                    ));
                }

                if (!is_string($label)) {
                    throw $this->invalidOptionLabels(sprintf(
                        'needs a string in "%s" under "%s"',
                        (string) $language,
                        (string) $optionValue
                    ));
                }
            }
        }

        if ($section !== ArtifactSection::KEYS && $optionLabels !== []) {
            throw $this->invalidOptionLabels('is carried by an entry that is not a key');
        }
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    private function buildEntryKey(array $entry, ArtifactSection $section): string
    {
        $endpoints = self::RELATION_ENDPOINTS[$section->value] ?? null;

        if ($endpoints === null) {
            return $this->requireString($entry, ArtifactField::IDENTIFIER->value, $section->value);
        }

        return $this->requireString($entry, $endpoints[0], $section->value)
            . self::ENTRY_KEY_SEPARATOR
            . $this->requireString($entry, $endpoints[1], $section->value);
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    private function requireString(array $entry, string $field, string $section): string
    {
        $value = $entry[$field] ?? null;

        if (!is_string($value) || $value === '') {
            throw $this->invalidField($section, $field, 'a non empty string');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function readNullableString(array $entry, string $field): ?string
    {
        $value = $entry[$field] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException
     */
    private function readNullableArray(array $entry, string $field, string $section): ?array
    {
        $value = $entry[$field] ?? null;

        if ($value === null) {
            return null;
        }

        if (!$this->isJsonObject($value)) {
            throw $this->invalidField($section, $field, 'an object');
        }

        return $value;
    }

    /**
     * {@inheritdoc}
     */
    public function readCustomMetadata(array $entry, ArtifactSection $section): ?array
    {
        return $this->metadataLabelCodec->stripReservedPairs(
            $this->readNullableArray($entry, ArtifactField::CUSTOM_METADATA->value, $section->value)
        );
    }

    /**
     * {@inheritdoc}
     */
    public function readMetadataLabels(array $entry, ArtifactSection $section): array
    {
        return $this->metadataLabelCodec->readReservedPairs(
            $this->readNullableArray($entry, ArtifactField::CUSTOM_METADATA->value, $section->value)
        );
    }

    /**
     * {@inheritdoc}
     */
    public function readOptionLabels(array $entry): array
    {
        $this->assertOptionLabelShape($entry, ArtifactSection::KEYS);
        $optionLabels = $entry[ArtifactField::OPTION_LABELS->value] ?? null;

        if (!is_array($optionLabels)) {
            return [];
        }

        $read = [];
        foreach ($optionLabels as $optionValue => $texts) {
            foreach ($texts as $language => $label) {
                $read[(string) $optionValue][(string) $language] = (string) $label;
            }
        }

        return $read;
    }

    private function invalidOptionLabels(string $problem): InvalidArgumentException
    {
        return new InvalidArgumentException(
            sprintf('The "%s" of a key entry %s.', ArtifactField::OPTION_LABELS->value, $problem)
        );
    }

    private function invalidField(string $section, string $field, string $expected): InvalidArgumentException
    {
        return new InvalidArgumentException(
            sprintf('The "%s" section needs %s in "%s" on every entry.', $section, $expected, $field)
        );
    }
}
