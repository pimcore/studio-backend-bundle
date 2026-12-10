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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\OptionLabel;

use Closure;
use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\OptionLabelDetail;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\OptionLabelsUpdate;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\OptionLabelWrite;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyOptionsResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\AuthoredOptionsResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\OptionLabelService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\SelectOption;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\ConfigurableOptionsProvider;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\LabelResolverMockTrait;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Country;
use Pimcore\Model\DataObject\ClassDefinition\Data\Gender;
use Pimcore\Model\DataObject\ClassDefinition\Data\Languagemultiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Multiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use function array_map;

/**
 * The write path of a classification store option label: what reaches storage, what an entry
 * carrying no label means, and which keys are offered authoring at all.
 *
 * The driving case is ETIM, where a value description IS the option label, so this is the same
 * editorial act {@see \Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label\LabelServiceTest}
 * asserts for a title, on the rows below it.
 *
 * @internal
 */
final class OptionLabelServiceTest extends Unit
{
    use LabelResolverMockTrait;

    private const int KEY_ID = 42;

    private const string KEY_NAME = 'material';

    private const string SELECT = 'select';

    private const string MULTISELECT = 'multiselect';

    private const string STEEL = 'stainless_steel';

    private const string ANALOGUE = 'analogue';

    private const string STEEL_DE = 'Edelstahl';

    private const string STEEL_EN = 'Stainless steel';

    private const string LANGUAGE_DE = 'de';

    private const string LANGUAGE_EN = 'en';

    private const string LANGUAGE_UNCONFIGURED = 'es_MX';

    private InMemoryOptionLabelStorage $storage;

    protected function _before(): void
    {
        $this->storage = new InMemoryOptionLabelStorage();
        ConfigurableOptionsProvider::reset();
    }

