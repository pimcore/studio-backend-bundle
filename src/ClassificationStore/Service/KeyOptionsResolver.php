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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service;

use JsonException;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinition\Helper\OptionsProviderResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Configuration\KeyUnits;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\OptionLabelFlag;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\OptionsUnavailableReason;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\SelectOptionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\SelectOption;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Multiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\MultiSelectOptionsProviderInterface;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\SelectOptionsProviderInterface;
use Pimcore\Model\DataObject\ClassDefinition\Helper\OptionsProviderResolver;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\Service as ClassificationStoreService;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use function array_key_exists;
use function array_map;
use function array_values;
use function hash;
use function in_array;
use function is_array;
use function json_decode;
use function json_encode;
use function method_exists;

/**
 * @internal
 */
final class KeyOptionsResolver implements KeyOptionsResolverInterface, ResetInterface
{
    private const string PURPOSE = 'fielddefinition';

    /**
     * The stored types that have an option vocabulary at all, which is the boundary the bundle
     * already draws: {@see \Pimcore\Bundle\StudioBackendBundle\DataObject\Service\SelectOptionsService}
     * is typed Select|Multiselect throughout. Read only where the definition could not be rebuilt
     * and there is no instance to ask instead.
     */
    private const array SELECT_LIKE_TYPES = ['select', 'multiselect'];

    /**
     * Deliberately a NON-cryptographic hash: the memo key only has to tell two blobs apart.
     */
    private const string MEMO_HASH = 'xxh128';

    /**
     * What every key already resolved publishes, keyed by the key's id, its type and the hash of
     * its `definition` blob - what the resolution reads and nothing else, so nothing invalidates it.
     *
     * @var array<string, array{
     *     options: SelectOption[]|null,
     *     reason: OptionsUnavailableReason|null,
     *     units: KeyUnits|null
     * }>
     */
    private array $resolved = [];

    public function __construct(
        private readonly ServiceResolverInterface $serviceResolver,
        private readonly OptionsProviderResolverInterface $optionsProviderResolver,
        private readonly SelectOptionHydratorInterface $selectOptionHydrator,
        private readonly OptionLabelLocalizerInterface $optionLabelLocalizer,
    ) {
    }

    /**
     * Drops the memo, so that a long-running worker does not carry every key it has ever seen.
     */
    public function reset(): void
    {
        $this->resolved = [];
    }

    public function getOptions(KeyConfig $keyConfig): ?array
    {
        return $this->resolve($keyConfig)['options'];
    }

    public function getOptionsUnavailableReason(KeyConfig $keyConfig): ?OptionsUnavailableReason
    {
        return $this->resolve($keyConfig)['reason'];
    }

    public function getUnits(KeyConfig $keyConfig): ?KeyUnits
    {
        return $this->resolve($keyConfig)['units'];
    }

    public function getRelationOptions(KeyGroupRelation $relation): ?array
    {
        return $this->resolve($relation)['options'];
    }

    public function getRelationOptionsUnavailableReason(KeyGroupRelation $relation): ?OptionsUnavailableReason
    {
        return $this->resolve($relation)['reason'];
    }

    public function getRelationUnits(KeyGroupRelation $relation): ?KeyUnits
    {
        return $this->resolve($relation)['units'];
    }

    /**
     * @return array{options: SelectOption[]|null, reason: OptionsUnavailableReason|null, units: KeyUnits|null}
     */
    private function resolve(KeyConfig|KeyGroupRelation $subject): array
    {
        // an assignment is told apart from its key by its override, which is part of what it resolves from
        $override = $subject instanceof KeyGroupRelation ? json_encode($subject->getDefinitionOverride()) : '';
        // the key's id too: a stored option label is addressed by it, so one blob is not one answer
        $memoKey = $this->keyIdOf($subject) . "\0" . $subject->getType()
            . "\0" . hash(self::MEMO_HASH, $subject->getDefinition())
            . "\0" . hash(self::MEMO_HASH, (string)$override);
        if (array_key_exists($memoKey, $this->resolved)) {
            return $this->resolved[$memoKey];
        }

        $this->resolved[$memoKey] = $this->resolveDefinition($subject);

        return $this->resolved[$memoKey];
    }

