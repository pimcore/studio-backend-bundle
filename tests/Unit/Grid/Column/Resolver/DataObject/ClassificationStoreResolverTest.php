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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Grid\Column\Resolver\DataObject;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\LocalizedFieldResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ColumnReferenceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\EngineCapabilityGuard;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyLocalizationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyRelationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\QualifiedValueParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\QualifiedValueSerializer;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\InheritanceData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\CoreElementColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\DataObject\ClassificationStoreResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\Column;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnData;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\QualifiedColumnValueResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\ClassificationStoreConfig;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\MultiValueServiceResolver;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore as ClassificationstoreField;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use function array_filter;
use function array_key_exists;
use function json_encode;

/**
 * @internal
 */
final class ClassificationStoreResolverTest extends Unit
{
    private const int GROUP_ID = 10;

    private const int KEY_ID = 400;

    private const string COLUMN_KEY = 'cs';

    private const string COLUMN_TYPE = 'dataobject.classificationstore';

    private const string KEY_CONFIG_CACHE_KEY = 'cs_keyconfig_' . self::KEY_ID;

    private const string INPUT_TYPE = 'input';

    private const string GROUP_IDENTIFIER = 'product-data';

    private const string KEY_IDENTIFIER = 'weight';

    private const int SECOND_KEY_ID = 401;

    private const string GROUP_ID_ATTRIBUTE = 'groupId';

    private const string KEY_ID_ATTRIBUTE = 'keyId';

    private const string EXPORT_KEY_ATTRIBUTE = 'exportKey';

    private const string VARIANT_ATTRIBUTE = 'variant';

    /**
     * @var string[]
     */
    private array $primedKeyConfigCacheKeys = [];

    protected function _after(): void
    {
        RuntimeCache::getInstance()->offsetUnset(self::KEY_CONFIG_CACHE_KEY);

        foreach ($this->primedKeyConfigCacheKeys as $cacheKey) {
            RuntimeCache::getInstance()->offsetUnset($cacheKey);
        }

        $this->primedKeyConfigCacheKeys = [];
    }

    /**
     * A stale saved grid configuration can still contain the bare classification store field column.
     * It must load as an empty cell instead of failing the whole grid request.
     */
    public function testResolveForCoreElementReturnsEmptyDataForBareColumn(): void
    {
        $result = $this->createResolver()->resolveForCoreElement(
            $this->createBareColumn(),
            $this->makeObject()
        );

        $this->assertNull($result->getValue());
        $this->assertSame(self::COLUMN_KEY, $result->getKey());
        $this->assertSame(self::COLUMN_TYPE, $result->getFieldType());
    }