    public function testEveryOptionAndLanguageOfTheBodyIsStoredInOneCall(): void
    {
        $optionLabels = $this->createService()->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_EN, self::STEEL_EN),
            new OptionLabelWrite(self::ANALOGUE, self::LANGUAGE_DE, 'Analog'),
        ]))->getOptionLabels();

        $this->assertSame(
            [
                [self::ANALOGUE, self::LANGUAGE_DE, 'Analog'],
                [self::STEEL, self::LANGUAGE_DE, self::STEEL_DE],
                [self::STEEL, self::LANGUAGE_EN, self::STEEL_EN],
            ],
            self::rowsOf($optionLabels)
        );
    }

    /**
     * The round trip the panel makes: one write, and then an independent read that must show it.
     */
    public function testALabelIsReadBackAfterItIsWritten(): void
    {
        $service = $this->createService();
        $service->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
        ]));

        $this->assertSame(
            [[self::STEEL, self::LANGUAGE_DE, self::STEEL_DE]],
            self::rowsOf($service->getOptionLabels(self::KEY_ID)->getOptionLabels())
        );
    }

    /**
     * The resolver skips a row whose label is empty, so storing one would read as a written
     * translation while changing nothing. An entry carrying no label means "fall back to the
     * authored one again", and that is a row that is gone.
     */
    public function testAnEmptyLabelRemovesTheRowRatherThanStoringAnEmptyString(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, self::STEEL_DE);

        $optionLabels = $this->createService()->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, ''),
        ]))->getOptionLabels();

        $this->assertSame([], $optionLabels);
        $this->assertSame(
            [['method' => 'write', 'address' => '42/stainless_steel/de', 'label' => null]],
            $this->storage->getCalls(),
            'the empty label reaches storage as absent, so no row can carry an empty string'
        );
    }

    public function testALabelThatIsOnlyWhitespaceIsNoLabelAtAll(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_DE, self::STEEL_DE);

        $optionLabels = $this->createService()->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, "  \n\t "),
        ]))->getOptionLabels();

        $this->assertSame([], $optionLabels);
    }

    public function testAPairTheBodyDoesNotNameIsLeftAsItStands(): void
    {
        $this->storage->seed(self::KEY_ID, self::STEEL, self::LANGUAGE_EN, self::STEEL_EN);

        $optionLabels = $this->createService()->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
        ]))->getOptionLabels();

        $this->assertSame(
            [
                [self::STEEL, self::LANGUAGE_DE, self::STEEL_DE],
                [self::STEEL, self::LANGUAGE_EN, self::STEEL_EN],
            ],
            self::rowsOf($optionLabels)
        );
    }

    /**
     * The locale is data, not a setting: a label written for one the installation has not enabled
     * yet is kept and simply not reached until it is, exactly as a title's is.
     */
    public function testALocaleTheInstallationHasNotEnabledIsStoredAndReadBack(): void
    {
        $service = $this->createService();
        $service->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_UNCONFIGURED, 'Acero inoxidable'),
        ]));

        $this->assertSame(
            [[self::STEEL, self::LANGUAGE_UNCONFIGURED, 'Acero inoxidable']],
            self::rowsOf($service->getOptionLabels(self::KEY_ID)->getOptionLabels())
        );
    }

    /**
     * Two entries for one pair would let the order of the body decide what is stored.
     */
    public function testOnePairIsNamedOnlyOnce(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, 'Rostfreier Stahl'),
        ]);
    }

    /**
     * The same pair in two languages is not the same pair.
     */
    public function testOneOptionMayBeNamedOncePerLanguage(): void
    {
        $update = new OptionLabelsUpdate([
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
            new OptionLabelWrite(self::STEEL, self::LANGUAGE_EN, self::STEEL_EN),
        ]);

        $this->assertCount(2, $update->getOptionLabels());
    }

    /**
     * The table carries a foreign key to the key row, so a write for a key that is gone would be
     * refused by the database anyway - as a driver error, and only where a row is actually
     * inserted. The check is made here for the two things the key gives that the key does not:
     * a 404 rather than a 500, and an answer at all for a body whose every entry is a removal,
     * which writes nothing and would otherwise report success for a key that is not there.
     */
    public function testAKeyThatDoesNotExistCarriesNoOptionLabel(): void
    {
        $this->expectException(NotFoundException::class);

        $this->createService(keyExists: false)->updateOptionLabels(
            self::KEY_ID,
            new OptionLabelsUpdate([new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE)])
        );
    }

    /**
     * The removal-only body the paragraph above names: nothing is inserted, so the foreign key
     * never fires and only the key check can answer.
     */
    public function testARemovalOnlyBodyForAKeyThatDoesNotExistIsRefusedToo(): void
    {
        $this->expectException(NotFoundException::class);

        $this->createService(keyExists: false)->updateOptionLabels(
            self::KEY_ID,
            new OptionLabelsUpdate([new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, '')])
        );
    }

    public function testAnAuthoredSelectIsOfferedAuthoring(): void
    {
        $this->assertTrue(
            $this->createService()->getOptionLabels(self::KEY_ID)->getAuthorsOwnOptions()
        );
    }

    public function testAnAuthoredMultiselectIsOfferedAuthoringToo(): void
    {
        $multiselect = new Multiselect();
        $multiselect->setName(self::KEY_NAME);
        $multiselect->setOptions(self::authoredOptions());

        $this->assertTrue(
            $this->createService($multiselect, type: self::MULTISELECT)
                ->getOptionLabels(self::KEY_ID)
                ->getAuthorsOwnOptions()
        );
    }

    /**
     * A provider supplies its own labels at runtime and an authoring UI cannot enumerate its
     * values, so the list it fills is left to it - the very list the localizer refuses to rewrite.
     */
    public function testAProviderBackedKeyIsNotOfferedAuthoring(): void
    {
        ConfigurableOptionsProvider::$options = self::authoredOptions();

        $select = new Select();
        $select->setName(self::KEY_NAME);
        $select->setOptionsProviderClass(ConfigurableOptionsProvider::class);

        $this->assertFalse(
            $this->createService($select)->getOptionLabels(self::KEY_ID)->getAuthorsOwnOptions()
        );
    }

    /**
     * `country` generates its labels from locale data; labelling them here would shadow the
     * system's own names with worse ones.
     */
    public function testALocaleBackedKeyIsNotOfferedAuthoring(): void
    {
        $country = new Country();
        $country->setName(self::KEY_NAME);
        $country->setOptions(self::authoredOptions());

        $this->assertFalse(
            $this->createService($country)->getOptionLabels(self::KEY_ID)->getAuthorsOwnOptions()
        );
    }

    /**
     * The case a provider check alone misses: `gender` configures no options provider at all and
     * generates its list in configureOptions(), and it extends Select.
     */
    public function testAGeneratedListWithoutAnOptionsProviderIsNotOfferedAuthoring(): void
    {
        $gender = new Gender();
        $gender->setName(self::KEY_NAME);
        $gender->configureOptions();

        $this->assertFalse(
            $this->createService($gender)->getOptionLabels(self::KEY_ID)->getAuthorsOwnOptions()
        );
    }

    /**
     * The multiselect half of the same family.
     */
    public function testALocaleBackedMultiselectIsNotOfferedAuthoring(): void
    {
        $languages = new Languagemultiselect();
        $languages->setName(self::KEY_NAME);
        $languages->setOptions(self::authoredOptions());

        $this->assertFalse(
            $this->createService($languages, type: self::MULTISELECT)
                ->getOptionLabels(self::KEY_ID)
                ->getAuthorsOwnOptions()
        );
    }

    /**
     * Reporting the gate is not enough: the endpoint is the thing that must refuse, or a client
     * that ignores the flag writes rows nothing will ever read.
     */
    public function testAWriteAgainstAProviderBackedKeyIsRefusedAndStoresNothing(): void
    {
        ConfigurableOptionsProvider::$options = self::authoredOptions();

        $select = new Select();
        $select->setName(self::KEY_NAME);
        $select->setOptionsProviderClass(ConfigurableOptionsProvider::class);

        try {
            $this->createService($select)->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
                new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
            ]));
            $this->fail('a provider-backed key must not be offered authoring');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->storage->getCalls());
        }
    }

    public function testAWriteAgainstALocaleBackedKeyIsRefusedAndStoresNothing(): void
    {
        $country = new Country();
        $country->setName(self::KEY_NAME);
        $country->setOptions(self::authoredOptions());

        try {
            $this->createService($country)->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
                new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
            ]));
            $this->fail('a locale-backed key must not be offered authoring');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->storage->getCalls());
        }
    }

    /**
     * A label is addressed by its option value, so a value the key does not declare addresses
     * nothing: the row would be read back and exported as an option that cannot be chosen.
     */
    public function testALabelForAnOptionTheKeyDoesNotDeclareIsRefusedAndStoresNothing(): void
    {
        try {
            $this->createService()->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
                new OptionLabelWrite('titanium', self::LANGUAGE_DE, 'Titan'),
            ]));
            $this->fail('an option the key does not declare must not be labelled');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->storage->getCalls());
        }
    }

    /**
     * The body is one unit of work, so the entries before an undeclared one are not written either.
     */
    public function testOneUndeclaredOptionRefusesTheWholeBody(): void
    {
        try {
            $this->createService()->updateOptionLabels(self::KEY_ID, new OptionLabelsUpdate([
                new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE),
                new OptionLabelWrite('titanium', self::LANGUAGE_DE, 'Titan'),
            ]));
            $this->fail('one undeclared option must refuse the whole body');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->storage->getCalls());
        }
    }

    /**
     * Nothing resolved is nothing to check against, so the write is refused rather than taken on
     * trust - the opposite half of the pruner, which deletes nothing when it knows nothing.
     */
    public function testAKeyThatResolvesNoVocabularyIsRefused(): void
    {
        try {
            $this->createService(optionsResolve: false)->updateOptionLabels(
                self::KEY_ID,
                new OptionLabelsUpdate([new OptionLabelWrite(self::STEEL, self::LANGUAGE_DE, self::STEEL_DE)])
            );
            $this->fail('a key resolving no vocabulary must not be labelled');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->storage->getCalls());
        }
    }

    /**
     * Nothing is known about such a key's vocabulary, and refusing is the safe half of not knowing.
     */
    public function testAKeyWhoseDefinitionCannotBeRebuiltIsNotOfferedAuthoring(): void
    {
        $this->assertFalse(
            $this->createService(rebuildable: false)->getOptionLabels(self::KEY_ID)->getAuthorsOwnOptions()
        );
    }

    /**
     * @param OptionLabelDetail[] $optionLabels
     *
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private static function rowsOf(array $optionLabels): array
    {
        return array_map(
            static fn (OptionLabelDetail $detail): array => [
                $detail->getOptionValue(),
                $detail->getLanguage(),
                $detail->getLabel(),
            ],
            $optionLabels
        );
    }

    /**
     * @return array<int, array<string, string>>
     */
    private static function authoredOptions(): array
    {
        return [
            ['key' => self::STEEL_EN, 'value' => self::STEEL],
            ['key' => 'Analogue', 'value' => self::ANALOGUE],
        ];
    }

    private static function authoredSelect(): Select
    {
        $select = new Select();
        $select->setName(self::KEY_NAME);
        $select->setOptions(self::authoredOptions());

        return $select;
    }

    /**
     * @param Data|null $definition the definition the key's stored blob rebuilds into, null for a
     *                              blob that rebuilds into nothing
     */
    private function createService(
        ?Data $definition = null,
        bool $keyExists = true,
        string $type = self::SELECT,
        bool $rebuildable = true,
        bool $optionsResolve = true
    ): OptionLabelService {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('transactional')
            ->willReturnCallback(static fn (Closure $work): mixed => $work());

        return new OptionLabelService(
            $this->createKeyRepository($keyExists, $type),
            new AuthoredOptionsResolver(
                $this->createServiceResolver($rebuildable ? $definition ?? self::authoredSelect() : null),
                $this->createOptionLabelLocalizer(),
                $this->createKeyOptionsResolver($optionsResolve)
            ),
            $this->storage,
            $connection
        );
    }

    /**
     * @param bool $optionsResolve false for a key that resolves no vocabulary at all, which is not
     *                             the same as one resolving an empty one
     */
    private function createKeyOptionsResolver(bool $optionsResolve): KeyOptionsResolverInterface
    {
        $options = $optionsResolve
            ? array_map(
                static fn (array $option): SelectOption => new SelectOption($option['key'], $option['value']),
                self::authoredOptions()
            )
            : null;

        $resolver = $this->createMock(KeyOptionsResolverInterface::class);
        $resolver->method('getOptions')->willReturn($options);

        return $resolver;
    }

    private function createKeyRepository(bool $keyExists, string $type): KeyRepositoryInterface
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId(self::KEY_ID);
        $keyConfig->setName(self::KEY_NAME);
        $keyConfig->setType($type);
        $keyConfig->setDefinition('{"fieldtype":"' . $type . '","name":"' . self::KEY_NAME . '"}');

        $repository = $this->createMock(KeyRepositoryInterface::class);
        $method = $repository->method('getById');

        if ($keyExists) {
            $method->willReturn($keyConfig);
        } else {
            $method->willThrowException(new NotFoundException('key configuration', self::KEY_ID));
        }

        return $repository;
    }

    private function createServiceResolver(?Data $definition): ServiceResolverInterface
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver
            ->method('getFieldDefinitionFromJson')
            ->willReturn($definition);

        return $serviceResolver;
    }
}
