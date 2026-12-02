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
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinition\Helper\OptionsProviderResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyOptionsResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\OptionsUnavailableReason;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\SelectOptionHydrator;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\SelectOption;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\InputQuantityValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\Multiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\MultiValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\QuantityValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\QuantityValueRange;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\MultiSelectOptionsProviderInterface;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\SelectOptionsProviderInterface;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use stdClass;
use Throwable;
use TypeError;
use function array_keys;
use function array_map;
use function json_encode;

/**
 * The one place a key's option and unit vocabulary are resolved: from the key's own definition, with
 * no data object, and with every way a provider can fail landing on a coded reason instead of
 * leaving the service.
 *
 * @internal
 */
final class KeyOptionsResolverTest extends Unit
{
    use LabelResolverMockTrait;

    private const int KEY_ID = 7;

    private const string PROVIDER = 'StaticProvider';

    private const array OWN_OPTIONS = [['key' => 'B', 'value' => 'b'], ['key' => 'A', 'value' => 'a']];

    private const string STATIC_PROVIDER_DEFINITION = '{"optionsProviderType":"class","optionsProviderClass":"StaticProvider"}';

    /**
     * @var array<string, object|null>
     */
    private array $providers = [];

    private int $serviceCalls = 0;

    private KeyOptionsResolver $resolver;

    public function _before(): void
    {
        $this->providers = [];
        $this->serviceCalls = 0;

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getFieldDefinitionFromJson')->willReturnCallback(
            function (array $definition, string $type): ?Data {
                ++$this->serviceCalls;

                return $this->buildDefinition($definition, $type);
            }
        );

        $providerResolver = $this->createMock(OptionsProviderResolverInterface::class);
        $providerResolver->method('resolveProvider')->willReturnCallback(
            fn (?string $class): ?object => $this->providers[(string) $class] ?? null
        );