    public function testResolveForExportReturnsEmptyDataForBareColumn(): void
    {
        $result = $this->createResolver()->resolveForExport(
            $this->createBareColumn(),
            $this->makeObject(),
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertNull($result->getValue());
        $this->assertSame(self::COLUMN_KEY, $result->getKey());
        $this->assertSame(self::COLUMN_TYPE, $result->getFieldType());
    }

    /**
     * One grid cell holds one value, so a `multiValue` key serving a list of qualified ones shows its
     * default slot rather than being handed the whole list - the cell is typed on the key's own field
     * type, which cannot render a list of entry objects.
     *
     * @dataProvider cellValueProvider
     *
     * @param array<string, mixed> $declaration
     *
     * @throws Exception
     */
    public function testACellShowsTheDefaultSlotOfTheKeysSlot(
        string $type,
        array $declaration,
        mixed $normalized,
        mixed $expected
    ): void {
        $this->primeKeyConfig($declaration, $type);

        $result = $this->createResolver($normalized)->resolveForCoreElement(
            $this->createKeyColumn(),
            $this->makeObject(['getId' => 1])
        );

        $this->assertSame($expected, $result->getValue());
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: mixed, 3: mixed}>
     */
    public static function cellValueProvider(): array
    {
        $multiValue = MultiValueServiceResolver::MULTI_VALUE_TYPE;
        $declaring = ['variants' => ['metric', 'imperial']];
        $plain = ['fieldtype' => 'input'];

        return [
            // one plain value per variant column, never an entry list
            'a list of qualified entries' => [
                $multiValue,
                $declaring,
                [['v' => '176', 'var' => 'imperial'], ['v' => '80']],
                '80',
            ],
            'an empty qualified slot' => [$multiValue, $declaring, null, null],
            // every key that is not of type `multiValue` keeps reaching the cell untouched
            'a single value' => [self::INPUT_TYPE, $plain, '80', '80'],
            'a multi select value' => [self::INPUT_TYPE, $plain, ['red', 'green'], ['red', 'green']],
            'the string zero' => [self::INPUT_TYPE, $plain, '0', '0'],
            'an empty slot' => [self::INPUT_TYPE, $plain, null, null],
            'a blob naming variants on another type' => [
                self::INPUT_TYPE,
                $declaring,
                [['v' => '176', 'var' => 'imperial'], ['v' => '80']],
                [['v' => '176', 'var' => 'imperial'], ['v' => '80']],
            ],
        ];
    }

    /**
     * The cell and the export of one `multiValue` default column show the same value: the default variant's
     * one value, and nothing where the key holds nothing or holds named variants alone. The cell is
     * handed what the object data endpoint published for the row, and the export is handed the one
     * value it injects for the same store.
     *
     * @dataProvider slotHoldingEntriesProvider
     *
     * @param array<string, array<int, mixed>> $storedVariants the values core holds, by variant
     *
     * @throws Exception
     */
    public function testTheCellAndTheExportOfOneColumnShowTheSameValue(
        mixed $published,
        array $storedVariants,
        mixed $expected
    ): void {
        $this->primeKeyConfig(
            ['variants' => ['metric', 'imperial']],
            MultiValueServiceResolver::MULTI_VALUE_TYPE
        );

        $injected = null;
        $reached = false;
        $resolver = $this->createResolver(
            $published,
            $this->createKeyFieldDefinitionResolver(),
            $this->createExportRead($injected, $reached)
        );
        $element = $this->createElementHolding($storedVariants['default'][0] ?? null, $storedVariants);

        $cell = $resolver->resolveForCoreElement($this->createKeyColumn(), $element);
        $resolver->resolveForExport($this->createKeyColumn(), $element, $this->makeEmpty(UserInterface::class));

        // the cell is the plain value, and the export formats the same one
        $this->assertSame($expected, $cell->getValue());
        $this->assertSame($expected, $injected);
    }

    /**
     * @return array<string, array{0: mixed, 1: array<string, array<int, mixed>>, 2: mixed}>
     */
    public static function slotHoldingEntriesProvider(): array
    {
        return [
            'two variants beside the default one' => [
                [['v' => '80'], ['v' => '176', 'var' => 'imperial']],
                ['default' => [0 => '80'], 'imperial' => [0 => '176']],
                '80',
            ],
            'the default one listed after a variant' => [
                [['v' => '176', 'var' => 'imperial'], ['v' => '80']],
                ['default' => [0 => '80'], 'imperial' => [0 => '176']],
                '80',
            ],
            'no default value' => [
                [['v' => '176', 'var' => 'imperial']],
                ['imperial' => [0 => '176']],
                null,
            ],
            'nothing at all' => [null, [], null],
        ];
    }

    /**
     * The value of a key that declares nothing reaches the cell and the export untouched, however
     * much it looks like a list of entries: the row of a table key whose one column is named `v`
     * holds a list of maps carrying `v`, and the key's declaration - not the shape of that value -
     * decides that this slot holds no entries to reduce.
     *
     * The declaration is asked and the value is not, which is the whole of the fix: while the shape
     * of the value decided, the row of *any* key could be read as an entry list, and this column
     * then showed the first cell of such a table in the grid and injected it into the export of a
     * key that declares no qualifier at all.
     *
     * @throws Exception
     */
    public function testAValueShapedLikeAnEntryListReachesTheCellWhole(): void
    {
        $table = [['v' => '80'], ['v' => '81']];
        $this->primeKeyConfig(['fieldtype' => 'table', 'variants' => ['metric']]);

        $injected = 'untouched';
        $reached = false;
        $resolver = $this->createResolver(
            $table,
            $this->createKeyFieldDefinitionResolver(),
            $this->createExportRead($injected, $reached)
        );
        $element = $this->createElementHolding($table);

        $cell = $resolver->resolveForCoreElement($this->createKeyColumn(), $element);
        $resolver->resolveForExport($this->createKeyColumn(), $element, $this->makeEmpty(UserInterface::class));

        $this->assertSame($table, $cell->getValue());
        // nothing is injected, so the key's own field definition reads the table itself
        $this->assertFalse($reached);
        $this->assertNull($injected);
    }

    /**
     * A key that declares nothing exports exactly as it does today: nothing is injected, so the
     * key's own field definition reads the slot itself, the way it always has.
     *
     * @throws Exception
     */
    public function testAKeyThatDeclaresNothingHasNothingInjectedIntoItsExport(): void
    {
        $this->primeKeyConfig(['fieldtype' => 'input']);

        $injected = null;
        $reached = false;
        $resolver = $this->createResolver(
            '80',
            $this->createKeyFieldDefinitionResolver(),
            $this->createExportRead($injected, $reached)
        );

        $resolver->resolveForExport(
            $this->createKeyColumn(),
            $this->createElementHolding('80'),
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertFalse($reached);
        $this->assertNull($injected);
    }

    /**
     * The other half of the guard the slot read makes: a saved column naming a field the class no
     * longer carries exports an empty cell, the way it does today, rather than failing the export
     * on a getter that is not there.
     *
     * @throws Exception
     */
    public function testAColumnNamingAFieldTheClassNoLongerHasExportsAnEmptyCell(): void
    {
        $this->primeKeyConfig(['variants' => ['metric']], MultiValueServiceResolver::MULTI_VALUE_TYPE);

        $injected = 'untouched';
        $reached = false;
        $resolver = $this->createResolver(
            null,
            $this->createKeyFieldDefinitionResolver(),
            $this->createExportRead($injected, $reached)
        );

        $result = $resolver->resolveForExport(
            $this->createKeyColumn(),
            $this->makeObject(),
            $this->makeEmpty(UserInterface::class)
        );

        // nothing is stored at a field the class does not have, so the export is never asked to format
        $this->assertFalse($reached);
        $this->assertSame('untouched', $injected);
        $this->assertSame('', $result->getValue());
    }

    /**
     * The export formats the value with the definition of the assignment, so a unit the assignment overrides
     * is the one the value is formatted with.
     *
     * @throws Exception
     */
    public function testTheExportIsFormattedByTheEffectiveDefinitionOfTheAssignment(): void
    {
        $this->primeKeyConfig(['fieldtype' => 'quantityValue', 'defaultUnit' => 'm']);
        $relation = $this->createRelation();
        $relation->setType('quantityValue');
        $relation->setDefinition('{"fieldtype":"quantityValue","defaultUnit":"m","validUnits":["m","kg"]}');
        $relation->setDefinitionOverride(['defaultUnit' => 'kg']);

        $received = null;
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getFieldDefinitionFromJson' => static function (array $definition) use (&$received): Data {
                $received = $definition;

                return new Input();
            },
        ]);
        $injected = null;
        $reached = false;
        $resolver = $this->createResolver(
            null,
            $serviceResolver,
            $this->createExportRead($injected, $reached),
            relation: $relation
        );

