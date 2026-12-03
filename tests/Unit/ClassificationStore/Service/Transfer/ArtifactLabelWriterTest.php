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

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyContext;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelPersisterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\MetadataLabelCodecInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\OptionLabelPersisterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function sprintf;

/**
 * What the reserved metadata pairs and the option label member become once an entry is written.
 *
 * @internal
 */
final class ArtifactLabelWriterTest extends Unit
{
    private const int ENTITY_ID = 11;

    private const string GERMAN = 'de';

    private const string TITLE = 'Gewicht';

    private const string DESCRIPTION = 'Gewicht in kg';

    /**
     * The free-form key the reserved prefixes must not claim.
     */
    private const string FREE_FORM_KEY = 'title.de';

    private const string FREE_FORM_VALUE = 'nicht der Titel';

    private const string OPTION_VALUE = 'alloy';

    /**
     * @var list<string>
     */
    private array $written = [];

    /**
     * @var list<string>
     */
    private array $optionsWritten = [];

    public function testAReservedPairBecomesALabelRow(): void
    {
        $this->createWriter()->writeLabels(
            $this->createContext(),
            ArtifactSection::KEYS,
            self::ENTITY_ID,
            $this->createEntry()
        );

        $this->assertSame([$this->expect(LabelEntityType::Key)], $this->written);
    }

    /**
     * A bare `title.de` is somebody else's free metadata; consuming it would be data loss.
     */
    public function testAFreeFormMetadataKeyIsNotReadAsALabel(): void
    {
        $this->createWriter()->writeLabels(
            $this->createContext(),
            ArtifactSection::KEYS,
            self::ENTITY_ID,
            [ArtifactField::CUSTOM_METADATA->value => [self::FREE_FORM_KEY => self::FREE_FORM_VALUE]]
        );

        $this->assertSame([], $this->written);
    }

    public function testADryRunWritesNoLabel(): void
    {
        $this->createWriter()->writeLabels(
            $this->createContext(dryRun: true),
            ArtifactSection::KEYS,
            self::ENTITY_ID,
            $this->createEntry()
        );

        $this->assertSame([], $this->written);
        $this->assertSame([], $this->optionsWritten);
    }

    /**
     * The store carries no `customMetadata`, so it is no longer a level a label travels at.
     */
    public function testTheStoreIsNotALocalizedLevel(): void
    {
        $this->createWriter()->writeLabels(
            $this->createContext(),
            ArtifactSection::STORE,
            self::ENTITY_ID,
            $this->createEntry()
        );

        $this->assertSame([], $this->written);
    }

    /**
     * Each level is addressed as the label entity it is, so that a group label and a key label of
     * the same row id stay apart.
     */
    public function testEachSectionIsWrittenUnderItsOwnEntityType(): void
    {
        $sections = [
            ArtifactSection::SUB_GROUPS->value => LabelEntityType::SubGroup,
            ArtifactSection::COLLECTIONS->value => LabelEntityType::Collection,
            ArtifactSection::GROUPS->value => LabelEntityType::Group,
            ArtifactSection::KEYS->value => LabelEntityType::Key,
        ];

        foreach ($sections as $section => $entityType) {
            $this->written = [];
            $this->createWriter()->writeLabels(
                $this->createContext(),
                ArtifactSection::from($section),
                self::ENTITY_ID,
                $this->createEntry()
            );

            $this->assertSame([$this->expect($entityType)], $this->written);
        }
    }

    /**
     * A map that names no language leaves no empty row behind.
     */
    public function testAMapWithNoReservedPairWritesNoRow(): void
    {
        $this->createWriter()->writeLabels(
            $this->createContext(),
            ArtifactSection::KEYS,
            self::ENTITY_ID,
            [ArtifactField::CUSTOM_METADATA->value => ['erp' => 'SAP']]
        );

        $this->assertSame([], $this->written);
    }

    public function testOptionLabelsAreWrittenPerOptionAndLanguage(): void
    {
        $this->createWriter()->writeLabels(
            $this->createContext(),
            ArtifactSection::KEYS,
            self::ENTITY_ID,
            $this->createEntry()
        );

        $this->assertSame(
            [
                sprintf('%d:%s:de:Leichtmetall', self::ENTITY_ID, self::OPTION_VALUE),
                sprintf('%d:%s:fr:Métal léger', self::ENTITY_ID, self::OPTION_VALUE),
            ],
            $this->optionsWritten
        );
    }

    /**
     * Only a key has options, so no other level may write one.
     */
    public function testOnlyAKeyWritesOptionLabels(): void
    {
        $this->createWriter()->writeLabels(
            $this->createContext(),
            ArtifactSection::GROUPS,
            self::ENTITY_ID,
            $this->createEntry()
        );

        $this->assertSame([], $this->optionsWritten);
    }

    private function createWriter(): ArtifactLabelWriter
    {
        return new ArtifactLabelWriter(
            new ArtifactParser(),
            $this->createPersister(),
            $this->createOptionPersister()
        );
    }

    private function expect(LabelEntityType $entityType): string
    {
        return sprintf(
            '%s:%d:%s:%s:%s',
            $entityType->value,
            self::ENTITY_ID,
            self::GERMAN,
            self::TITLE,
            self::DESCRIPTION
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function createEntry(): array
    {
        return [
            ArtifactField::CUSTOM_METADATA->value => [
                'erp' => 'SAP',
                self::FREE_FORM_KEY => self::FREE_FORM_VALUE,
                MetadataLabelCodecInterface::TITLE_PREFIX . self::GERMAN => self::TITLE,
                MetadataLabelCodecInterface::DESCRIPTION_PREFIX . self::GERMAN => self::DESCRIPTION,
            ],
            ArtifactField::OPTION_LABELS->value => [
                self::OPTION_VALUE => ['de' => 'Leichtmetall', 'fr' => 'Métal léger'],
            ],
        ];
    }

    private function createContext(bool $dryRun = false): ApplyContext
    {
        return new ApplyContext($dryRun, new ApplyReport());
    }

    private function createPersister(): LabelPersisterInterface
    {
        return $this->makeEmpty(LabelPersisterInterface::class, [
            'persist' => function (
                LabelEntityType $entityType,
                int $entityId,
                string $language,
                ?string $title,
                ?string $description,
            ): void {
                $this->written[] = sprintf(
                    '%s:%d:%s:%s:%s',
                    $entityType->value,
                    $entityId,
                    $language,
                    (string) $title,
                    (string) $description
                );
            },
        ]);
    }

    private function createOptionPersister(): OptionLabelPersisterInterface
    {
        return $this->makeEmpty(OptionLabelPersisterInterface::class, [
            'persist' => function (int $keyId, string $optionValue, string $language, string $label): void {
                $this->optionsWritten[] = sprintf('%d:%s:%s:%s', $keyId, $optionValue, $language, $label);
            },
        ]);
    }
}
