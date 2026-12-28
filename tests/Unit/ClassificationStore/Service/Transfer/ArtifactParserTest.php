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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\MetadataLabelCodecInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use function array_column;
use function array_keys;
use function json_decode;
use function json_encode;
use function substr;

/**
 * The parser is the only thing between an uploaded file and the writes an apply issues, so what it
 * refuses is what the endpoint answers 422 with.
 *
 * @internal
 */
final class ArtifactParserTest extends Unit
{
    private const string STORE_IDENTIFIER = '01JBQ8X9Z0STORESTORESTORE';

    private const string GROUP_IDENTIFIER = '01JBQ8X9Z0TUVWXYZ23456789';

    private const string KEY_IDENTIFIER = '01JBQ8X9Z0KEYKEYKEYKEYKEY';

    private const string OPTION_LABELS = 'optionLabels';

    private const string OPTION_VALUE = 'alloy';

    public function testTheSixSectionsAreKeyedByWhatMatchesAnEntry(): void
    {
        $document = ArtifactFile::parse($this->encode($this->createArtifact()));

        $this->assertSame(self::STORE_IDENTIFIER, $document->getStoreIdentifier());
        $this->assertSame('ETIM', $document->getStoreName());
        $this->assertSame('The ETIM classification', $document->getStoreDescription());
        $this->assertSame(
            [self::GROUP_IDENTIFIER],
            array_keys(ArtifactFile::entries($document, ArtifactSection::GROUPS))
        );
        $this->assertSame(
            [self::GROUP_IDENTIFIER . "\0" . self::KEY_IDENTIFIER],
            array_keys(ArtifactFile::entries($document, ArtifactSection::KEY_GROUP_RELATIONS))
        );
    }

    public function testAFileThatIsNotJsonIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse('{"store": ');
    }

    public function testAFileWithoutAStoreEntryIsRefused(): void
    {
        $artifact = $this->createArtifact();
        unset($artifact['store']);

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    public function testAFileMissingASectionIsRefused(): void
    {
        $artifact = $this->createArtifact();
        unset($artifact['keys']);

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    public function testAnEntryWithoutAnIdentifierIsRefused(): void
    {
        $artifact = $this->createArtifact();
        unset($artifact['groups'][0]['identifier']);

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * Two entries under one key would silently drop one of them, which is worse than refusing the
     * file.
     */
    public function testASectionNamingTheSameEntryTwiceIsRefused(): void
    {
        $artifact = $this->createArtifact();
        $artifact['groups'][] = $artifact['groups'][0];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * A section carried twice is read the way decoding the whole file reads it: the later copy
     * replaces the earlier one, and nothing of the earlier one stays behind.
     */
    public function testASectionCarriedTwiceTakesTheLaterCopyAsJsonDecodeDoes(): void
    {
        $artifact = $this->createArtifact();
        $earlier = [
            ['identifier' => '01EARLY', 'name' => 'Earlier', 'description' => null],
            ['identifier' => self::GROUP_IDENTIFIER, 'name' => 'Earlier copy', 'description' => null],
        ];
        $json = substr($this->encode(['groups' => $earlier] + $artifact), 0, -1)
            . ',"groups":' . $this->encode($artifact['groups']) . '}';

        $document = ArtifactFile::parse($json);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            array_column($decoded['groups'], null, 'identifier'),
            ArtifactFile::entries($document, ArtifactSection::GROUPS)
        );
        $this->assertSame([self::GROUP_IDENTIFIER], array_keys(ArtifactFile::entries($document, ArtifactSection::GROUPS)));
    }

    /**
     * The reader ends every list section, so an end event must not be read as a plain value.
     */
    public function testAValidArtifactWithNonEmptyListSectionsParses(): void
    {
        $document = ArtifactFile::parse($this->encode($this->createArtifact()));

        $this->assertCount(1, ArtifactFile::entries($document, ArtifactSection::KEYS));
        $this->assertCount(1, ArtifactFile::entries($document, ArtifactSection::GROUPS));
    }

    public function testAValidArtifactWithEmptyListSectionsParses(): void
    {
        $artifact = $this->createArtifact();
        $artifact['groups'] = [];
        $artifact['keys'] = [];
        $artifact['keyGroupRelations'] = [];

        $document = ArtifactFile::parse($this->encode($artifact));

        $this->assertSame([], ArtifactFile::entries($document, ArtifactSection::GROUPS));
        $this->assertSame([], ArtifactFile::entries($document, ArtifactSection::KEYS));
    }

    public function testASectionCarriedAsAListThenAsNullIsUnseenAndRefused(): void
    {
        $artifact = $this->createArtifact();
        $json = substr($this->encode($artifact), 0, -1) . ',"groups":null}';

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($json);
    }

    /**
     * The three per assignment columns are written only when the entry supplies them, so the parser
     * has to keep an omitted field apart from one supplied as null - which is what the model's own
     * initialized guards gate the write on.
     */
    public function testAnOmittedPerAssignmentFieldIsNotSupplied(): void
    {
        $assignment = (ArtifactFile::parser())->readAssignmentEntry([
            'group' => self::GROUP_IDENTIFIER,
            'key' => self::KEY_IDENTIFIER,
            'sorter' => 1,
            'mandatory' => false,
        ]);

        $this->assertFalse($assignment->isMetadataSupplied());
        $this->assertFalse($assignment->isDefinitionOverrideSupplied());
        $this->assertFalse($assignment->isSubGroupSupplied());
    }

    /**
     * The pairs of a key follow the rule of the per assignment columns: left out they are not
     * supplied, carried as null they are supplied and clear, carried as an object they replace.
     */
    public function testTheKeyPairsKeepAnOmittedMemberApartFromANull(): void
    {
        $base = [
            'identifier' => self::KEY_IDENTIFIER,
            'name' => 'weight',
            'type' => 'input',
        ];
        $parser = ArtifactFile::parser();

        $omitted = $parser->readKeyEntry($base);
        $this->assertFalse($omitted->isCustomMetadataSupplied());

        $null = $parser->readKeyEntry([...$base, 'customMetadata' => null]);
        $this->assertTrue($null->isCustomMetadataSupplied());
        $this->assertNull($null->getCustomMetadata());

        $pairs = $parser->readKeyEntry([...$base, 'customMetadata' => ['indexed' => 'yes']]);
        $this->assertTrue($pairs->isCustomMetadataSupplied());
        $this->assertSame(['indexed' => 'yes'], $pairs->getCustomMetadata());
    }

    public function testAPerAssignmentFieldSuppliedAsNullIsSupplied(): void
    {
        $assignment = (ArtifactFile::parser())->readAssignmentEntry([
            'group' => self::GROUP_IDENTIFIER,
            'key' => self::KEY_IDENTIFIER,
            'metadata' => null,
            'definitionOverride' => null,
            'subGroup' => null,
        ]);

        $this->assertTrue($assignment->isMetadataSupplied());
        $this->assertTrue($assignment->isDefinitionOverrideSupplied());
        $this->assertTrue($assignment->isSubGroupSupplied());
        $this->assertNull($assignment->getMetadata());
        $this->assertSame(0, $assignment->getSorter());
    }

    /**
     * A value of the wrong shape is refused rather than read as the default an absent field stands
     * for: read as a default, `"name": 17` renames the group to "17", `"enabled": "true"` disables
     * the key it was meant to enable, and `"mandatory": "true"` clears the constraint it was meant
     * to set - every one of them a change, under a file that is wrong rather than a file that says
     * so.
     *
     * @dataProvider wronglyShapedEntries
     *
     * @param array<string, mixed> $overrides
     */
    public function testAFieldSuppliedInTheWrongShapeIsRefused(string $section, array $overrides): void
    {
        $artifact = $this->createArtifact();
        $artifact[$section][0] = [...$artifact[$section][0], ...$overrides];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public function wronglyShapedEntries(): array
    {
        return [
            'a group named with a number' => ['groups', ['name' => 17]],
            'an empty group name' => ['groups', ['name' => '']],
            'a group description that is not a string' => ['groups', ['description' => 17]],
            'a key enabled flag that is a string' => ['keys', ['enabled' => 'true']],
            'a key title that is not a string' => ['keys', ['title' => 17]],
            'a key type that is missing' => ['keys', ['type' => null]],
            'a key definition that is not an object' => ['keys', ['definition' => 'input']],
            'a key localized flag that is a string' => ['keys', ['localized' => 'true']],
            'a key localized flag that is a number' => ['keys', ['localized' => 1]],
            'a mandatory flag that is a string' => ['keyGroupRelations', ['mandatory' => 'true']],
            'a sorter that is a string' => ['keyGroupRelations', ['sorter' => '1']],
            'a sub group that is not a string' => ['keyGroupRelations', ['subGroup' => 17]],
            'group pairs that are a string' => ['groups', ['customMetadata' => 'erp']],
            'key pairs that are a number' => ['keys', ['customMetadata' => 5]],
        ];
    }

    /**
     * The pairs of every entity section are an object or null, wherever the file puts them.
     *
     * @dataProvider entitySectionProvider
     */
    public function testEntityPairsThatAreNotAnObjectAreRefused(string $section): void
    {
        $artifact = $this->createArtifact();
        $artifact[$section][] = [
            'identifier' => '01ENTITY',
            'name' => 'Entity',
            'description' => null,
            'customMetadata' => 'erp',
        ];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * @dataProvider entitySectionProvider
     */
    public function testEntityPairsThatAreAnObjectOrNullAreAccepted(string $section): void
    {
        $artifact = $this->createArtifact();
        $artifact[$section][] = [
            'identifier' => '01ENTITY',
            'name' => 'Entity',
            'customMetadata' => ['indexed' => 'yes'],
        ];
        $artifact[$section][] = ['identifier' => '01OTHER', 'name' => 'Other', 'customMetadata' => null];

        $document = ArtifactFile::parse($this->encode($artifact));

        $entries = ArtifactFile::entries($document, ArtifactSection::from($section));

        $this->assertSame(['indexed' => 'yes'], $entries['01ENTITY']['customMetadata']);
        $this->assertNull($entries['01OTHER']['customMetadata']);
    }

    /**
     * `OPTIONAL_OBJECT` means an object, and a JSON list is not one. The file carries it as a PHP
     * array, so `is_array()` alone let `"customMetadata": ["erp"]` through the only gate in front
     * of apply and wrote a list into a column every reader takes for a map of pairs.
     *
     * @dataProvider entitySectionProvider
     */
    public function testEntityPairsSuppliedAsAJsonListAreRefused(string $section): void
    {
        $artifact = $this->createArtifact();
        $artifact[$section][] = [
            'identifier' => '01ENTITY',
            'name' => 'Entity',
            'description' => null,
            'customMetadata' => ['erp'],
        ];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * The `{}` and `[]` distinction, decided deliberately: `json_decode` hands both back as the
     * same empty array, so the empty object the artifact may legitimately carry stays accepted.
     *
     * @dataProvider entitySectionProvider
     */
    public function testEmptyEntityPairsAreAcceptedAsTheDecodedEmptyObject(string $section): void
    {
        $artifact = $this->createArtifact();
        $artifact[$section][] = ['identifier' => '01ENTITY', 'name' => 'Entity', 'customMetadata' => []];

        $document = ArtifactFile::parse($this->encode($artifact));

        $this->assertSame([], ArtifactFile::entries($document, ArtifactSection::from($section))['01ENTITY']['customMetadata']);
    }

    /**
     * The key section asks the same question, and the key reader is reachable on its own.
     */
    public function testKeyPairsSuppliedAsAJsonListAreRefused(): void
    {
        $entry = [
            'identifier' => self::KEY_IDENTIFIER,
            'name' => 'weight',
            'type' => 'input',
            'customMetadata' => ['erp'],
        ];

        $artifact = $this->createArtifact();
        $artifact['keys'][0]['customMetadata'] = ['erp'];

        $parser = ArtifactFile::parser();

        try {
            $parser->readKeyEntry($entry);
            $this->fail('Expected the key reader to refuse the list shaped pairs.');
        } catch (InvalidArgumentException) {
            // the reader guards the field it reads
        }

        $this->expectException(InvalidArgumentException::class);

        $parser->parse($this->encode($artifact));
    }

    public function testEmptyKeyPairsAreAcceptedAndSupplied(): void
    {
        $entry = (ArtifactFile::parser())->readKeyEntry([
            'identifier' => self::KEY_IDENTIFIER,
            'name' => 'weight',
            'type' => 'input',
            'customMetadata' => [],
        ]);

        $this->assertTrue($entry->isCustomMetadataSupplied());
        $this->assertSame([], $entry->getCustomMetadata());
    }

    /**
     * Two of the three per assignment columns carry the same `object` contract - `subGroup` is a
     * string - and they go through the same shape table, so the refusal reaches them too.
     *
     * @dataProvider assignmentObjectFieldProvider
     */
    public function testAssignmentObjectFieldsSuppliedAsAJsonListAreRefused(string $field): void
    {
        $artifact = $this->createArtifact();
        $artifact['keyGroupRelations'][0][$field] = ['erp'];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function assignmentObjectFieldProvider(): array
    {
        return [
            'metadata' => ['metadata'],
            'definitionOverride' => ['definitionOverride'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function entitySectionProvider(): array
    {
        return [
            'sub groups' => ['subGroups'],
            'collections' => ['collections'],
            'groups' => ['groups'],
        ];
    }

    /**
     * The readers are reachable on their own, so each guards the fields it reads rather than
     * trusting that the file went through {@see ArtifactParser::parse()} first.
     */
    public function testANonBooleanEnabledFlagIsRefusedByTheKeyReader(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (ArtifactFile::parser())->readKeyEntry([
            'identifier' => self::KEY_IDENTIFIER,
            'name' => 'weight',
            'type' => 'input',
            'enabled' => 'true',
        ]);
    }

    public function testANonBooleanMandatoryFlagIsRefusedByTheAssignmentReader(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (ArtifactFile::parser())->readAssignmentEntry([
            'group' => self::GROUP_IDENTIFIER,
            'key' => self::KEY_IDENTIFIER,
            'mandatory' => 'true',
        ]);
    }

    /**
     * A key row whose `enabled` column was never written reads as disabled, which is what it is.
     */
    public function testAKeyEntryWithoutAnEnabledFlagReadsAsDisabled(): void
    {
        $key = (ArtifactFile::parser())->readKeyEntry([
            'identifier' => self::KEY_IDENTIFIER,
            'name' => 'weight',
            'type' => 'input',
            'enabled' => null,
        ]);

        $this->assertFalse($key->isEnabled());
        $this->assertNull($key->getDefinition());
    }

    /**
     * `localized` is read back as the tri-state it is: an entry that leaves it out and one that
     * supplies it as null both read as no flag, which is what a file written before the flag existed
     * carries - and an explicit false stays false rather than being read as that same no flag.
     *
     * @dataProvider localizedEntryProvider
     *
     * @param array<string, mixed> $overrides
     */
    public function testTheLocalizedFlagOfAKeyEntryIsReadAsATriState(array $overrides, ?bool $expected): void
    {
        $key = (ArtifactFile::parser())->readKeyEntry([
            'identifier' => self::KEY_IDENTIFIER,
            'name' => 'weight',
            'type' => 'input',
            ...$overrides,
        ]);

        $this->assertSame($expected, $key->getLocalized());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: ?bool}>
     */
    public static function localizedEntryProvider(): array
    {
        return [
            'an absent member reads as no flag' => [[], null],
            'an explicit null reads as no flag' => [['localized' => null], null],
            'an explicit true reads as true' => [['localized' => true], true],
            'an explicit false reads as false' => [['localized' => false], false],
        ];
    }

    /**
     * The reader guards the field on its own, the way it guards `enabled`.
     */
    public function testANonBooleanLocalizedFlagIsRefusedByTheKeyReader(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (ArtifactFile::parser())->readKeyEntry([
            'identifier' => self::KEY_IDENTIFIER,
            'name' => 'weight',
            'type' => 'input',
            'localized' => 'true',
        ]);
    }

    /**
     * The whole file is refused rather than one entry dropped: an unparseable locale segment is a
     * converter's mistake, and an import that half succeeded would write a store whose translated
     * text is silently incomplete.
     */
    public function testAnUnparseableLocaleSegmentIsRefused(): void
    {
        $artifact = $this->createArtifact();
        $artifact['keys'][0]['customMetadata'] = [
            MetadataLabelCodecInterface::DESCRIPTION_PREFIX . 'DESCRIPTION_DE' => 'Gewicht',
        ];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * The refusal names the key and its segment, because the fix is in the file.
     */
    public function testTheRefusalNamesTheOffendingKey(): void
    {
        $artifact = $this->createArtifact();
        $artifact['groups'][0]['customMetadata'] = [
            MetadataLabelCodecInterface::TITLE_PREFIX . 'Spalte 4' => 'Masse',
        ];

        $this->expectExceptionMessageMatches('/Spalte 4/');

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * A locale the installation has not enabled is accepted verbatim; nothing but the shape of the
     * segment is asked.
     */
    public function testALocaleTheInstallationHasNotEnabledIsAccepted(): void
    {
        $artifact = $this->createArtifact();
        $artifact['keys'][0]['customMetadata'] = [
            MetadataLabelCodecInterface::TITLE_PREFIX . 'vc' => 'Luxmeter',
        ];

        $entries = ArtifactFile::entries(ArtifactFile::parse($this->encode($artifact)), ArtifactSection::KEYS);
        $labels = (ArtifactFile::parser())->readMetadataLabels($entries[self::KEY_IDENTIFIER], ArtifactSection::KEYS);

        $this->assertSame('vc', $labels[0]->getLanguage());
        $this->assertSame('Luxmeter', $labels[0]->getTitle());
    }

    /**
     * A bare `title.<x>` is free-form metadata and stays in the map the row is written from.
     */
    public function testAFreeFormTitleKeyStaysInTheMetadataMap(): void
    {
        $artifact = $this->createArtifact();
        $artifact['keys'][0]['customMetadata'] = ['title.de' => 'saddsa', 'title.vc' => 'eferwrerw'];

        $entries = ArtifactFile::entries(ArtifactFile::parse($this->encode($artifact)), ArtifactSection::KEYS);
        $parser = ArtifactFile::parser();

        $this->assertSame(
            ['title.de' => 'saddsa', 'title.vc' => 'eferwrerw'],
            $parser->readCustomMetadata($entries[self::KEY_IDENTIFIER], ArtifactSection::KEYS)
        );
        $this->assertSame([], $parser->readMetadataLabels($entries[self::KEY_IDENTIFIER], ArtifactSection::KEYS));
    }

    public function testOptionLabelsAreReadPerOptionValueAndLanguage(): void
    {
        $artifact = $this->createArtifact();
        $artifact['keys'][0][self::OPTION_LABELS] = ['0.001 Ix' => ['de' => '0,001 Lux'], self::OPTION_VALUE => ['fr' => 'Métal']];

        $entries = ArtifactFile::entries(ArtifactFile::parse($this->encode($artifact)), ArtifactSection::KEYS);

        $this->assertSame(
            ['0.001 Ix' => ['de' => '0,001 Lux'], self::OPTION_VALUE => ['fr' => 'Métal']],
            (ArtifactFile::parser())->readOptionLabels($entries[self::KEY_IDENTIFIER])
        );
    }

    public function testAnOptionLabelUnderAnUnparseableLocaleIsRefused(): void
    {
        $artifact = $this->createArtifact();
        $artifact['keys'][0][self::OPTION_LABELS] = [self::OPTION_VALUE => ['DESCRIPTION_DE' => 'Leichtmetall']];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    public function testAnOptionLabelThatIsNotAnObjectIsRefused(): void
    {
        $artifact = $this->createArtifact();
        $artifact['keys'][0][self::OPTION_LABELS] = [self::OPTION_VALUE => 'Leichtmetall'];

        $this->expectException(InvalidArgumentException::class);

        ArtifactFile::parse($this->encode($artifact));
    }

    /**
     * @return array<string, mixed>
     */
    private function createArtifact(): array
    {
        return [
            'store' => [
                'identifier' => self::STORE_IDENTIFIER,
                'name' => 'ETIM',
                'description' => 'The ETIM classification',
            ],
            'subGroups' => [],
            'collections' => [],
            'groups' => [
                ['identifier' => self::GROUP_IDENTIFIER, 'name' => 'Measurements', 'description' => null],
            ],
            'keys' => [
                [
                    'identifier' => self::KEY_IDENTIFIER,
                    'name' => 'weight',
                    'title' => 'Weight',
                    'description' => null,
                    'type' => 'input',
                    'definition' => ['fieldtype' => 'input', 'title' => 'Weight'],
                    'enabled' => true,
                ],
            ],
            'collectionGroupRelations' => [],
            'keyGroupRelations' => [
                [
                    'group' => self::GROUP_IDENTIFIER,
                    'key' => self::KEY_IDENTIFIER,
                    'sorter' => 1,
                    'mandatory' => false,
                    'metadata' => null,
                    'definitionOverride' => null,
                    'subGroup' => null,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $artifact
     */
    private function encode(array $artifact): string
    {
        return json_encode($artifact, JSON_THROW_ON_ERROR);
    }
}