        $resolver->resolveForExport(
            $this->createKeyColumn(),
            $this->createElementHolding('5'),
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertSame('kg', $received['defaultUnit']);
    }

    /**
     * The key decides the bucket a cell reads: a localized key reads the column's locale, or the
     * implicit read locale without one; a key that is not localized reads the language independent
     * bucket whatever locale the column carries; a key stating no flag follows the field. The value
     * and the inheritance come from the same bucket.
     *
     * @dataProvider languageProvider
     *
     * @throws Exception
     */
    public function testACellReadsTheBucketOfTheLanguageTheKeyDecides(
        ?bool $keyFlag,
        bool $fieldLocalized,
        ?string $columnLocale,
        string $expectedBucket
    ): void {
        $this->primeKeyConfig(['fieldtype' => 'input']);
        $keyLocalization = new InMemoryKeyLocalizationResolver();
        if ($keyFlag !== null) {
            $keyLocalization->flagKeyId(self::KEY_ID, $keyFlag);
        }

        $result = $this->createLanguageResolver($keyLocalization)->resolveForCoreElement(
            $this->createColumn(['groupId' => self::GROUP_ID, 'keyId' => self::KEY_ID], $columnLocale),
            $this->createElementWithField($fieldLocalized)
        );

        $this->assertSame('value-' . $expectedBucket, $result->getValue());
        $inheritance = $result->getInheritance();
        $this->assertInstanceOf(InheritanceData::class, $inheritance);
        $this->assertSame($expectedBucket === 'de' ? 2 : 1, $inheritance->getObjectId());
    }

