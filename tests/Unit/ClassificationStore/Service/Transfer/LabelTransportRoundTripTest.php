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

use const JSON_THROW_ON_ERROR;
use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyContext;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryMapper;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelText;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelPersisterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\MetadataLabelCodecInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\OptionLabelPersisterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function json_decode;
use function json_encode;

/**
 * What one key's stored labels become on the way out and on the way back in. The two directions
 * are asserted against each other rather than against a hand written file, because the thing that
 * matters is that applying a store's own export changes nothing about it.
 *
 * @internal
 */
final class LabelTransportRoundTripTest extends Unit
{
    private const int KEY_ID = 77;

    private const string KEY_IDENTIFIER = '01JBQ8X9Z0KEYKEYKEYKEYKEY';

    private const string GERMAN = 'de';

    private const string ENGLISH = 'en';

    private const string GERMAN_TITLE = 'Luxmeter';

    private const string GERMAN_DESCRIPTION = 'Messgerät für Beleuchtungsstärke';

    private const string ENGLISH_TITLE = 'Light meter';

    private const string FREE_METADATA_KEY = 'erp';

    private const string FREE_METADATA_VALUE = 'SAP';

    private const string OPTION_VALUE = '0.001 Ix';

    private const string OPTION_LABEL = '0,001 Lux';

    /**
     * @var list<string>
     */
    private array $labelWrites = [];

    /**
     * @var array<string, array<string, string>>
     */
    private array $optionWrites = [];

    /**
     * The row's own metadata survives the trip beside the pairs, so a converter's free keys are
     * not the price of a translation.
     */
    public function testExportWritesTheStoredLabelsAsReservedPairs(): void
    {
        $entry = $this->export();

        $this->assertSame(
            [
                self::FREE_METADATA_KEY => self::FREE_METADATA_VALUE,
                MetadataLabelCodecInterface::TITLE_PREFIX . self::GERMAN => self::GERMAN_TITLE,
                MetadataLabelCodecInterface::DESCRIPTION_PREFIX . self::GERMAN => self::GERMAN_DESCRIPTION,
                MetadataLabelCodecInterface::TITLE_PREFIX . self::ENGLISH => self::ENGLISH_TITLE,
            ],
            $entry[ArtifactField::CUSTOM_METADATA->value]
        );
    }

    public function testExportWritesTheStoredOptionLabelsAsTheirOwnMember(): void
    {
        $this->assertSame(
            [self::OPTION_VALUE => [self::GERMAN => self::OPTION_LABEL]],
            $this->export()[ArtifactField::OPTION_LABELS->value]
        );
    }

    /**
     * A key that labels no option writes no member, so an absent one is never mistaken for an
     * empty one.
     */
    public function testAKeyWithNoOptionLabelWritesNoMember(): void
    {
        $this->assertArrayNotHasKey(
            ArtifactField::OPTION_LABELS->value,
            $this->createEntryMapper()->mapKey($this->createKey())
        );
    }

    /**
     * Import consumes exactly what export emitted: both languages come back as label rows, and the
     * option label comes back under its own value.
     */
    public function testImportConsumesWhatExportEmitted(): void
    {
        $this->apply($this->export());

        $this->assertSame(
            [
                'key:77:de:' . self::GERMAN_TITLE . ':' . self::GERMAN_DESCRIPTION,
                'key:77:en:' . self::ENGLISH_TITLE . ':',
            ],
            $this->labelWrites
        );
        $this->assertSame(
            [self::OPTION_VALUE => [self::GERMAN => self::OPTION_LABEL]],
            $this->optionWrites
        );
    }

    /**
     * And the pairs do not reach the metadata column, which is the whole reason they are routed
     * out rather than left in the map.
     */
    public function testTheMetadataColumnIsWrittenWithoutThePairs(): void
    {
        $entry = $this->export();

        $this->assertSame(
            [self::FREE_METADATA_KEY => self::FREE_METADATA_VALUE],
            (new ArtifactParser())->readCustomMetadata($entry, ArtifactSection::KEYS)
        );
    }

