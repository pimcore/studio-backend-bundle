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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyGroupLayoutService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyRelationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LayoutObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabelLocalizer;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ProvidedOptionNarrower;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Country;
use Pimcore\Model\DataObject\ClassDefinition\Data\Gender;
use Pimcore\Model\DataObject\ClassDefinition\Data\Languagemultiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Multiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelationCache;
use Pimcore\Model\DataObject\Concrete;
use Psr\Log\NullLogger;
use function array_column;
use function array_map;
use function array_unique;
use function json_encode;

/**
 * Localized option labels, asserted where the layout service applies them: on both branches of
 * {@see KeyGroupLayoutService::getLayoutDefinition()}, because the editor and the grid's
 * field-filter panel must offer the same vocabulary.
 *
 * The language chain itself is core's to prove (OptionLabelResolverTest). What is asserted here is
 * which lists are rewritten, what a caller can tell about the result, and the address each lookup
 * is made under.
 *
 * @internal
 */
final class OptionLabelLocalizerTest extends Unit
{
    use LabelResolverMockTrait;

    private const int KEY_ID = 7;

    private const int GROUP_ID = 3;

    private const int OTHER_GROUP_ID = 4;

    private const string KEY_NAME = 'rim';

    private const string FIELD_NAME = 'classificationStore';

    private const string SELECT = 'select';

    private const string MULTISELECT = 'multiselect';

    private const string OPTIONS = 'options';

    private const string LABEL = 'key';

    private const string LOCALIZED = 'labelLocalized';

    private const string FROM_JSON = 'getFieldDefinitionFromJson';

    private const string ALLOY = 'alloy';

    private const string STEEL = 'steel';

    /**
     * The value with no stored label, which keeps the authored one.
     */
    private const string CARBON = 'carbon';

    private const array AUTHORED_VALUES = [self::ALLOY, self::STEEL, self::CARBON];

    private const string CARBON_LABEL = 'Carbon';

    private const array AUTHORED_LABELS = ['Alloy', 'Steel', self::CARBON_LABEL];

    private const string ALLOY_DE = 'Alufelge';

    private const string STEEL_DE = 'Stahlfelge';

    /**
     * What the two localized options and the unlocalized one come out as.
     */
    private const array LOCALIZED_LABELS = [self::ALLOY_DE, self::STEEL_DE, self::CARBON_LABEL];

    private const array STORED_LABELS = [
        self::KEY_ID => [
            self::MOCK_LANGUAGE => [self::ALLOY => self::ALLOY_DE, self::STEEL => self::STEEL_DE],
            self::MOCK_DEFAULT_LANGUAGE => [self::ALLOY => 'Alloy wheel'],
        ],
    ];

    public function _before(): void
    {
        ConfigurableOptionsProvider::reset();
    }

    public function testAnAuthoredListIsRenderedInTheLabelLanguage(): void
    {
        $definition = $this->localizedDefinition($this->authoredSelect());

        $this->assertSame(self::LOCALIZED_LABELS, $this->labelsOf($definition));
    }

    /**
     * A caller has to be able to tell the two apart, the way a title's ResolvedLabel does: a stored
     * label is already the text for the requested language, an authored one is still waiting for a
     * translator.
     */
    public function testEveryOptionSaysWhetherAStoredLabelAnswered(): void
    {
        $definition = $this->localizedDefinition($this->authoredSelect());

        $this->assertSame([true, true, false], array_column($this->optionsOf($definition), self::LOCALIZED));
    }

    /**
     * The grid's field-filter panel asks without an object. It may not offer a different vocabulary
     * from the editor's.
     */
    public function testTheObjectLessPathAnswersTheSameLabels(): void
    {
        $withObject = $this->labelsOf($this->localizedDefinition($this->authoredSelect()));
        $withoutObject = $this->labelsOf($this->localizedDefinition($this->authoredSelect(), withObject: false));

        $this->assertSame($withObject, $withoutObject);
        $this->assertSame(self::LOCALIZED_LABELS, $withoutObject);
    }

    public function testAnAuthoredMultiselectIsLocalizedToo(): void
    {
        $multiselect = new Multiselect();
        $multiselect->setName(self::KEY_NAME);
        $multiselect->setOptions($this->authoredOptions());

        $definition = $this->localizedDefinition($multiselect, type: self::MULTISELECT);

        $this->assertSame(self::LOCALIZED_LABELS, $this->labelsOf($definition));
    }

    /**
     * A provider supplies its own labels at runtime and an authoring UI cannot enumerate its values,
     * so the list it filled in is left to it.
     */
    public function testAProviderBackedListIsLeftToItsProvider(): void
    {
        ConfigurableOptionsProvider::$options = $this->authoredOptions();

        $select = new Select();
        $select->setName(self::KEY_NAME);
        $select->setOptionsProviderClass(ConfigurableOptionsProvider::class);

        $resolver = new InMemoryOptionLabelResolver(self::STORED_LABELS);
        $definition = $this->localizedDefinition($select, $resolver);

        $this->assertSame(self::AUTHORED_LABELS, $this->labelsOf($definition));
        $this->assertSame([], $resolver->calls);
    }