    /**
     * The export reads the language the cell shows: the `language` of the legacy parameters it hands
     * the data service is the resolved bucket, not the column's own locale.
     *
     * @dataProvider languageProvider
     *
     * @throws Exception
     */
    public function testAnExportCarriesTheLanguageTheCellShows(
        ?bool $keyFlag,
        bool $fieldLocalized,
        ?string $columnLocale,
        string $expectedBucket
    ): void {
        $this->primeKeyConfig(['fieldtype' => 'input']);
        $keyLocalization = new InMemoryKeyLocalizationResolver();
        if ($keyFlag !== null) {
            $keyLocalization->flagKeyId(self::KEY_ID, $keyFlag);
        }
        $language = null;
        $dataService = $this->makeEmpty(DataServiceInterface::class, [
            'getExportFieldValue' => static function (
                Concrete $element,
                Data $fieldDefinition,
                string $key,
                ?FieldContextData $contextData = null
            ) use (&$language): string {
                $language = $contextData?->getLegacyParameters()['context']['language'] ?? null;

                return '';
            },
        ]);
        $resolver = $this->createResolver(
            null,
            $this->createKeyFieldDefinitionResolver(),
            $dataService,
            gridService: $this->createLanguageGridService(),
            keyLocalizationResolver: $keyLocalization
        );

        $resolver->resolveForExport(
            $this->createColumn(['groupId' => self::GROUP_ID, 'keyId' => self::KEY_ID], $columnLocale),
            $this->createElementWithField($fieldLocalized),
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertSame($expectedBucket, $language);
    }

    /**
     * @return array<string, array{0: ?bool, 1: bool, 2: ?string, 3: string}>
     */
    public static function languageProvider(): array
    {
        return [
            'a localized key with a column locale' => [true, false, 'de', 'de'],
            'a localized key without a column locale reads the implicit one' => [true, false, null, 'de'],
            'a key that is not localized ignores the column locale' => [false, true, 'de', 'default'],
            'a key stating no flag follows a localized field' => [null, true, 'de', 'de'],
            'a key stating no flag follows a field that is not localized' => [null, false, 'de', 'default'],
        ];
    }

    /**
     * @dataProvider variantColumnProvider
     *
     * @param array<string, mixed> $config
     * @param array<string, array<int, mixed>> $stored
     *
     * @throws Exception
     */
    public function testAColumnShowsAndExportsTheVariantItAddresses(
        array $config,
        array $stored,
        mixed $expectedCell,
        mixed $expectedExport
    ): void {
        $this->primeKeyConfig(
            ['variants' => ['Metric', 'Imperial']],
            MultiValueServiceResolver::MULTI_VALUE_TYPE
        );
        $published = [];
        foreach ($stored as $variant => $values) {
            foreach ($values as $value) {
                $published[] = array_filter(
                    ['v' => $value, 'var' => $variant === 'default' ? null : $variant],
                    static fn (mixed $member): bool => $member !== null
                );
            }
        }

        $injected = null;
        $reached = false;
        $resolver = $this->createResolver(
            $published,
            $this->createKeyFieldDefinitionResolver(),
            $this->createExportRead($injected, $reached)
        );
        $column = $this->createColumn($config);
        $element = $this->createElementHolding(null, $stored);

        $cell = $resolver->resolveForCoreElement($column, $element);
        $export = $resolver->resolveForExport($column, $element, $this->makeEmpty(UserInterface::class));

        $this->assertSame($expectedCell, $cell->getValue());
        $this->assertSame($expectedExport, $export->getValue());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, array<int, mixed>>, 2: mixed, 3: mixed}>
     */
    public static function variantColumnProvider(): array
    {
        $base = ['groupId' => self::GROUP_ID, 'keyId' => self::KEY_ID];
        $named = ['Metric' => [0 => '50'], 'Imperial' => [0 => '25']];

        return [
            'a column naming a variant reads that slot alone' => [
                [...$base, 'variant' => 'Metric'], $named, '50', '50',
            ],
            'the same config without a variant reads the default slot, empty here' => [
                $base, $named, null, '',
            ],
            'values under named variants only leave the other variant carrying its own' => [
                [...$base, 'variant' => 'Imperial'], $named, '25', '25',
            ],
            // never a JSON array: a row still holding two values there shows and exports its first
            'a variant holding two stored values is one plain value' => [
                [...$base, 'variant' => 'Metric'], ['Metric' => [0 => '50', 1 => '55']], '50', '50',
            ],
        ];
    }

    /**
     * @throws Exception
     */
    public function testAQualifiedColumnExportsWithTheExportUser(): void
    {
        $this->primeKeyConfig(
            ['variants' => ['Metric', 'Imperial']],
            MultiValueServiceResolver::MULTI_VALUE_TYPE
        );
        $user = $this->makeEmpty(UserInterface::class);
        $captured = false;
        $received = null;
        $resolver = $this->createResolver(
            [['v' => '50', 'var' => 'Metric']],
            $this->createKeyFieldDefinitionResolver(),
            $this->createContextCapture($captured, $received)
        );

        $resolver->resolveForExport(
            $this->createColumn(['groupId' => self::GROUP_ID, 'keyId' => self::KEY_ID, 'variant' => 'Metric']),
            $this->createElementHolding(null, ['Metric' => [0 => '50']]),
            $user
        );

        $this->assertTrue($captured);
        $this->assertSame($user, $received?->getUser());
        $this->assertSame('50', $received?->getLegacyParameters()['injectedData'] ?? null);
    }

    /**
     * @throws Exception
     */
    public function testAKeyDeclaringNoQualifiersExportsWithTheExportUser(): void
    {
        $this->primeKeyConfig(['fieldtype' => 'input']);
        $user = $this->makeEmpty(UserInterface::class);
        $captured = false;
        $received = null;
        $resolver = $this->createResolver(
            null,
            $this->createKeyFieldDefinitionResolver(),
            $this->createContextCapture($captured, $received)
        );

        $resolver->resolveForExport(
            $this->createColumn(['groupId' => self::GROUP_ID, 'keyId' => self::KEY_ID]),
            $this->createElementWithField(false),
            $user
        );

        $this->assertTrue($captured);
        $this->assertSame($user, $received?->getUser());
    }

    private function createContextCapture(bool &$captured, ?FieldContextData &$received): DataServiceInterface
    {
        return $this->makeEmpty(DataServiceInterface::class, [
            'getExportFieldValue' => static function (
                Concrete $element,
                Data $fieldDefinition,
                string $key,
                ?FieldContextData $contextData = null
            ) use (&$captured, &$received): string {
                $captured = true;
                $received = $contextData;

                return '';
            },
        ]);
    }

    /**
     * Every column of one classification store field exports under the field's own key, so the
     * reference each one addresses is what an export consumer has to tell them apart by.
     *
     * @throws Exception
     */
    public function testTwoColumnsOfOneFieldExportUnderOneKeyAndCarryTheirOwnReference(): void
    {
        $this->primeKeyConfig(['fieldtype' => 'input']);
        $this->primeKeyConfig(['fieldtype' => 'input'], keyId: self::SECOND_KEY_ID);

        $second = $this->createRelation();
        $second->setKeyId(self::SECOND_KEY_ID);
        $second->setName('height');

        $resolver = $this->createResolver(
            null,
            $this->createKeyFieldDefinitionResolver(),
            relations: [$this->createRelation(), $second]
        );
        $element = $this->createElementHolding('80');
        $user = $this->makeEmpty(UserInterface::class);

        $first = $resolver->resolveForExport($this->createKeyColumn(), $element, $user);
        $other = $resolver->resolveForExport(
            $this->createColumn(['groupId' => self::GROUP_ID, 'keyId' => self::SECOND_KEY_ID]),
            $element,
            $user
        );

        $this->assertSame(self::COLUMN_KEY, $first->getKey());
        $this->assertSame(self::COLUMN_KEY, $other->getKey());
        $this->assertSame(
            [
                self::GROUP_ID_ATTRIBUTE => self::GROUP_ID,
                self::KEY_ID_ATTRIBUTE => self::KEY_ID,
                self::EXPORT_KEY_ATTRIBUTE => self::COLUMN_KEY . '.' . self::KEY_IDENTIFIER,
            ],
            $first->getAdditionalAttributes()
        );
        $this->assertSame(
            [
                self::GROUP_ID_ATTRIBUTE => self::GROUP_ID,
                self::KEY_ID_ATTRIBUTE => self::SECOND_KEY_ID,
                self::EXPORT_KEY_ATTRIBUTE => self::COLUMN_KEY . '.height',
            ],
            $other->getAdditionalAttributes()
        );
    }

    /**
     * A variant column addresses one slot of its key, so the variant belongs to the reference the
     * export carries, the way the grid key already spells it.
     *
     * @throws Exception
     */
    public function testAnExportedVariantColumnCarriesItsVariant(): void
    {
        $this->primeKeyConfig(
            ['variants' => ['Metric', 'Imperial']],
            MultiValueServiceResolver::MULTI_VALUE_TYPE
        );

        $injected = null;
        $reached = false;
        $resolver = $this->createResolver(
            [['v' => '50', 'var' => 'Metric']],
            $this->createKeyFieldDefinitionResolver(),
            $this->createExportRead($injected, $reached)
        );

        $export = $resolver->resolveForExport(
            $this->createColumn([
                'groupId' => self::GROUP_ID,
                'keyId' => self::KEY_ID,
                'variant' => 'Metric',
            ]),
            $this->createElementHolding(null, ['Metric' => [0 => '50']]),
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertSame(self::COLUMN_KEY, $export->getKey());
        $this->assertSame(
            [
                self::GROUP_ID_ATTRIBUTE => self::GROUP_ID,
                self::KEY_ID_ATTRIBUTE => self::KEY_ID,
                self::EXPORT_KEY_ATTRIBUTE => self::COLUMN_KEY . '.' . self::KEY_IDENTIFIER . '#Metric',
                self::VARIANT_ATTRIBUTE => 'Metric',
            ],
            $export->getAdditionalAttributes()
        );
    }

    /**
     * A bare field column resolves to no key at all, so it carries no reference either.
     *
     * @throws Exception
     */
    public function testABareColumnExportsWithoutAReference(): void
    {
        $result = $this->createResolver()->resolveForExport(
            $this->createBareColumn(),
            $this->makeObject(),
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertSame([], $result->getAdditionalAttributes());
    }

    public function testAColumnConfigNamingAnEmptyVariantIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createResolver()->validateConfig(['groupId' => 1, 'keyId' => 2, 'variant' => '']);
    }

    public function testAColumnConfigCarriesItsVariant(): void
    {
        $config = $this->createResolver()->validateConfig(['groupId' => 1, 'keyId' => 2, 'variant' => 'Metric']);

        $this->assertSame('Metric', $config->getVariant());
        $this->assertNull($this->createResolver()->validateConfig(['groupId' => 1, 'keyId' => 2])->getVariant());
    }

    public function testValidateConfigStillThrowsForMissingKeyConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createResolver()->validateConfig([]);
    }

    /**
     * @dataProvider partialKeyConfigProvider
     */
    public function testResolveForCoreElementThrowsForPartialKeyConfig(array $config): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createResolver()->resolveForCoreElement(
            $this->createColumn($config),
            $this->makeObject()
        );
    }