    /**
     * Each language is its own upsert, so a file carrying German alone writes German alone - the
     * per-language ETIM flow this transport exists for. Left in the metadata map, the same file
     * would have replaced the column and taken the English with it.
     */
    public function testAGermanOnlyImportWritesNoEnglishRow(): void
    {
        $this->apply([
            ArtifactField::IDENTIFIER->value => self::KEY_IDENTIFIER,
            ArtifactField::CUSTOM_METADATA->value => [
                MetadataLabelCodecInterface::TITLE_PREFIX . self::GERMAN => self::GERMAN_TITLE,
            ],
        ]);

        $this->assertSame(['key:77:de:' . self::GERMAN_TITLE . ':'], $this->labelWrites);
    }

    /**
     * The file is JSON before it is an entry, and a value with a dot in it has to survive the
     * encode: that is why an option label is a member of its own rather than a prefixed key.
     */
    public function testAnOptionValueWithDotsAndSpacesSurvivesTheEncoding(): void
    {
        $decoded = json_decode((string) json_encode($this->export(), JSON_THROW_ON_ERROR), true);

        $this->assertSame(
            [self::OPTION_VALUE => [self::GERMAN => self::OPTION_LABEL]],
            $decoded[ArtifactField::OPTION_LABELS->value]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function export(): array
    {
        $reader = new InMemoryTransferLabelReader();
        $reader->write(
            LabelEntityType::Key,
            self::KEY_ID,
            new ArtifactLabelText(self::GERMAN, self::GERMAN_TITLE, self::GERMAN_DESCRIPTION)
        );
        $reader->write(LabelEntityType::Key, self::KEY_ID, new ArtifactLabelText(self::ENGLISH, self::ENGLISH_TITLE, null));
        $reader->writeOptionLabel(self::KEY_ID, self::OPTION_VALUE, self::GERMAN, self::OPTION_LABEL);

        return $this->createEntryMapper()->mapKey(
            $this->createKey(),
            $reader->readEntityLabels(LabelEntityType::Key, [self::KEY_ID])[self::KEY_ID],
            $reader->readOptionLabels([self::KEY_ID])[self::KEY_ID]
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function apply(array $entry): void
    {
        $this->labelWrites = [];
        $this->optionWrites = [];

        $writer = new ArtifactLabelWriter(
            new ArtifactParser(),
            $this->makeEmpty(LabelPersisterInterface::class, [
                'persist' => function (
                    LabelEntityType $entityType,
                    int $entityId,
                    string $language,
                    ?string $title,
                    ?string $description,
                ): void {
                    $this->labelWrites[] = $entityType->value . ':' . $entityId . ':' . $language
                        . ':' . (string) $title . ':' . (string) $description;
                },
            ]),
            $this->makeEmpty(OptionLabelPersisterInterface::class, [
                'persist' => function (int $keyId, string $optionValue, string $language, string $label): void {
                    $this->optionWrites[$optionValue][$language] = $label;
                },
            ])
        );

        $writer->writeLabels(
            new ApplyContext(false, new ApplyReport()),
            ArtifactSection::KEYS,
            self::KEY_ID,
            $entry
        );
    }

    private function createKey(): KeyConfig
    {
        $key = new KeyConfig();
        $key->setId(self::KEY_ID);
        $key->setStoreId(1);
        $key->setIdentifier(self::KEY_IDENTIFIER);
        $key->setName('luxmeter');
        $key->setType('select');
        $key->setDefinition('{"fieldtype":"select"}');
        $key->setEnabled(true);
        $key->setCustomMetadata([self::FREE_METADATA_KEY => self::FREE_METADATA_VALUE]);

        return $key;
    }

    private function createEntryMapper(): ArtifactEntryMapper
    {
        return new ArtifactEntryMapper(new InMemoryKeyLocalizationResolver());
    }
}
