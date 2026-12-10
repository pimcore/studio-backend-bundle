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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelText;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\MetadataLabelCodec;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\MetadataLabelCodecInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use function array_map;

/**
 * Which keys of a `customMetadata` map are a label and which are somebody else's, and what the two
 * directions make of them.
 *
 * @internal
 */
final class MetadataLabelCodecTest extends Unit
{
    private const string SECTION = 'keys';

    private const string GERMAN = 'de';

    private const string UNCONFIGURED = 'vc';

    private const string FREE_METADATA_KEY = 'erp';

    private const string FREE_METADATA_VALUE = 'SAP';

    private const string GERMAN_TITLE = 'Luxmeter';

    private const string GERMAN_DESCRIPTION = 'Messgerät für Beleuchtungsstärke';

    /**
     * The free-form key a converter writes that the two reserved prefixes must not claim.
     */
    private const string FREE_FORM_KEY = 'title.de';

    private const string FREE_FORM_VALUE = 'saddsa';

    private const string TITLE_DE = MetadataLabelCodecInterface::TITLE_PREFIX . self::GERMAN;

    private const string DESCRIPTION_DE = MetadataLabelCodecInterface::DESCRIPTION_PREFIX . self::GERMAN;

    public function testAReservedPairLeavesTheMetadataMap(): void
    {
        $stripped = $this->createCodec()->stripReservedPairs($this->createMap());

        $this->assertSame([self::FREE_METADATA_KEY => self::FREE_METADATA_VALUE, self::FREE_FORM_KEY => self::FREE_FORM_VALUE], $stripped);
    }

    /**
     * A bare `title.<x>` is user free-form metadata; three keys of the demo carry one, and
     * consuming it would be data loss.
     */
    public function testABareTitleKeyIsNotAReservedPair(): void
    {
        $this->assertSame([], $this->createCodec()->readReservedPairs([
            self::FREE_FORM_KEY => self::FREE_FORM_VALUE,
            'title.en' => 'dsasds',
            'title.vc' => 'eferwrerw',
        ]));
    }

    public function testTheTwoPairsOfOneLanguageReadAsOneLabel(): void
    {
        $labels = $this->createCodec()->readReservedPairs($this->createMap());

        $this->assertCount(1, $labels);
        $this->assertSame(self::GERMAN, $labels[0]->getLanguage());
        $this->assertSame(self::GERMAN_TITLE, $labels[0]->getTitle());
        $this->assertSame(self::GERMAN_DESCRIPTION, $labels[0]->getDescription());
    }

    /**
     * A language with only one of the two pairs says nothing about the other, which is what the
     * label row then stores.
     */
    public function testALanguageWithOnlyATitleHasNoDescription(): void
    {
        $labels = $this->createCodec()->readReservedPairs([self::TITLE_DE => self::GERMAN_TITLE]);

        $this->assertSame(self::GERMAN_TITLE, $labels[0]->getTitle());
        $this->assertNull($labels[0]->getDescription());
    }

    /**
     * Export writes the pairs back beside the row's own metadata, which is what makes the file a
     * fixed point: what import consumed is what export emits.
     */
    public function testTheWrittenMapCarriesTheRowsMetadataAndThePairs(): void
    {
        $written = $this->createCodec()->writeReservedPairs(
            [self::FREE_METADATA_KEY => self::FREE_METADATA_VALUE, self::FREE_FORM_KEY => self::FREE_FORM_VALUE],
            [new ArtifactLabelText(self::GERMAN, self::GERMAN_TITLE, self::GERMAN_DESCRIPTION)]
        );

        $this->assertSame($this->createMap(), $written);
    }

    /**
     * Reading what was written gives back what was read, so a file applied to its own export
     * changes nothing.
     */
    public function testWriteThenReadIsTheIdentity(): void
    {
        $codec = $this->createCodec();
        $labels = $codec->readReservedPairs($this->createMap());

        $this->assertSame(
            $this->createMap(),
            $codec->writeReservedPairs($codec->stripReservedPairs($this->createMap()), $labels)
        );
    }

    /**
     * A row that holds no metadata and carries no label keeps the null an export has always
     * written for it.
     */
    public function testARowWithNeitherMetadataNorLabelsStaysNull(): void
    {
        $this->assertNull($this->createCodec()->writeReservedPairs(null, []));
    }

    public function testARowWithOnlyLabelsGetsAMap(): void
    {
        $this->assertSame(
            [self::TITLE_DE => self::GERMAN_TITLE],
            $this->createCodec()->writeReservedPairs(null, [new ArtifactLabelText(self::GERMAN, self::GERMAN_TITLE, null)])
        );
    }

    /**
     * A map that supplied only label pairs still supplied one, so the column is written empty
     * rather than left alone.
     */
    public function testAMapOfNothingButLabelsStripsToAnEmptyMap(): void
    {
        $this->assertSame([], $this->createCodec()->stripReservedPairs([self::TITLE_DE => self::GERMAN_TITLE]));
    }

    /**
     * @dataProvider localeSegmentProvider
     */
    public function testALocaleSegmentIsValidatedAsALocaleAndNothingMore(string $segment, bool $expected): void
    {
        $this->assertSame($expected, $this->createCodec()->isLocale($segment));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function localeSegmentProvider(): array
    {
        return [
            'a language subtag' => ['de', true],
            'a language and a region' => ['de-DE', true],
            'an underscored region' => ['de_DE', true],
            'a language the installation has not enabled' => ['vc', true],
            'a script and a region' => ['zh-Hans-CN', true],
            'a three letter language' => ['fil', true],
            'a column name' => ['DESCRIPTION_DE', false],
            'a free text column' => ['Spalte 4', false],
            'nothing at all' => ['', false],
        ];
    }

    public function testAnUnparseableLocaleSegmentIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createCodec()->assertReservedPairs(
            [MetadataLabelCodecInterface::DESCRIPTION_PREFIX . 'DESCRIPTION_DE' => 'Gewicht'],
            self::SECTION
        );
    }

    /**
     * A locale the installation has not enabled is still a locale: shipped, documented behaviour.
     */
    public function testALocaleTheInstallationHasNotEnabledIsAccepted(): void
    {
        $this->createCodec()->assertReservedPairs(
            [MetadataLabelCodecInterface::TITLE_PREFIX . self::UNCONFIGURED => self::GERMAN_TITLE],
            self::SECTION
        );

        $this->assertSame(
            [self::UNCONFIGURED],
            array_map(
                static fn (ArtifactLabelText $text): string => $text->getLanguage(),
                $this->createCodec()->readReservedPairs(
                    [MetadataLabelCodecInterface::TITLE_PREFIX . self::UNCONFIGURED => self::GERMAN_TITLE]
                )
            )
        );
    }

    public function testAReservedPairThatIsNotAStringIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createCodec()->assertReservedPairs([self::TITLE_DE => [self::GERMAN_TITLE]], self::SECTION);
    }

    /**
     * @return array<string, mixed>
     */
    private function createMap(): array
    {
        return [
            self::FREE_METADATA_KEY => self::FREE_METADATA_VALUE,
            self::FREE_FORM_KEY => self::FREE_FORM_VALUE,
            self::TITLE_DE => self::GERMAN_TITLE,
            self::DESCRIPTION_DE => self::GERMAN_DESCRIPTION,
        ];
    }

    private function createCodec(): MetadataLabelCodec
    {
        return new MetadataLabelCodec();
    }
}