    /**
     * @return array{options: SelectOption[]|null, reason: OptionsUnavailableReason|null, units: KeyUnits|null}
     */
    private function resolveDefinition(KeyConfig|KeyGroupRelation $keyConfig): array
    {
        try {
            $decoded = json_decode($keyConfig->getDefinition(), true, 512, JSON_THROW_ON_ERROR);
            if ($keyConfig instanceof KeyGroupRelation && is_array($decoded)) {
                $decoded = $keyConfig->getEffectiveDefinitionData();
            }
        } catch (JsonException) {
            return $this->publishUnresolved($keyConfig);
        }

        if (!is_array($decoded)) {
            return $this->publishUnresolved($keyConfig);
        }

        // Rebuilt from the blob on every resolution, never the instance core memoises by key id.
        // Core answers null for a blob that decodes to an empty array, which is what the model's
        // own `definition` default ('[]') holds, so this is an ordinary row and not a corrupt one.
        // Core throws for a type it has no data class for, and a key's type is stored as sent, so a
        // legacy or unsupported type is an unresolvable definition and not a failed read.
        try {
            $definition = $this->serviceResolver->getFieldDefinitionFromJson($decoded, $keyConfig->getType());
        } catch (Throwable) {
            return $this->publishUnresolved($keyConfig);
        }

        if ($definition === null) {
            return $this->publishUnresolved($keyConfig);
        }

        // a `multiValue` declares qualifiers and no vocabulary of its own, so the inner type is
        // asked; an `encryptedField` is not unwrapped here, which getValueDefinition() stops on
        $answering = ClassificationStoreService::getValueDefinition($definition) ?? $definition;

        $resolved = $this->publishNothing();
        $resolved['units'] = $this->resolveUnits($answering);

        if ($answering instanceof Select || $answering instanceof Multiselect) {
            // the blob is already the effective one, so these are the labels that survived the subset
            $this->localizeOptionLabels($definition, $keyConfig);

            [$resolved['options'], $resolved['reason']] = $this->resolveOptions(
                $answering,
                $keyConfig instanceof KeyGroupRelation ? $keyConfig : null
            );
        }

        return $resolved;
    }

    /**
     * The stored option labels of the key, applied the way the object editor's layout path applies
     * them - {@see OptionLabelLocalizerInterface::localize()} decides which lists are the key's own
     * authored data, so a provider-backed list and a locale-backed one are left to what fills them.
     */
    private function localizeOptionLabels(Data $definition, KeyConfig|KeyGroupRelation $subject): void
    {
        if ($subject instanceof KeyGroupRelation) {
            $this->optionLabelLocalizer->localize($definition, $subject);

            return;
        }

        $keyId = $subject->getId();

        if ($keyId === null) {
            return;
        }

        // an option is addressed by (key id, value), so a key alone needs an assignment of its id
        $relation = new KeyGroupRelation();
        $relation->setKeyId($keyId);

        $this->optionLabelLocalizer->localize($definition, $relation);
    }

    /**
     * The id of the key this subject resolves for, or null where it has not been loaded with one.
     */
    private function keyIdOf(KeyConfig|KeyGroupRelation $subject): ?int
    {
        return $subject instanceof KeyGroupRelation ? $subject->getKeyId() : $subject->getId();
    }