    public static function partialKeyConfigProvider(): array
    {
        return [
            'only groupId' => [['groupId' => 1]],
            'only keyId' => [['keyId' => 2]],
        ];
    }

    /**
     * Identifiers win over a deliberately wrong integer pair in the same config.
     */
    public function testResolveForCoreElementResolvesFromIdentifiersIgnoringTheIntegerPair(): void
    {
        $result = $this->createResolverWithReference(new ClassificationStoreConfig(5, 6))->resolveForCoreElement(
            $this->createColumn([
                'groupId' => 99,
                'keyId' => 98,
                'groupIdentifier' => self::GROUP_IDENTIFIER,
                'keyIdentifier' => self::KEY_IDENTIFIER,
            ]),
            $this->createObject()
        );

        $this->assertSame('cs.weight', $result->getKey());
        $this->assertSame('42 kg', $result->getValue());
        $this->assertSame(5, $result->getAdditionalAttributes()['groupId']);
        $this->assertSame(6, $result->getAdditionalAttributes()['keyId']);
    }

    /**
     * The cell key is field name and key name alone, however much the column's configuration says about its group,
     * so the client's cell mapping does not move when the export header gains the group title.
     */
    public function testTheCellKeyOfAColumnCarriesNoGroupPart(): void
    {
        $result = $this->createResolverWithReference(null)->resolveForCoreElement(
            $this->createColumn(['groupId' => 5, 'keyId' => 6, 'fieldDefinition' => ['title' => 'Weight']]),
            $this->createObject()
        );

        $this->assertSame('cs.weight', $result->getKey());
    }

