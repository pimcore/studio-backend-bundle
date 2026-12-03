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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinition\Helper\OptionsProviderResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyOptionsResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabelLocalizer;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\OptionLabelFlag;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\SelectOptionHydrator;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\SelectOption;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Country;
use Pimcore\Model\DataObject\ClassDefinition\Data\Gender;
use Pimcore\Model\DataObject\ClassDefinition\Data\Languagemultiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\SelectOptionsProviderInterface;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use ReflectionClass;
use function array_key_exists;
use function array_map;
use function json_encode;

/**
 * The option-label flag on the CONFIGURATION path: the store editor's option panel reads the same
 * answer the object editor's layout path already carries, so a key cannot report one label source
 * in the editor and none in the screen the labels are authored on.
 *
 * Which lists carry it is the localizer's gate, asserted here through the resolver: an authored
 * list is rewritten, a provider-backed one and a locale-backed one are left to what fills them.
 *
 * @internal
 */
final class KeyOptionLabelPublicationTest extends Unit
{
    use LabelResolverMockTrait;

    private const int KEY_ID = 7;

    private const int OTHER_KEY_ID = 8;

    private const string SELECT = 'select';

    private const string KEY_NAME = 'rim';

    private const string COUNTRY = 'country';

    private const string GENDER = 'gender';

    private const string LANGUAGE_MULTISELECT = 'languagemultiselect';

    private const string PROVIDER_CLASS = 'StaticProvider';

    private const string PROVIDER_CLASS_MEMBER = 'optionsProviderClass';

    private const string ALLOY = 'alloy';

    private const string STEEL = 'steel';

    private const string ALLOY_LABEL = 'Alloy';

    private const string STEEL_LABEL = 'Steel';

    private const string ALLOY_DE = 'Alufelge';

    /**
     * The authored vocabulary of every key in this test, so that a gate that let the wrong type
     * through would resolve a label that exists rather than silently finding none.
     */
    private const array AUTHORED = [
        ['key' => self::ALLOY_LABEL, 'value' => self::ALLOY],
        ['key' => self::STEEL_LABEL, 'value' => self::STEEL],
    ];

    private const array STORED_LABELS = [
        self::KEY_ID => [self::MOCK_LANGUAGE => [self::ALLOY => self::ALLOY_DE]],
    ];

    /**
     * What {@see self::flagsOf()} reports for an option carrying no flag at all, which is not the
     * same answer as `false`.
     */
    private const string ABSENT = 'absent';

    private InMemoryOptionLabelResolver $labelResolver;

    public function testAnAuthoredSelectIsPublishedInTheLabelLanguage(): void
    {
        $resolver = $this->resolver(fn (): Data => $this->authoredSelect(), self::STORED_LABELS);

        $options = $resolver->getOptions($this->key(self::KEY_ID, self::SELECT));

        $this->assertSame([self::ALLOY_DE, self::STEEL_LABEL], $this->labelsOf($options));
    }

    public function testAnAuthoredSelectReportsWhichOfItsOptionsCarriedAStoredTranslation(): void
    {
        $resolver = $this->resolver(fn (): Data => $this->authoredSelect(), self::STORED_LABELS);

        $options = $resolver->getOptions($this->key(self::KEY_ID, self::SELECT));

        $this->assertSame([true, false], $this->flagsOf($options));
    }

    /**
     * `false` and absent are different answers: absent says the list was never a candidate for a
     * stored label, and a client that cannot tell them apart reports a provider's whole vocabulary
     * as waiting for a translator.
     */
    public function testAnOptionWithNoStoredLabelReportsTheFlagAsFalseRatherThanOmittingIt(): void
    {
        $resolver = $this->resolver(fn (): Data => $this->authoredSelect(), self::STORED_LABELS);

        $options = $resolver->getOptions($this->key(self::KEY_ID, self::SELECT));

        $this->assertNotNull($options);
        $this->assertTrue($options[1]->hasAdditionalAttribute(OptionLabelFlag::LABEL_LOCALIZED));
        $this->assertFalse($options[1]->getAdditionalAttribute(OptionLabelFlag::LABEL_LOCALIZED));
    }

    public function testAnAssignmentPublishesTheFlagTheSameWayTheKeyDoes(): void
    {
        $resolver = $this->resolver(fn (): Data => $this->authoredSelect(), self::STORED_LABELS);

        $options = $resolver->getRelationOptions($this->relation(self::KEY_ID, self::SELECT));

        $this->assertSame([self::ALLOY_DE, self::STEEL_LABEL], $this->labelsOf($options));
        $this->assertSame([true, false], $this->flagsOf($options));
    }

