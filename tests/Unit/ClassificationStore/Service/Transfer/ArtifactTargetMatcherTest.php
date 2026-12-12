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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactAssignmentEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryStoreInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactKeyEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactTargetMatcher;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ScopedKeyAssignment;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use function array_fill;
use function array_filter;
use function array_map;
use function array_merge;
use function count;
use function iterator_to_array;
use function min;
use function range;
use function str_starts_with;

/**
 * The half of an apply that decides nothing: which row an entry describes, whether that row
 * already says what the entry says, and how the store's rows are walked while it is answered.
 *
 * @internal
 */
final class ArtifactTargetMatcherTest extends Unit
{
    private const int CHUNK_SIZE = 200;

    private const string IDENTIFIER = '01GROUP';

    private const string NAME = 'Measurements';

    private InMemoryKeyLocalizationResolver $keyLocalizationResolver;

    public function _before(): void
    {
        $this->keyLocalizationResolver = new InMemoryKeyLocalizationResolver();
    }

    /**
     * The identifier is the identity. A row that carries one is never matched by name, so a file
     * that does not name it leaves it alone instead of overwriting the row that happens to share
     * its label.
     */
    public function testARowWithAnIdentifierIsMatchedByItAlone(): void
    {
        $entries = $this->createEntries([self::IDENTIFIER => ['name' => self::NAME]]);

        $matched = $this->createTargetMatcher()->matchEntries($entries, ArtifactSection::GROUPS, [
            $this->createNamedGroup(1, self::IDENTIFIER, 'Another name'),
            $this->createNamedGroup(2, '01OTHER', self::NAME),
        ]);

        $this->assertSame(self::IDENTIFIER, $matched[0]?->getEntryKey());
        $this->assertNull($matched[1]);
    }

    /**
     * A row that carries no identifier is the only row a name may match - the row an identifier is
     * adopted onto - and the names are compared the way the database compares them.
     */
    public function testARowWithoutAnIdentifierIsMatchedByNameCaseInsensitively(): void
    {
        $entries = $this->createEntries([self::IDENTIFIER => ['name' => self::NAME]]);

        $matched = $this->createTargetMatcher()->matchEntries($entries, ArtifactSection::GROUPS, [
            $this->createNamedGroup(1, null, 'MEASUREMENTS'),
            $this->createNamedGroup(2, null, 'Logistics'),
        ]);

        $this->assertSame(self::IDENTIFIER, $matched[0]?->getEntryKey());
        $this->assertNull($matched[1]);
    }

    /**
     * A name answers with one entry, the first in the file, and a value that is not a name at all
     * is no entry of it.
     */
    public function testTheNameLookupKeepsTheFirstEntryAndSkipsWhatIsNotAName(): void
    {
        $entries = $this->createEntries([
            'first' => ['name' => self::NAME],
            'second' => ['name' => 'measurements'],
            'third' => ['name' => null],
            'fourth' => [],
        ]);

        $matched = $this->createTargetMatcher()->matchEntries($entries, ArtifactSection::GROUPS, [
            $this->createNamedGroup(1, null, 'MEASUREMENTS'),
        ]);

        $this->assertSame('first', $matched[0]?->getEntryKey());
    }

    /**
     * Nothing is walked before the store is known, which is the state a dry run of a file for an
     * installation that does not carry the store yet is in.
     */
    public function testNothingIsWalkedWhileTheStoreIsUnknown(): void
    {
        $calls = 0;
        $walk = static function () use (&$calls): array {
            $calls++;

            return [];
        };

        $walked = iterator_to_array(($this->createTargetMatcher())->walkTargetChunksByIdCursor(
            $this->createContext(null),
            $walk
        ));

        $this->assertSame([], $walked);
        $this->assertSame(0, $calls);
    }

    /**
     * A full chunk means there may be more; the cursor each next chunk is taken after is the id of
     * the last row handed back, so a row an adopted identifier reordered is not walked twice.
     */
    public function testAFullChunkIsFollowedByTheNextOneTakenAfterItsLastId(): void
    {
        $chunks = [];
        $walk = function (int $afterId, int $limit) use (&$chunks): array {
            $chunks[] = $afterId;

            return $afterId === 0 ? $this->createGroups($limit) : [$this->createGroup(9_000)];
        };

        $walked = array_merge(...iterator_to_array(
            ($this->createTargetMatcher())->walkTargetChunksByIdCursor($this->createContext(1), $walk)
        ));

        $this->assertCount(self::CHUNK_SIZE + 1, $walked);
        $this->assertSame([0, self::CHUNK_SIZE], $chunks);
    }