    /**
     * `country` names an options provider from its own class rather than from the stored definition,
     * so its labels come from locale data. Localizing them from this table would shadow the system's
     * own names with worse ones.
     */
    public function testALocaleBackedSelectIsNotSweptIn(): void
    {
        $country = new Country();
        $country->setName(self::KEY_NAME);
        $country->setOptions($this->authoredOptions());

        $resolver = new InMemoryOptionLabelResolver(self::STORED_LABELS);

        $this->assertSame(self::AUTHORED_LABELS, $this->labelsOf($this->localizedDefinition($country, $resolver)));
        $this->assertSame([], $resolver->calls);
    }

    /**
     * The case a provider check alone misses: `gender` configures no options provider at all and
     * generates its list in configureOptions(), and it extends Select, so an `instanceof` gate
     * sweeps it in as well.
     */
    public function testAGeneratedListWithoutAnOptionsProviderIsNotSweptIn(): void
    {
        $gender = new Gender();
        $gender->setName(self::KEY_NAME);
        $gender->configureOptions();
        $generated = $this->labelsOf($gender);

        $resolver = new InMemoryOptionLabelResolver(self::STORED_LABELS);

        $this->assertSame($generated, $this->labelsOf($this->localizedDefinition($gender, $resolver)));
        $this->assertSame([], $resolver->calls);
    }

    /**
     * The multiselect half of the same family: `languagemultiselect` extends Multiselect, names no
     * provider, and generates its list from the configured locales.
     */
    public function testALocaleBackedMultiselectIsNotSweptIn(): void
    {
        $languages = new Languagemultiselect();
        $languages->setName(self::KEY_NAME);
        $languages->setOptions($this->authoredOptions());

        $resolver = new InMemoryOptionLabelResolver(self::STORED_LABELS);

        $this->assertSame(
            self::AUTHORED_LABELS,
            $this->labelsOf($this->localizedDefinition($languages, $resolver, type: self::MULTISELECT))
        );
        $this->assertSame([], $resolver->calls);
    }

    /**
     * A group may override the option list with a full list of pairs. Core uses it as a VALUE
     * selector - the pairs that survive are the key's own - so the labels are the key's to localize
     * and the override's own spelling never reaches the editor.
     */
    public function testAGroupOverrideOfTheFullListShapeLocalizesWhatSurvives(): void
    {
        $override = [
            ['key' => 'Group alloy', 'value' => self::ALLOY],
            ['key' => 'Group carbon', 'value' => self::CARBON],
        ];

        $definition = $this->localizedDefinition($this->authoredSelect(), subset: $override);

        $this->assertSame([self::ALLOY_DE, self::CARBON_LABEL], $this->labelsOf($definition));
    }

    /**
     * The other shape the same member takes: bare values, a permitted subset whose labels stay with
     * the key.
     */
    public function testAGroupOverrideOfTheBareValueShapeLocalizesWhatSurvives(): void
    {
        $definition = $this->localizedDefinition(
            $this->authoredSelect(),
            subset: [self::ALLOY, self::CARBON]
        );

        $this->assertSame([self::ALLOY_DE, self::CARBON_LABEL], $this->labelsOf($definition));
    }

    /**
     * Why the group is not part of the address: whichever group an option is reached through, and
     * whichever shape that group's override takes, the label of a value is the same one.
     */
    public function testTheLabelOfAValueIsTheSameInEveryGroup(): void
    {
        $open = $this->labelsOf($this->localizedDefinition($this->authoredSelect(), subset: null));

        $narrowedByPairs = $this->localizedDefinition(
            $this->authoredSelect(),
            subset: [['key' => 'Group alloy', 'value' => self::ALLOY]],
            groupId: self::OTHER_GROUP_ID
        );

        $narrowedByValues = $this->localizedDefinition(
            $this->authoredSelect(),
            subset: [self::ALLOY],
            groupId: self::OTHER_GROUP_ID
        );

        $this->assertSame(self::LOCALIZED_LABELS, $open);
        $this->assertSame([self::ALLOY_DE], $this->labelsOf($narrowedByPairs));
        $this->assertSame([self::ALLOY_DE], $this->labelsOf($narrowedByValues));
    }

    /**
     * The address a lookup is made under is (key id, option value, language) - the group the
     * assignment belongs to is not in it.
     */
    public function testAnOptionIsAddressedByKeyValueAndLanguageOnly(): void
    {
        $resolver = new InMemoryOptionLabelResolver(self::STORED_LABELS);
        $this->localizedDefinition($this->authoredSelect(), $resolver);

        $this->assertSame([
            ['keyId' => self::KEY_ID, 'optionValue' => self::ALLOY, 'language' => self::MOCK_LANGUAGE],
            ['keyId' => self::KEY_ID, 'optionValue' => self::STEEL, 'language' => self::MOCK_LANGUAGE],
            ['keyId' => self::KEY_ID, 'optionValue' => self::CARBON, 'language' => self::MOCK_LANGUAGE],
        ], $resolver->calls);
    }