    /**
     * @return array{0: SelectOption[]|null, 1: OptionsUnavailableReason|null}
     */
    private function resolveOptions(Select|Multiselect $definition, ?KeyGroupRelation $relation): array
    {
        try {
            if ($definition->useConfiguredOptions()) {
                return [$this->mapOptions($definition->getOptions() ?? []), null];
            }

            $isMultiselect = $definition instanceof Multiselect;
            $provider = $this->optionsProviderResolver->resolveProvider(
                $definition->getOptionsProviderClass(),
                $isMultiselect ? OptionsProviderResolver::MODE_MULTISELECT : OptionsProviderResolver::MODE_SELECT
            );

            // Core accepts the still-supported multiselect contract for MODE_MULTISELECT, which
            // SelectOptionsProviderInterface extends but is not the other way round.
            $expected = $isMultiselect
                ? MultiSelectOptionsProviderInterface::class
                : SelectOptionsProviderInterface::class;

            if (!$provider instanceof $expected) {
                return [null, OptionsUnavailableReason::RESOLUTION_FAILED];
            }

            $context = ['object' => null, 'fieldname' => $definition->getName(), 'purpose' => self::PURPOSE];

            if (!$provider->hasStaticOptions($context, $definition)) {
                return [null, OptionsUnavailableReason::PROVIDER_NOT_STATIC];
            }

            $options = $provider->getOptions($context, $definition);

            return [$this->mapOptions($relation?->applyOptionSubset($options) ?? $options), null];
        } catch (Throwable) {
            return [null, OptionsUnavailableReason::RESOLUTION_FAILED];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $options
     *
     * @return SelectOption[]
     */
    private function mapOptions(array $options): array
    {
        // A provider is free to hand back a filtered array, whose keys are no longer sequential.
        // The published member is declared an array on both schemas, so it is re-indexed here or a
        // hole in the provider's list would serialise the member as a JSON object.
        return array_values(
            array_map(
                fn (array $option): SelectOption => $this->hydrateOption($option),
                $options
            )
        );
    }

    /**
     * The flag rides in `additionalAttributes` rather than on {@see SelectOption} itself: that
     * schema is shared with the generic data object select options, which carry no classification
     * store concept, and the authoring UI reads either spelling.
     *
     * It is written only where the localizer looked, so a list it left alone reports nothing rather
     * than reporting every one of its options as untranslated.
     *
     * @param array<string, mixed> $option
     */
    private function hydrateOption(array $option): SelectOption
    {
        $selectOption = $this->selectOptionHydrator->hydrate($option);

        if (array_key_exists(OptionLabelFlag::LABEL_LOCALIZED, $option)) {
            $selectOption->addAdditionalAttribute(
                OptionLabelFlag::LABEL_LOCALIZED,
                $option[OptionLabelFlag::LABEL_LOCALIZED]
            );
        }

        return $selectOption;
    }

    /**
     * Read off the definition's own accessors rather than a list of types: every core definition
     * that holds a unit vocabulary exposes the same two.
     */
    private function resolveUnits(Data $definition): ?KeyUnits
    {
        if (!method_exists($definition, 'getDefaultUnit') || !method_exists($definition, 'getValidUnits')) {
            return null;
        }

        // `getValidUnits()` is typed array and defaults to [], so a definition cannot state an
        // empty permitted set: core's own AbstractQuantityValue::configureOptions() expands an empty
        // list to every unit in the units table. Empty therefore IS "restricts nothing", which is
        // what null means on the published member, and the two cannot be told apart as stored.
        $validUnits = $definition->getValidUnits();

        return new KeyUnits($definition->getDefaultUnit(), $validUnits === [] ? null : $validUnits);
    }

    /**
     * A definition that could not be decoded or rebuilt is not an answer about the key's options.
     * The null pair both schemas document means "this key is not a select or multiselect", so a
     * select-like key would otherwise report its whole vocabulary missing as the neutral state and
     * leave a client that branches on the reason nothing to show.
     *
     * @return array{options: null, reason: OptionsUnavailableReason|null, units: null}
     */
    private function publishUnresolved(KeyConfig|KeyGroupRelation $keyConfig): array
    {
        if (!in_array($keyConfig->getType(), self::SELECT_LIKE_TYPES, true)) {
            return $this->publishNothing();
        }

        return [
            'options' => null,
            'reason' => OptionsUnavailableReason::RESOLUTION_FAILED,
            'units' => null,
        ];
    }

    /**
     * @return array{options: null, reason: null, units: null}
     */
    private function publishNothing(): array
    {
        return ['options' => null, 'reason' => null, 'units' => null];
    }
}