    /**
     * The list belongs to whoever fills it, so nothing is resolved for it and nothing is claimed
     * about it either. The authored key resolved next to it is what makes this a measurement rather
     * than a guard: it has to come out localized while the provider-backed one does not.
     */
    public function testAProviderBackedListIsLeftToItsProviderWhileAnAuthoredOneIsStillLocalized(): void
    {
        $resolver = $this->resolver(
            fn (array $blob): Data => array_key_exists(self::PROVIDER_CLASS_MEMBER, $blob)
                ? $this->providerBackedSelect()
                : $this->authoredSelect(),
            self::STORED_LABELS,
            self::AUTHORED
        );

        $providerBacked = $resolver->getOptions($this->providerBackedKey());

        $this->assertSame([self::ALLOY_LABEL, self::STEEL_LABEL], $this->labelsOf($providerBacked));
        $this->assertSame([self::ABSENT, self::ABSENT], $this->flagsOf($providerBacked));
        $this->assertSame([], $this->labelResolver->calls);

        $authored = $resolver->getOptions($this->key(self::KEY_ID, self::SELECT));

        $this->assertSame([self::ALLOY_DE, self::STEEL_LABEL], $this->labelsOf($authored));
        $this->assertSame([true, false], $this->flagsOf($authored));
    }

    /**
     * A `country`, a `gender` and a `languagemultiselect` extend Select and Multiselect and the
     * first configures no options provider either, so neither an instanceof check nor a provider
     * check keeps them out. Their labels come from locale data and are not ours to translate.
     *
     * The authored key resolved by the same resolver is what makes this a measurement rather than
     * a guard: it has to come out localized while the locale-backed one does not.
     *
     * @dataProvider localeBackedTypeProvider
     */
    public function testALocaleBackedTypeIsNotSweptInWhileAnAuthoredOneStillIs(string $type): void
    {
        $resolver = $this->resolver(
            fn (array $blob, string $asked): Data => $asked === self::SELECT
                ? $this->authoredSelect()
                : $this->localeBackedDefinition($asked),
            self::STORED_LABELS,
            self::AUTHORED
        );

        $localeBacked = $resolver->getOptions($this->key(self::KEY_ID, $type));

        $this->assertSame([self::ALLOY_LABEL, self::STEEL_LABEL], $this->labelsOf($localeBacked));
        $this->assertSame([self::ABSENT, self::ABSENT], $this->flagsOf($localeBacked));
        $this->assertSame([], $this->labelResolver->calls);

        $authored = $resolver->getOptions($this->key(self::KEY_ID, self::SELECT));

        $this->assertSame([self::ALLOY_DE, self::STEEL_LABEL], $this->labelsOf($authored));
        $this->assertSame([true, false], $this->flagsOf($authored));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function localeBackedTypeProvider(): array
    {
        return [
            self::COUNTRY => [self::COUNTRY],
            self::GENDER => [self::GENDER],
            self::LANGUAGE_MULTISELECT => [self::LANGUAGE_MULTISELECT],
        ];
    }

    /**
     * An option's stored label is addressed by key id, so the resolution of one key is not an
     * answer about another that happens to have been authored with the same vocabulary.
     */
    public function testTwoKeysSharingADefinitionBlobDoNotShareTheirLabels(): void
    {
        $resolver = $this->resolver(fn (): Data => $this->authoredSelect(), self::STORED_LABELS);

        $resolver->getOptions($this->key(self::KEY_ID, self::SELECT));
        $options = $resolver->getOptions($this->key(self::OTHER_KEY_ID, self::SELECT));

        $this->assertSame([self::ALLOY_LABEL, self::STEEL_LABEL], $this->labelsOf($options));
        $this->assertSame([false, false], $this->flagsOf($options));
    }

    /**
     * The object editor writes the flag as a member of the option itself and this path publishes it
     * as an additional attribute. One name, or a client reads an answer on one surface and nothing
     * on the other.
     */
    public function testTheFlagIsSpeltTheWayTheObjectEditorPathSpellsIt(): void
    {
        $constants = (new ReflectionClass(OptionLabelLocalizer::class))->getConstants();

        $this->assertContains(OptionLabelFlag::LABEL_LOCALIZED, $constants);
    }

    /**
     * @param callable(array<string, mixed>, string): ?Data $definitionFactory answers the
     *        definition the key's stored blob stands for
     * @param array<int, array<string, array<string, string>>> $optionLabels key id => language =>
     *        option value => stored label
     * @param array<int, array<string, mixed>>|null $providerOptions what a resolvable provider
     *        reports, null for an installation where none resolves
     */
    private function resolver(
        callable $definitionFactory,
        array $optionLabels = [],
        ?array $providerOptions = null
    ): KeyOptionsResolver {
        $this->labelResolver = new InMemoryOptionLabelResolver($optionLabels);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver
            ->method('getFieldDefinitionFromJson')
            ->willReturnCallback(
                static fn (array $blob, string $type): ?Data => $definitionFactory($blob, $type)
            );

        $providerResolver = $this->createMock(OptionsProviderResolverInterface::class);
        $providerResolver
            ->method('resolveProvider')
            ->willReturn($providerOptions === null ? null : $this->staticProvider($providerOptions));

        return new KeyOptionsResolver(
            $serviceResolver,
            $providerResolver,
            new SelectOptionHydrator(),
            new OptionLabelLocalizer(
                $this->labelResolver,
                $this->createLabelLanguageResolver(self::MOCK_LANGUAGE, self::MOCK_DEFAULT_LANGUAGE)
            )
        );
    }

    /**
     * @param array<int, array<string, mixed>> $options
     */
    private function staticProvider(array $options): SelectOptionsProviderInterface
    {
        $provider = $this->createMock(SelectOptionsProviderInterface::class);
        $provider->method('hasStaticOptions')->willReturn(true);
        $provider->method('getOptions')->willReturn($options);

        return $provider;
    }

    private function authoredSelect(): Select
    {
        $select = new Select();
        $select->setName(self::KEY_NAME);
        $select->setOptions(self::AUTHORED);

        return $select;
    }

    private function providerBackedSelect(): Select
    {
        $select = new Select();
        $select->setName(self::KEY_NAME);
        $select->setOptionsProviderType('class');
        $select->setOptionsProviderClass(self::PROVIDER_CLASS);

        return $select;
    }

    /**
     * The generated list is stood in for by the authored one: what is asserted is the gate, and a
     * list whose values have no stored label could not tell a wrong gate from a right one.
     */
    private function localeBackedDefinition(string $type): Data
    {
        $definition = match ($type) {
            self::COUNTRY => new Country(),
            self::GENDER => new Gender(),
            default => new Languagemultiselect(),
        };

        $definition->setName(self::KEY_NAME);
        $definition->setOptions(self::AUTHORED);

        return $definition;
    }

    private function key(int $keyId, string $type): KeyConfig
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId($keyId);
        $keyConfig->setName(self::KEY_NAME);
        $keyConfig->setType($type);
        $keyConfig->setDefinition($this->definitionBlob($type));

        return $keyConfig;
    }