    /**
     * The spill is asked once per walked chunk and never once per row: for N rows the lookups
     * follow N / C, whatever C the walk is given.
     *
     * @dataProvider chunkSizeProvider
     */
    public function testTheSpillLookupsFollowTheChunkCountAndNotTheRowCount(int $chunkSize, int $lookups): void
    {
        $rows = 450;
        $log = [];
        $spill = new RecordingArtifactEntryStore(new InMemoryArtifactEntryStore(), $log);
        $matcher = new ArtifactTargetMatcher($this->keyLocalizationResolver, $chunkSize);
        $walk = fn (int $afterId, int $limit): array => array_map(
            fn (int $id): GroupConfig => $this->createNamedGroup($id, '01G' . $id, 'Group'),
            $afterId >= $rows ? [] : range($afterId + 1, min($afterId + $limit, $rows))
        );
        $walked = 0;

        foreach ($matcher->walkTargetChunksByIdCursor($this->createContext(1), $walk) as $targets) {
            $walked += count($targets);
            $matcher->matchEntries($spill, ArtifactSection::GROUPS, $targets);
        }

        $this->assertSame($rows, $walked);
        $this->assertCount($lookups, array_filter($log, static fn (string $call): bool => str_starts_with($call, 'spill.findByKeys')));
        $this->assertSame([], array_filter($log, static fn (string $call): bool => str_starts_with($call, 'spill.findByNames')));
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function chunkSizeProvider(): array
    {
        return [
            'a chunk of 50' => [50, 9],
            'a chunk of 200' => [200, 3],
        ];
    }

    /**
     * A relation has no single row id, so the cursor each next chunk is taken after is the whole
     * last row handed back - never a count of the rows already seen, which a deletion elsewhere
     * would make resume past a row that moved. A chunk that is not full stops the walk.
     */
    public function testTheRelationWalkIsTakenAfterTheLastRowAndStopsOnAShortChunk(): void
    {
        $cursors = [];
        $walk = function (?ScopedKeyAssignment $after, int $limit) use (&$cursors): array {
            $cursors[] = $after?->getKeyIdentifier();

            return $after === null ? $this->createAssignments($limit) : [];
        };

        $walked = array_merge(...iterator_to_array(
            ($this->createTargetMatcher())->walkTargetChunksByRowCursor($this->createContext(1), $walk)
        ));

        $this->assertCount(self::CHUNK_SIZE, $walked);
        $this->assertSame([null, '01KEY' . (self::CHUNK_SIZE - 1)], $cursors);
    }

    /**
     * An absent description and an empty one are the same stored value, so a file that writes one
     * where the row carries the other is not a change.
     */
    public function testAnAbsentDescriptionAndAnEmptyOneDescribeTheSameEntity(): void
    {
        $matcher = $this->createTargetMatcher();

        $this->assertTrue($matcher->describesSameEntity(self::NAME, null, self::NAME, ''));
        $this->assertTrue($matcher->describesSameEntity(self::NAME, '', self::NAME, null));
        $this->assertFalse($matcher->describesSameEntity(self::NAME, 'Sizes', self::NAME, null));
        $this->assertFalse($matcher->describesSameEntity('Logistics', null, self::NAME, null));
    }

    /**
     * The key's definition is compared as the structure it holds rather than as the text it is
     * stored as - whitespace in the stored blob is not a change. The comparison is the identity of
     * two decoded arrays, so it is as order sensitive as the export that wrote them: a file whose
     * definition carries the same properties in another order is reported as an update, which
     * re-writes the same value rather than losing one.
     */
    public function testTheKeyDefinitionIsComparedAsAStructure(): void
    {
        $matcher = $this->createTargetMatcher();
        $target = $this->createKey('{ "title": "Weight", "fieldtype": "input" }');

        $this->assertTrue(
            $matcher->describesSameKey($target, $this->createKeyEntry(['title' => 'Weight', 'fieldtype' => 'input']))
        );
        $this->assertFalse($matcher->describesSameKey($target, $this->createKeyEntry(['fieldtype' => 'select'])));
    }

    public function testAKeyWhoseEnabledFlagDiffersIsNotTheSameKey(): void
    {
        $matcher = $this->createTargetMatcher();
        $target = $this->createKey('{"fieldtype":"input"}', enabled: false);

        $this->assertFalse($matcher->describesSameKey($target, $this->createKeyEntry(['fieldtype' => 'input'])));
    }

    /**
     * `localized` is compared as the tri-state it is, so a file whose only change is that flag
     * reports the key as updated - and the three states stay three. Collapsing the stored NULL into
     * `false` would make a key that states nothing look like one flagged not localized, and a file
     * flagging it false would then write nothing.
     *
     * @dataProvider localizedComparisonProvider
     */
    public function testTheLocalizedFlagIsComparedAsATriState(
        ?bool $stored,
        ?bool $entry,
        bool $sameKey
    ): void {
        $target = $this->createKey('{"fieldtype":"input"}', localized: $stored);

        $this->assertSame(
            $sameKey,
            $this->createTargetMatcher()->describesSameKey(
                $target,
                $this->createKeyEntry(['fieldtype' => 'input'], $entry)
            )
        );
    }

    /**
     * @return array<string, array{0: ?bool, 1: ?bool, 2: bool}>
     */
    public static function localizedComparisonProvider(): array
    {
        return [
            'nothing stored and nothing in the file' => [null, null, true],
            'nothing stored against an explicit false' => [null, false, false],
            'nothing stored against an explicit true' => [null, true, false],
            'false stored against nothing in the file' => [false, null, false],
            'false stored against an explicit false' => [false, false, true],
            'true stored against an explicit false' => [true, false, false],
            'true stored against an explicit true' => [true, true, true],
        ];
    }

    /**
     * On a core that does not carry the flag the column is not compared at all: it reads null
     * whatever the key says and a write of it goes nowhere, so comparing would report every entry
     * that carries `localized: true` or `false` as a change the apply cannot make - each apply would
     * save the key again and report UPDATED, and deploying one file twice would never be a no-op.
     * Everything else about the key is still compared.
     *
     * @dataProvider localizedFlagProvider
     */
    public function testACoreWithoutTheFlagDoesNotCompareIt(?bool $entry): void
    {
        $this->keyLocalizationResolver = new InMemoryKeyLocalizationResolver(false);
        $matcher = $this->createTargetMatcher();
        $target = $this->createKey('{"fieldtype":"input"}', localized: true);

        $this->assertTrue(
            $matcher->describesSameKey($target, $this->createKeyEntry(['fieldtype' => 'input'], $entry))
        );
        $this->assertFalse(
            $matcher->describesSameKey($target, $this->createKeyEntry(['fieldtype' => 'textarea'], $entry))
        );
    }

    /**
     * @return array<string, array{0: ?bool}>
     */
    public static function localizedFlagProvider(): array
    {
        return [
            'the file flags the key localized' => [true],
            'the file flags the key not localized' => [false],
            'the file states no flag' => [null],
        ];
    }

    /**
     * A per assignment column the entry leaves out is not written, so it is not compared either -
     * which is what keeps a file that says nothing about it from re-writing the row every deploy.
     */
    public function testAnOmittedPerAssignmentColumnIsNotCompared(): void
    {
        $matcher = $this->createTargetMatcher();
        $target = new KeyGroupRelation();
        $target->setSorter(1);
        $target->setMandatory(false);
        $target->setSubGroup('01SUBGROUP');

        $this->assertTrue($matcher->describesSameAssignment($target, $this->createAssignmentEntry()));
        $this->assertFalse(
            $matcher->describesSameAssignment($target, $this->createAssignmentEntry(subGroup: null, supplied: true))
        );
        $this->assertTrue(
            $matcher->describesSameAssignment(
                $target,
                $this->createAssignmentEntry(subGroup: '01SUBGROUP', supplied: true)
            )
        );
    }

    public function testAnAssignmentWhoseSorterDiffersIsNotTheSameAssignment(): void
    {
        $target = new KeyGroupRelation();
        $target->setSorter(2);
        $target->setMandatory(false);

        $this->assertFalse(
            ($this->createTargetMatcher())->describesSameAssignment($target, $this->createAssignmentEntry())
        );
    }

    /**
     * An entry whose only difference from the row is its pairs is a change, so it is written; an
     * entry that omits them is not compared, because it does not write them either, and an explicit
     * null against stored pairs is a change that clears them.
     */
    public function testTheEntityPairsAreComparedOnlyWhereTheEntrySuppliesThem(): void
    {
        $matcher = $this->createTargetMatcher();
        $stored = ['source' => 'erp'];

        $this->assertFalse(
            $matcher->describesSameEntity(self::NAME, null, self::NAME, null, $stored, true, ['source' => 'plm'])
        );
        $this->assertFalse($matcher->describesSameEntity(self::NAME, null, self::NAME, null, $stored, true, null));
        $this->assertFalse($matcher->describesSameEntity(self::NAME, null, self::NAME, null, null, true, $stored));
        $this->assertTrue($matcher->describesSameEntity(self::NAME, null, self::NAME, null, $stored, true, $stored));
        $this->assertTrue($matcher->describesSameEntity(self::NAME, null, self::NAME, null, $stored));
        $this->assertTrue($matcher->describesSameEntity(self::NAME, null, self::NAME, null, null, true, []));
    }

    public function testTheKeyPairsAreComparedOnlyWhereTheEntrySuppliesThem(): void
    {
        $matcher = $this->createTargetMatcher();
        $target = $this->createKey('{"fieldtype":"input"}');
        $target->setCustomMetadata(['source' => 'erp']);
        $definition = ['fieldtype' => 'input'];

        $this->assertFalse($matcher->describesSameKey(
            $target,
            $this->createKeyEntry($definition, customMetadata: ['source' => 'plm'], customMetadataSupplied: true)
        ));
        $this->assertFalse($matcher->describesSameKey(
            $target,
            $this->createKeyEntry($definition, customMetadata: null, customMetadataSupplied: true)
        ));
        $this->assertTrue($matcher->describesSameKey(
            $target,
            $this->createKeyEntry($definition, customMetadata: ['source' => 'erp'], customMetadataSupplied: true)
        ));
        $this->assertTrue($matcher->describesSameKey($target, $this->createKeyEntry($definition)));
    }

    public function testAValueThatIsNotAStringReadsAsNone(): void
    {
        $matcher = $this->createTargetMatcher();

        $this->assertSame('Sizes', $matcher->readNullableString(['description' => 'Sizes'], 'description'));
        $this->assertNull($matcher->readNullableString(['description' => null], 'description'));
        $this->assertNull($matcher->readNullableString([], 'description'));
    }

    /**
     * @param array<string, array<string, mixed>> $entries
     */
    private function createEntries(array $entries): ArtifactEntryStoreInterface
    {
        $store = new InMemoryArtifactEntryStore();

        foreach ($entries as $entryKey => $entry) {
            $store->add(ArtifactSection::GROUPS, $entryKey, $entry['name'] ?? null, $entry);
        }

        return $store;
    }

    private function createNamedGroup(int $id, ?string $identifier, string $name): GroupConfig
    {
        $group = new GroupConfig();
        $group->setId($id);
        if ($identifier !== null) {
            $group->setIdentifier($identifier);
        }

        $group->setName($name);

        return $group;
    }

    private function createContext(?int $storeId): ApplyContext
    {
        $context = new ApplyContext(true, new ApplyReport());
        $context->setStoreId($storeId);

        return $context;
    }

    /**
     * @return GroupConfig[]
     */
    private function createGroups(int $count): array
    {
        $groups = [];
        foreach (array_fill(0, $count, null) as $index => $nothing) {
            $groups[] = $this->createGroup($index + 1);
        }

        return $groups;
    }

    private function createGroup(int $id): GroupConfig
    {
        $group = new GroupConfig();
        $group->setId($id);
        $group->setName(self::NAME);

        return $group;
    }

    /**
     * @return ScopedKeyAssignment[]
     */
    private function createAssignments(int $count): array
    {
        $assignments = [];
        foreach (array_fill(0, $count, null) as $index => $nothing) {
            $assignments[] = new ScopedKeyAssignment(new KeyGroupRelation(), '01GROUP', '01KEY' . $index);
        }

        return $assignments;
    }

    private function createTargetMatcher(): ArtifactTargetMatcher
    {
        return new ArtifactTargetMatcher($this->keyLocalizationResolver);
    }

    private function createKey(string $definition, bool $enabled = true, ?bool $localized = null): KeyConfig
    {
        $key = new KeyConfig();
        $key->setName('weight');
        $key->setTitle('Weight');
        $key->setType('input');
        $key->setDefinition($definition);
        $key->setEnabled($enabled);
        $this->keyLocalizationResolver->setLocalized($key, $localized);

        return $key;
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<string, mixed>|null $customMetadata
     */
    private function createKeyEntry(
        array $definition,
        ?bool $localized = null,
        ?array $customMetadata = null,
        bool $customMetadataSupplied = false,
    ): ArtifactKeyEntry {
        return new ArtifactKeyEntry(
            '01KEY',
            'weight',
            'Weight',
            null,
            'input',
            $definition,
            true,
            $localized,
            $customMetadata,
            $customMetadataSupplied
        );
    }

    private function createAssignmentEntry(?string $subGroup = null, bool $supplied = false): ArtifactAssignmentEntry
    {
        return new ArtifactAssignmentEntry(
            '01GROUP',
            '01KEY',
            1,
            false,
            null,
            null,
            $subGroup,
            false,
            false,
            $supplied
        );
    }
}