    /**
     * The label language is the one the rest of the layout is labelled in, so a user without a
     * language of their own reads the options in the installation default language rather than in
     * none.
     */
    public function testAnEmptyUserLanguageFallsBackToTheDefaultLanguage(): void
    {
        $resolver = new InMemoryOptionLabelResolver(self::STORED_LABELS);
        $localizer = new OptionLabelLocalizer(
            $resolver,
            $this->createLabelLanguageResolver('', self::MOCK_DEFAULT_LANGUAGE)
        );

        $definition = $this->localizedDefinition($this->authoredSelect(), localizer: $localizer);

        $this->assertSame(['Alloy wheel', 'Steel', self::CARBON_LABEL], $this->labelsOf($definition));
        $this->assertSame(
            [self::MOCK_DEFAULT_LANGUAGE],
            array_unique(array_column($resolver->calls, 'language'))
        );
    }

    /**
     * An installation that has localized nothing renders exactly what it rendered before.
     */
    public function testAnInstallationWithNoStoredLabelsIsUnchanged(): void
    {
        $definition = $this->localizedDefinition(
            $this->authoredSelect(),
            new InMemoryOptionLabelResolver()
        );

        $this->assertSame(self::AUTHORED_LABELS, $this->labelsOf($definition));
        $this->assertSame([false, false, false], array_column($this->optionsOf($definition), self::LOCALIZED));
    }

    /**
     * The key's authored list, labelled the way the demo authors one.
     *
     * @return array<int, array<string, string>>
     */
    private function authoredOptions(): array
    {
        return array_map(
            static fn (string $value, string $label): array => ['key' => $label, 'value' => $value],
            self::AUTHORED_VALUES,
            self::AUTHORED_LABELS
        );
    }

    private function authoredSelect(): Select
    {
        $select = new Select();
        $select->setName(self::KEY_NAME);
        $select->setOptions($this->authoredOptions());

        return $select;
    }

    /**
     * @return string[] the label each option is shown under
     */
    private function labelsOf(Data $definition): array
    {
        return array_column($this->optionsOf($definition), self::LABEL);
    }

    /**
     * The options of the definition that answers for the value, which is where a wrapper carries
     * them and where the localizer writes.
     *
     * @return array<int, array<string, mixed>>
     */
    private function optionsOf(Data $definition): array
    {
        $answering = KeyGroupRelationCache::getAnsweringDefinition($definition);

        return $answering instanceof Select || $answering instanceof Multiselect
            ? $answering->getOptions() ?? []
            : [];
    }

    /**
     * What the layout service hands the editor for the definition given - enrichment, option subset
     * and option labels included - with an object in context or, as the grid's field-filter panel
     * asks for it, without one.
     *
     * @param array<int, mixed>|null $subset the group's `options` override, in either of its shapes
     */
    private function localizedDefinition(
        Data $definition,
        ?InMemoryOptionLabelResolver $resolver = null,
        ?array $subset = null,
        string $type = self::SELECT,
        bool $withObject = true,
        int $groupId = self::GROUP_ID,
        ?OptionLabelLocalizer $localizer = null
    ): Data {
        $relation = new KeyGroupRelation();
        $relation->setKeyId(self::KEY_ID);
        $relation->setGroupId($groupId);
        $relation->setType($type);
        $relation->setDefinition(
            (string) json_encode(['fieldtype' => $type, self::OPTIONS => $this->authoredOptions()])
        );
        $relation->setDefinitionOverride($subset === null ? null : [self::OPTIONS => $subset]);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method(self::FROM_JSON)->willReturn($definition);

        $object = null;

        if ($withObject) {
            $object = $this->createMock(Concrete::class);
            $object->method('getClass')->willReturn(new ClassDefinition());
        }

        $localizer ??= new OptionLabelLocalizer(
            $resolver ?? new InMemoryOptionLabelResolver(self::STORED_LABELS),
            $this->createLabelLanguageResolver(self::MOCK_LANGUAGE, self::MOCK_DEFAULT_LANGUAGE)
        );

        $service = new KeyGroupLayoutService(
            $serviceResolver,
            $this->createMock(KeyRelationResolverInterface::class),
            $this->createMock(LayoutObjectResolverInterface::class),
            $this->createMock(KeyConfigResolverInterface::class),
            $this->createMock(DefinitionCacheResolverInterface::class),
            $this->createLabelResolver([]),
            $this->createLabelLanguageResolver(self::MOCK_LANGUAGE, self::MOCK_DEFAULT_LANGUAGE),
            new InMemoryKeyLocalizationResolver(),
            new KeyQualifierResolver($serviceResolver),
            new ProvidedOptionNarrower(),
            $localizer,
            new NullLogger(),
            $this->createGroupTitleResolver()
        );

        return $service->getLayoutDefinition($relation, self::FIELD_NAME, $object);
    }
}