    private function relation(int $keyId, string $type): KeyGroupRelation
    {
        $relation = new KeyGroupRelation();
        $relation->setKeyId($keyId);
        $relation->setGroupId(1);
        $relation->setType($type);
        $relation->setDefinition($this->definitionBlob($type));

        return $relation;
    }

    /**
     * A key whose stored blob names an options provider, which is how the configuration path tells
     * a provider-backed select from an authored one: both are stored under the type `select`.
     */
    private function providerBackedKey(): KeyConfig
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId(self::KEY_ID);
        $keyConfig->setName(self::KEY_NAME);
        $keyConfig->setType(self::SELECT);
        $keyConfig->setDefinition((string) json_encode([
            'fieldtype' => self::SELECT,
            'optionsProviderType' => 'class',
            self::PROVIDER_CLASS_MEMBER => self::PROVIDER_CLASS,
        ]));

        return $keyConfig;
    }

    private function definitionBlob(string $type): string
    {
        return (string) json_encode(['fieldtype' => $type, 'options' => self::AUTHORED]);
    }

    /**
     * @param SelectOption[]|null $options
     *
     * @return string[] the label each option is published under
     */
    private function labelsOf(?array $options): array
    {
        return array_map(static fn (SelectOption $option): string => $option->getKey(), $options ?? []);
    }

    /**
     * @param SelectOption[]|null $options
     *
     * @return list<mixed> the flag each option carries, self::ABSENT where it carries none
     */
    private function flagsOf(?array $options): array
    {
        return array_map(
            static fn (SelectOption $option): mixed => $option->hasAdditionalAttribute(
                OptionLabelFlag::LABEL_LOCALIZED
            )
                ? $option->getAdditionalAttribute(OptionLabelFlag::LABEL_LOCALIZED)
                : self::ABSENT,
            $options ?? []
        );
    }
}