    /**
     * A config without identifiers resolves from the pair exactly as before.
     */
    public function testResolveForCoreElementResolvesFromTheIntegerPairWithoutIdentifiers(): void
    {
        $result = $this->createResolverWithReference(null)->resolveForCoreElement(
            $this->createColumn(['groupId' => 5, 'keyId' => 6]),
            $this->createObject()
        );

        $this->assertSame('cs.weight', $result->getKey());
        $this->assertSame('42 kg', $result->getValue());
        $this->assertSame('input', $result->getFieldType());
        $this->assertSame(5, $result->getAdditionalAttributes()['groupId']);
        $this->assertSame(6, $result->getAdditionalAttributes()['keyId']);
    }

    /**
     * An identifier-only column is a configured reference: it fails when unresolvable, never renders empty.
     */
    public function testResolveForCoreElementThrowsForAnUnresolvableIdentifierPair(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createResolverWithUnresolvableReference()->resolveForCoreElement(
            $this->createColumn(['groupId' => 5, 'keyId' => 6, 'groupIdentifier' => 'gone', 'keyIdentifier' => 'gone']),
            $this->createObject()
        );
    }

    public function testResolveForExportThrowsForAnUnresolvableIdentifierPair(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createResolverWithUnresolvableReference()->resolveForExport(
            $this->createColumn(['groupIdentifier' => 'gone', 'keyIdentifier' => 'gone']),
            $this->createObject(),
            $this->makeEmpty(UserInterface::class)
        );
    }