        $this->resolver = new KeyOptionsResolver(
            $serviceResolver,
            $providerResolver,
            new SelectOptionHydrator(),
            $this->createOptionLabelLocalizer()
        );
    }

    public function testAnAssignmentNarrowsTheStaticOptionsOfTheKey(): void
    {
        $relation = $this->relation(
            'select',
            (string) json_encode(['options' => self::OWN_OPTIONS]),
            ['options' => [self::OWN_OPTIONS[1]]]
        );

        $this->assertSame([self::OWN_OPTIONS[1]], $this->asArrays($this->resolver->getRelationOptions($relation)));
    }

    public function testAnAssignmentNarrowsTheOptionsOfAProviderReportingStaticOptionsTheSameWay(): void
    {
        $this->providers[self::PROVIDER] = $this->provider(true, self::OWN_OPTIONS);

        $relation = $this->relation('select', self::STATIC_PROVIDER_DEFINITION, ['options' => [self::OWN_OPTIONS[1]]]);

        $this->assertSame([self::OWN_OPTIONS[1]], $this->asArrays($this->resolver->getRelationOptions($relation)));
        $this->assertNull($this->resolver->getRelationOptionsUnavailableReason($relation));
    }

    public function testTheKeyAloneStillPublishesItsWholeVocabularyAfterAnAssignmentNarrowedIt(): void
    {
        $definition = (string) json_encode(['options' => self::OWN_OPTIONS]);

        $this->resolver->getRelationOptions($this->relation('select', $definition, ['options' => [self::OWN_OPTIONS[0]]]));

        $this->assertSame(
            self::OWN_OPTIONS,
            $this->asArrays($this->resolver->getOptions($this->key('select', $definition)))
        );
    }

    /**
     * @dataProvider groupOrderProvider
     *
     * @param array<int, int> $order the indexes of the two assignments, in the order they are read
     */
    public function testTwoAssignmentsOfOneKeyEachPublishTheirOwnOptionsWhicheverIsReadFirst(array $order): void
    {
        $definition = (string) json_encode(['options' => self::OWN_OPTIONS]);
        $relations = [
            $this->relation('select', $definition, ['options' => [self::OWN_OPTIONS[0]]]),
            $this->relation('select', $definition, ['options' => [self::OWN_OPTIONS[1]]]),
        ];

        foreach ($order as $index) {
            $this->assertSame(
                [self::OWN_OPTIONS[$index]],
                $this->asArrays($this->resolver->getRelationOptions($relations[$index]))
            );
        }
    }

    /**
     * @return array<string, array{0: array<int, int>}>
     */
    public static function groupOrderProvider(): array
    {
        return ['group A then group B' => [[0, 1]], 'group B then group A' => [[1, 0]]];
    }

    public function testAnAssignmentPublishesTheUnitsItOverrides(): void
    {
        $relation = $this->relation(
            'quantityValue',
            (string) json_encode(['defaultUnit' => 'm', 'validUnits' => ['m', 'kg']]),
            ['defaultUnit' => 'kg', 'validUnits' => ['kg']]
        );

        $units = $this->resolver->getRelationUnits($relation);

        $this->assertSame('kg', $units?->getDefaultUnit());
        $this->assertSame(['kg'], $units?->getValidUnits());
    }

    public function testAProviderReportingStaticOptionsPublishesThemInItsOwnOrder(): void
    {
        $this->providers[self::PROVIDER] = $this->provider(true, self::OWN_OPTIONS);

        $key = $this->key('select', self::STATIC_PROVIDER_DEFINITION);

        $this->assertSame(self::OWN_OPTIONS, $this->asArrays($this->resolver->getOptions($key)));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
    }

    public function testTheProviderIsAskedWithNoDataObject(): void
    {
        $provider = $this->createMock(SelectOptionsProviderInterface::class);
        $provider->method('hasStaticOptions')->willReturn(true);
        $provider->expects($this->once())->method('getOptions')->with(
            $this->callback(static fn (array $context): bool => $context['object'] === null),
            $this->isInstanceOf(Select::class)
        )->willReturn([]);
        $this->providers[self::PROVIDER] = $provider;

        $this->assertSame([], $this->resolver->getOptions($this->key('select', self::STATIC_PROVIDER_DEFINITION)));
    }

    public function testAMultiselectKeyIsResolvedLikeASelectKey(): void
    {
        $this->providers[self::PROVIDER] = $this->provider(true, self::OWN_OPTIONS);

        $key = $this->key('multiselect', self::STATIC_PROVIDER_DEFINITION);

        $this->assertSame(self::OWN_OPTIONS, $this->asArrays($this->resolver->getOptions($key)));
    }

    public function testAMultiselectKeyAcceptsAProviderImplementingOnlyTheLegacyMultiselectContract(): void
    {
        $provider = $this->createMock(MultiSelectOptionsProviderInterface::class);
        $provider->method('hasStaticOptions')->willReturn(true);
        $provider->method('getOptions')->willReturn(self::OWN_OPTIONS);
        $this->providers[self::PROVIDER] = $provider;

        $key = $this->key('multiselect', self::STATIC_PROVIDER_DEFINITION);

        $this->assertSame(self::OWN_OPTIONS, $this->asArrays($this->resolver->getOptions($key)));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
    }

    public function testASelectKeyStillRejectsAProviderImplementingOnlyTheMultiselectContract(): void
    {
        $this->providers[self::PROVIDER] = $this->createMock(MultiSelectOptionsProviderInterface::class);

        $key = $this->key('select', self::STATIC_PROVIDER_DEFINITION);

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertSame(
            OptionsUnavailableReason::RESOLUTION_FAILED,
            $this->resolver->getOptionsUnavailableReason($key)
        );
    }

    public function testANonStaticProviderPublishesNothingAndIsNeverAskedForOptions(): void
    {
        $provider = $this->createMock(SelectOptionsProviderInterface::class);
        $provider->method('hasStaticOptions')->willReturn(false);
        $provider->expects($this->never())->method('getOptions');
        $this->providers[self::PROVIDER] = $provider;

        $key = $this->key('select', self::STATIC_PROVIDER_DEFINITION);

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertSame(
            OptionsUnavailableReason::PROVIDER_NOT_STATIC,
            $this->resolver->getOptionsUnavailableReason($key)
        );
    }

    /**
     * @dataProvider failingProviderProvider
     */
    public function testAProviderThatCannotBeAskedPublishesResolutionFailed(?object $provider): void
    {
        $this->providers[self::PROVIDER] = $provider;

        $key = $this->key('select', self::STATIC_PROVIDER_DEFINITION);

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertSame(
            OptionsUnavailableReason::RESOLUTION_FAILED,
            $this->resolver->getOptionsUnavailableReason($key)
        );
    }

    /**
     * @return array<string, array{0: ?object}>
     */
    public static function failingProviderProvider(): array
    {
        $deleted = new class() extends AbstractThrowingProvider {
            protected function failure(): Throwable
            {
                return new Exception('Missing select options configuration 7');
            }
        };
        $typeError = new class() extends AbstractThrowingProvider {
            protected function failure(): Throwable
            {
                return new TypeError('wrong argument');
            }
        };

        return [
            'a deleted select options configuration' => [$deleted],
            'a provider raising a TypeError' => [$typeError],
            'a class that is not a select options provider' => [new stdClass()],
            'a class that does not resolve' => [null],
        ];
    }

    public function testAMalformedProviderOptionFailsTheMappingNotTheRow(): void
    {
        $this->providers[self::PROVIDER] = $this->provider(true, [['key' => 'A']]);

        $key = $this->key('select', self::STATIC_PROVIDER_DEFINITION);

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertSame(
            OptionsUnavailableReason::RESOLUTION_FAILED,
            $this->resolver->getOptionsUnavailableReason($key)
        );
    }

    public function testAKeyThatIsNotSelectLikePublishesNothingAndConsultsNoProvider(): void
    {
        $key = $this->key('input', '{"fieldtype":"input"}');

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
        $this->assertNull($this->resolver->getUnits($key));
    }

    public function testAWrapperTypedKeyDoesNotLookInsideItsDelegate(): void
    {
        $this->providers[self::PROVIDER] = $this->createMock(SelectOptionsProviderInterface::class);
        $this->providers[self::PROVIDER]->expects($this->never())->method($this->anything());

        $key = $this->key('encryptedField', self::STATIC_PROVIDER_DEFINITION);

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
    }

    /**
     * A `multiValue` declares the qualifiers a key's values may carry and nothing about the values
     * themselves, so the vocabulary published for one is the inner type's.
     */
    public function testAMultiValueKeyPublishesTheVocabularyOfItsInnerType(): void
    {
        $key = $this->key('multiValue', (string) json_encode(['options' => self::OWN_OPTIONS]));

        $this->assertSame(self::OWN_OPTIONS, $this->asArrays($this->resolver->getOptions($key)));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
    }

    /**
     * The units of a wrapped quantity value are the inner type's for the same reason.
     */
    public function testAMultiValueKeyPublishesTheUnitsOfItsInnerType(): void
    {
        $key = $this->key(
            'multiValue',
            (string) json_encode(['delegateDatatype' => 'quantityValue', 'defaultUnit' => 'kg'])
        );

        $this->assertSame('kg', $this->resolver->getUnits($key)?->getDefaultUnit());
    }

    public function testASelectKeyNamingNoProviderPublishesItsOwnOptionsInTheirOrder(): void
    {
        $key = $this->key('select', (string) json_encode(['options' => self::OWN_OPTIONS]));

        $this->assertSame(self::OWN_OPTIONS, $this->asArrays($this->resolver->getOptions($key)));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
    }

    public function testASelectKeyWithNoStoredOptionsPublishesAnEmptyListAndNoReason(): void
    {
        $key = $this->key('select', '{"fieldtype":"select"}');

        $this->assertSame([], $this->resolver->getOptions($key));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
    }

    /**
     * A provider is free to hand back a filtered list, whose keys are no longer sequential. The
     * member is declared an array on both schemas, so what is published has to be a list: a
     * preserved hole would serialise the member as a JSON object and break a generated client.
     */
    public function testAFilteredProviderListIsPublishedAsAList(): void
    {
        $filtered = [0 => ['key' => 'A', 'value' => 'a'], 2 => ['key' => 'C', 'value' => 'c']];
        $this->providers[self::PROVIDER] = $this->provider(true, $filtered);

        $options = $this->resolver->getOptions($this->key('select', self::STATIC_PROVIDER_DEFINITION));

        $this->assertNotNull($options);
        $this->assertSame([0, 1], array_keys($options));
    }

    /**
     * A select-like key whose definition cannot be decoded or rebuilt has an option vocabulary this
     * read failed to reach. Publishing the null pair instead would say "this key is not a select",
     * which is what a client reads when the reason is null.
     *
     * @dataProvider unresolvableDefinitionProvider
     */
    public function testASelectKeyWhoseDefinitionCannotBeRebuiltPublishesResolutionFailed(
        string $definition
    ): void {
        $key = $this->key('select', $definition);

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertSame(
            OptionsUnavailableReason::RESOLUTION_FAILED,
            $this->resolver->getOptionsUnavailableReason($key)
        );
        $this->assertNull($this->resolver->getUnits($key));
    }

    /**
     * The same definition on a key whose type has no option vocabulary at all is the neutral state
     * and stays the null pair: there is nothing that failed to resolve.
     *
     * @dataProvider unresolvableDefinitionProvider
     */
    public function testTheSameDefinitionOnAKeyThatIsNotSelectLikeStaysTheNullPair(
        string $definition
    ): void {
        $key = $this->key('input', $definition);

        $this->assertNull($this->resolver->getOptions($key));
        $this->assertNull($this->resolver->getOptionsUnavailableReason($key));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unresolvableDefinitionProvider(): array
    {
        return [
            'a definition that is not JSON at all' => [''],
            'a definition that decodes to a scalar' => ['5'],
            'a definition core rebuilds nothing from' => ['[]'],
            'an empty object, which core also rebuilds nothing from' => ['{}'],
        ];
    }

    /**
     * Core throws UnsupportedException for a type it has no data class for, and key updates persist
     * any type string, so the rebuild itself can fail.
     */
    public function testATypeCoreCannotRebuildPublishesTheSameAsAnyUnresolvableDefinition(): void
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getFieldDefinitionFromJson')->willThrowException(new Exception('Unsupported'));
        $resolver = new KeyOptionsResolver(
            $serviceResolver,
            $this->createMock(OptionsProviderResolverInterface::class),
            new SelectOptionHydrator(),
            $this->createOptionLabelLocalizer()
        );

        $legacy = $this->key('legacyType', '{"a":1}');
        $this->assertNull($resolver->getOptions($legacy));
        $this->assertNull($resolver->getOptionsUnavailableReason($legacy));
        $this->assertNull($resolver->getUnits($legacy));

        $select = $this->key('select', '{"a":1}');
        $this->assertNull($resolver->getOptions($select));
        $this->assertSame(OptionsUnavailableReason::RESOLUTION_FAILED, $resolver->getOptionsUnavailableReason($select));
    }

    public function testAQuantityValueKeyPublishesItsUnitsInTheirOrder(): void
    {
        $key = $this->key('quantityValue', '{"defaultUnit":"kg","validUnits":["kg","g","lb"]}');

        $units = $this->resolver->getUnits($key);

        $this->assertSame('kg', $units?->getDefaultUnit());
        $this->assertSame(['kg', 'g', 'lb'], $units?->getValidUnits());
    }

    public function testAQuantityValueKeyRestrictingNothingPublishesNullValidUnits(): void
    {
        $units = $this->resolver->getUnits($this->key('quantityValue', '{"defaultUnit":"kg"}'));

        $this->assertNotNull($units);
        $this->assertNull($units->getValidUnits());
    }

    /**
     * @dataProvider unitCarryingTypeProvider
     */
    public function testTheUnitVocabularyIsReadOffTheDefinitionRatherThanATypeList(string $type): void
    {
        $units = $this->resolver->getUnits($this->key($type, '{"defaultUnit":"m","validUnits":["m","cm"]}'));

        $this->assertSame('m', $units?->getDefaultUnit());
        $this->assertSame(['m', 'cm'], $units?->getValidUnits());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unitCarryingTypeProvider(): array
    {
        return [
            'quantityValueRange' => ['quantityValueRange'],
            'inputQuantityValue' => ['inputQuantityValue'],
        ];
    }

    public function testTheDefinitionIsRebuiltPerBlobAndMemoisedUntilReset(): void
    {
        $this->providers[self::PROVIDER] = $this->provider(true, self::OWN_OPTIONS);
        $first = $this->key('select', self::STATIC_PROVIDER_DEFINITION);
        $second = $this->key('select', self::STATIC_PROVIDER_DEFINITION);

        $this->resolver->getOptions($first);
        $this->resolver->getUnits($first);
        $this->resolver->getOptions($second);
        $this->assertSame(1, $this->serviceCalls);

        $this->resolver->reset();
        $this->resolver->getOptions($first);
        $this->assertSame(2, $this->serviceCalls);
    }

    /**
     * @param array<int, array<string, string>> $options
     */
    private function provider(bool $static, array $options): SelectOptionsProviderInterface
    {
        $provider = $this->createMock(SelectOptionsProviderInterface::class);
        $provider->method('hasStaticOptions')->willReturn($static);
        $provider->method('getOptions')->willReturn($options);

        return $provider;
    }

    /**
     * @param SelectOption[]|null $options
     *
     * @return array<int, array<string, mixed>>
     */
    private function asArrays(?array $options): array
    {
        return array_map(
            static fn (SelectOption $option): array => ['key' => $option->getKey(), 'value' => $option->getValue()],
            $options ?? []
        );
    }

    private function key(string $type, string $definition): KeyConfig
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setName('k');
        $keyConfig->setType($type);
        $keyConfig->setDefinition($definition);

        return $keyConfig;
    }

    /**
     * @param array<string, mixed>|null $override
     */
    private function relation(string $type, string $definition, ?array $override): KeyGroupRelation
    {
        $relation = new KeyGroupRelation();
        $relation->setKeyId(self::KEY_ID);
        $relation->setType($type);
        $relation->setDefinition($definition);
        $relation->setDefinitionOverride($override);

        return $relation;
    }

    /**
     * @param array<string, mixed> $blob
     */
    private function buildDefinition(array $blob, string $type): ?Data
    {
        // Mirrors core: Classificationstore\Service::getFieldDefinitionFromJson() answers null for
        // an empty blob, which is what the model's own `definition` default ('[]') decodes to.
        if ($blob === []) {
            return null;
        }

        $definition = match ($type) {
            'select' => new Select(),
            'multiselect' => new Multiselect(),
            'quantityValue' => new QuantityValue(),
            'quantityValueRange' => new QuantityValueRange(),
            'inputQuantityValue' => new InputQuantityValue(),
            'encryptedField' => new EncryptedField(),
            'multiValue' => new MultiValue(),
            default => new Input(),
        };

        $definition->setName('k');

        if ($definition instanceof Select || $definition instanceof Multiselect) {
            $definition->setOptions($blob['options'] ?? []);
            $definition->setOptionsProviderType($blob['optionsProviderType'] ?? null);
            $definition->setOptionsProviderClass($blob['optionsProviderClass'] ?? null);
        }

        if ($definition instanceof QuantityValue
            || $definition instanceof QuantityValueRange
            || $definition instanceof InputQuantityValue) {
            $definition->setDefaultUnit($blob['defaultUnit'] ?? null);
            $definition->setValidUnits($blob['validUnits'] ?? []);
        }

        if ($definition instanceof EncryptedField) {
            $delegate = new Select();
            $delegate->setOptionsProviderType('class');
            $delegate->setOptionsProviderClass($blob['optionsProviderClass'] ?? null);
            $definition->setDelegate($delegate);
        }

        if ($definition instanceof MultiValue) {
            $delegateType = $blob['delegateDatatype'] ?? 'select';
            $definition->setDelegateDatatype($delegateType);
            $definition->setDelegate($this->buildDefinition($blob, $delegateType));
        }

        return $definition;
    }
}