    public function testIdentifierOnlyColumnIsNotTheEmptyBareColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createResolver()->resolveForCoreElement(
            $this->createColumn(['groupIdentifier' => self::GROUP_IDENTIFIER, 'keyIdentifier' => self::KEY_IDENTIFIER]),
            $this->makeObject()
        );
    }

    public function testNullIdentifiersAloneStayTheEmptyBareColumn(): void
    {
        $result = $this->createResolver()->resolveForCoreElement(
            $this->createColumn(['groupIdentifier' => null, 'keyIdentifier' => null]),
            $this->makeObject()
        );

        $this->assertNull($result->getValue());
    }

    /**
     * An object whose class carries no field at all, which is what the resolver reads the language
     * of the field from.
     *
     * @param array<string, mixed> $overrides
     *
     * @throws Exception
     */
    private function makeObject(array $overrides = []): Concrete
    {
        return $this->makeEmpty(Concrete::class, ['getClass' => new ClassDefinition(), ...$overrides]);
    }

    private function createObject(): Concrete
    {
        return $this->makeObject(['getClassId' => 'EV']);
    }

    private function createResolverWithUnresolvableReference(): ClassificationStoreResolver
    {
        $reference = $this->makeEmpty(ColumnReferenceServiceInterface::class, [
            'resolve' => static function (): never {
                throw new InvalidArgumentException('does not exist');
            },
        ]);

        return $this->createResolver(reference: $reference);
    }

    private function createResolverWithReference(?ClassificationStoreConfig $resolved): ClassificationStoreResolver
    {
        // the cell now asks the key's own declaration, so the key the reference resolves to is
        // primed the way {@see self::primeKeyConfig()} primes the one the other cells use: this
        // key declares no qualifier, so its value reaches the cell untouched
        $this->primeKeyConfig(['fieldtype' => 'input'], keyId: 6);

        $relation = new KeyGroupRelation();
        $relation->setKeyId(6);
        $relation->setName('weight');
        $relation->setType('input');

        $base = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => new ColumnData(
                'cs',
                null,
                [5 => ['default' => [6 => '42 kg']]],
                'x',
                [5 => ['default' => [6 => new InheritanceData(1, false)]]]
            ),
        ]);

        $keyQualifierResolver = new KeyQualifierResolver(new MultiValueServiceResolver());
        $dataService = $this->makeEmpty(DataServiceInterface::class);

        return new ClassificationStoreResolver(
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.adapter' => $base],
            ]),
            $this->makeEmpty(KeyRelationResolverInterface::class, ['getByGroup' => [6 => $relation]]),
            $this->makeEmpty(ServiceResolverInterface::class),
            $dataService,
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $this->makeEmpty(ColumnReferenceServiceInterface::class, ['resolve' => $resolved]),
            $this->createQualifiedColumnValueResolver($keyQualifierResolver, $dataService),
            new InMemoryKeyLocalizationResolver(),
        );
    }

    private function createQualifiedColumnValueResolver(
        KeyQualifierResolver $keyQualifierResolver,
        DataServiceInterface $dataService
    ): QualifiedColumnValueResolver {
        return new QualifiedColumnValueResolver(
            $this->keyConfigResolver(),
            $keyQualifierResolver,
            new QualifiedValueSerializer(
                $keyQualifierResolver,
                new QualifiedValueParser($keyQualifierResolver),
                new EngineCapabilityGuard()
            ),
            $dataService
        );
    }

    private function keyConfigResolver(): KeyConfigResolverInterface
    {
        // the real model, primed in the runtime cache by primeKeyConfig()
        return $this->makeEmpty(KeyConfigResolverInterface::class, [
            'getById' => static fn (int $id): ?KeyConfig => KeyConfig::getById($id),
        ]);
    }

    private function createBareColumn(): Column
    {
        return $this->createColumn([]);
    }

    private function createKeyColumn(): Column
    {
        return $this->createColumn(['groupId' => self::GROUP_ID, 'keyId' => self::KEY_ID]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createColumn(array $config, ?string $locale = null): Column
    {
        return new Column(
            key: self::COLUMN_KEY,
            locale: $locale,
            type: self::COLUMN_TYPE,
            group: null,
            config: $config,
        );
    }

    /**
     * The key's own field definition, which is what the export is typed on and formatted by.
     *
     * @throws Exception
     */
    private function createKeyFieldDefinitionResolver(): ServiceResolverInterface
    {
        return $this->makeEmpty(ServiceResolverInterface::class, [
            'getFieldDefinitionFromJson' => $this->makeEmpty(Data::class, [
                'getFieldType' => 'input',
            ]),
        ]);
    }

    /**
     * @param KeyGroupRelation[]|null $relations the keys of the group, when more than one is needed
     *
     * @throws Exception
     */
    private function createResolver(
        mixed $normalized = null,
        ?ServiceResolverInterface $classificationStoreServiceResolver = null,
        ?DataServiceInterface $dataService = null,
        ?ColumnReferenceServiceInterface $reference = null,
        ?KeyGroupRelation $relation = null,
        ?GridServiceInterface $gridService = null,
        ?KeyLocalizationResolverInterface $keyLocalizationResolver = null,
        ?array $relations = null,
    ): ClassificationStoreResolver {
        // the real two: standing them in would leave what a cell and an export show for a list
        // untested here, which is the whole of what this resolver decides about one
        $keyQualifierResolver = new KeyQualifierResolver(new MultiValueServiceResolver());
        $dataService ??= $this->makeEmpty(DataServiceInterface::class);

        return new ClassificationStoreResolver(
            $gridService ?? $this->createGridService($normalized),
            $this->makeEmpty(KeyRelationResolverInterface::class, [
                'getByGroup' => $relations ?? [$relation ?? $this->createRelation()],
            ]),
            $classificationStoreServiceResolver ?? $this->makeEmpty(ServiceResolverInterface::class),
            $dataService,
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $reference ?? $this->makeEmpty(ColumnReferenceServiceInterface::class),
            $this->createQualifiedColumnValueResolver($keyQualifierResolver, $dataService),
            $keyLocalizationResolver ?? new InMemoryKeyLocalizationResolver(),
        );
    }

    /**
     * The key configuration {@see ClassificationStoreResolver::resolveForExport()} loads through
     * `KeyConfig::getById()`, primed in the runtime cache the way an element is primed in
     * {@see \Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Adapter\ReverseObjectRelationAdapterTest},
     * so that the export path is read without a database.
     *
     * @param array<string, mixed> $definition
     */
    private function primeKeyConfig(
        array $definition,
        string $type = 'input',
        int $keyId = self::KEY_ID
    ): void {
        $keyConfig = new KeyConfig();
        $keyConfig->setName('weight');
        $keyConfig->setType($type);
        $keyConfig->setDefinition((string) json_encode($definition));

        $cacheKey = 'cs_keyconfig_' . $keyId;
        $this->primedKeyConfigCacheKeys[] = $cacheKey;

        RuntimeCache::set($cacheKey, $keyConfig);
    }

    /**
     * An element whose classification store field holds the one slot under test.
     *
     * @throws Exception
     */
    /**
     * @param array<string, array<int, mixed>> $storedVariants the values core holds, by variant
     */
    private function createElementHolding(mixed $slot, array $storedVariants = []): Concrete
    {
        $element = new StoreFieldAwareObject();
        $element->setId(1);
        $element->classificationStore = $this->make(Classificationstore::class, [
            'getLocalizedKeyValue' => static fn (): mixed => $slot,
            'getKeyValues' => static fn (
                int $groupId,
                int $keyId,
                ?string $language = null,
                ?string $variant = null
            ): array => $storedVariants[$variant ?? 'default'] ?? [],
        ]);

        return $element;
    }

    /**
     * The export read, answering the value the resolver injected for the slot - which is what this
     * resolver decides; the field definition's own formatting of it is core's.
     *
     * @throws Exception
     */
    private function createExportRead(mixed &$injected, bool &$reached): DataServiceInterface
    {
        return $this->makeEmpty(DataServiceInterface::class, [
            'getExportFieldValue' => static function (
                Concrete $element,
                Data $fieldDefinition,
                string $key,
                ?FieldContextData $contextData = null
            ) use (&$injected, &$reached): string {
                $parameters = $contextData?->getLegacyParameters() ?? [];
                $reached = array_key_exists('injectedData', $parameters);
                $injected = $parameters['injectedData'] ?? null;

                return (string) $injected;
            },
        ]);
    }

    /**
     * The adapter resolver this one reads the normalized store from, answering one key's slot.
     *
     * @throws Exception
     */
    /**
     * A store holding a bucket per language, each with a value and an inheritance of its own, and an
     * implicit read locale of `de`.
     *
     * @throws Exception
     */
    private function createLanguageGridService(): GridServiceInterface
    {
        $bucket = static fn (string $name, int $inheritedFrom): array => [
            [self::KEY_ID => 'value-' . $name],
            [self::KEY_ID => new InheritanceData($inheritedFrom, false)],
        ];
        [$defaultValue, $defaultInheritance] = $bucket('default', 1);
        [$deValue, $deInheritance] = $bucket('de', 2);

        return $this->makeEmpty(GridServiceInterface::class, [
            'getImplicitReadLocale' => 'de',
            'getColumnResolvers' => [
                'dataobject.adapter' => $this->makeEmpty(CoreElementColumnResolverInterface::class, [
                    'resolveForCoreElement' => new ColumnData(
                        key: 'cs',
                        locale: null,
                        value: [self::GROUP_ID => ['default' => $defaultValue, 'de' => $deValue]],
                        fieldType: 'dataobject.classificationstore',
                        inheritance: [
                            self::GROUP_ID => ['default' => $defaultInheritance, 'de' => $deInheritance],
                        ],
                    ),
                ]),
            ],
        ]);
    }

    /**
     * @throws Exception
     */
    private function createLanguageResolver(KeyLocalizationResolverInterface $keyLocalization): ClassificationStoreResolver
    {
        return $this->createResolver(
            null,
            gridService: $this->createLanguageGridService(),
            keyLocalizationResolver: $keyLocalization
        );
    }

    /**
     * An object whose class carries the store field, localized or not.
     *
     * @throws Exception
     */
    private function createElementWithField(bool $localized): Concrete
    {
        $field = new ClassificationstoreField();
        $field->setName(self::COLUMN_KEY);
        $field->setLocalized($localized);
        $class = new ClassDefinition();
        $class->setFieldDefinitions([self::COLUMN_KEY => $field]);

        return $this->makeEmpty(Concrete::class, ['getId' => 1, 'getClass' => $class]);
    }

    private function createGridService(mixed $normalized): GridServiceInterface
    {
        return $this->makeEmpty(GridServiceInterface::class, [
            'getColumnResolvers' => [
                'dataobject.adapter' => $this->makeEmpty(CoreElementColumnResolverInterface::class, [
                    'resolveForCoreElement' => new ColumnData(
                        key: 'cs',
                        locale: null,
                        value: [self::GROUP_ID => ['default' => [self::KEY_ID => $normalized]]],
                        fieldType: 'dataobject.classificationstore',
                    ),
                ]),
            ],
        ]);
    }

    private function createRelation(): KeyGroupRelation
    {
        $relation = new KeyGroupRelation();
        $relation->setKeyId(self::KEY_ID);
        $relation->setGroupId(self::GROUP_ID);
        $relation->setName('weight');
        $relation->setType('input');
        $relation->setDefinition('{"fieldtype":"input"}');

        return $relation;
    }
}
