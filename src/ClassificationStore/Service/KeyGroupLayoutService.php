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

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\MappedParameter\LayoutParameter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\KeyLayout;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\VariantLayout;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField;
use Pimcore\Model\DataObject\ClassDefinition\Data\FieldDefinitionEnrichmentInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\LayoutDefinitionEnrichmentInterface;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelationCache;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;
use Pimcore\Model\DataObject\Concrete;
use Psr\Log\LoggerInterface;
use Throwable;
use function array_map;
use function sprintf;

/**
 * @internal
 */
final readonly class KeyGroupLayoutService implements KeyGroupLayoutServiceInterface
{
    /**
     * What has always separated the two halves of a composed key tooltip.
     */
    private const string TOOLTIP_SEPARATOR = ' - ';

    public function __construct(
        private ServiceResolverInterface $serviceResolver,
        private KeyRelationResolverInterface $keyRelationResolver,
        private ConcreteObjectResolver $concreteObjectResolver,
        private KeyConfigResolverInterface $keyConfigResolver,
        private DefinitionCacheResolverInterface $definitionCacheResolver,
        private ResolvedLabelProviderInterface $labelResolver,
        private LabelLanguageResolverInterface $labelLanguageResolver,
        private KeyLocalizationResolverInterface $keyLocalizationResolver,
        private KeyQualifierResolverInterface $keyQualifierResolver,
        private ProvidedOptionNarrowerInterface $providedOptionNarrower,
        private OptionLabelLocalizerInterface $optionLabelLocalizer,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getLayoutDefinition(
        KeyGroupRelation $keyGroupRelation,
        string $fieldName,
        ?Concrete $object = null,
    ): EncryptedField|Data {
        $definition = $this->serviceResolver->getFieldDefinitionFromJson(
            $keyGroupRelation->getEffectiveDefinitionData(),
            $keyGroupRelation->getType()
        );

        // The two members the object path adds and this one used to leave alone, in core's own order
        // ({@see Classificationstore::enrichLayoutDefinition()}): a key laid out here answered with no
        // tooltip and without the mandatory flag its assignment carries, so an editor that replaced an
        // open layout with this one lost the help marker of every key and could hide a mandatory one
        // as empty.
        $definition->setTooltip(
            $definition->getTooltip() ?: $this->resolveKeyLabels($keyGroupRelation, $definition)->getTooltip()
        );

        if (method_exists($definition, '__wakeup')) {
            $definition->__wakeup();
        }

        $definition->setMandatory($definition->getMandatory() || $keyGroupRelation->isMandatory());

        // it is the type that answers for the VALUE which fills the list, and a `multiValue` wrapper
        // deliberately implements none of the enrichment interfaces, so the wrapper is asked through
        $answering = KeyGroupRelationCache::getAnsweringDefinition($definition);

        if ($answering instanceof LayoutDefinitionEnrichmentInterface && $object) {
            $context['object'] = $object;
            $context['class'] = $object->getClass();
            $context['ownerType'] = 'classificationstore';
            $context['ownerName'] = $fieldName;
            $context['keyId'] = $keyGroupRelation->getKeyId();
            $context['groupId'] = $keyGroupRelation->getGroupId();
            $context['keyDefinition'] = $definition;

            // enriched in place, the way every core implementation does it, so the wrapper carries it
            $answering->enrichLayoutDefinition($object, $context);

            // the provider has just replaced the list wholesale, so the subset is applied to what it handed over
            $this->providedOptionNarrower->narrow($definition, $keyGroupRelation);

            // and the options that survived it are the ones worth a stored label
            $this->optionLabelLocalizer->localize($definition, $keyGroupRelation);
        } elseif ($answering instanceof LayoutDefinitionEnrichmentInterface) {
            // the grid's field-filter panel asks without an object, and the stored blob carries no list
            $this->enrichWithoutObject($definition, $fieldName, $keyGroupRelation);
        }

        return $definition;
    }

    /**
     * Core's object-less entry point, {@see FieldDefinitionEnrichmentInterface::enrichFieldDefinition()},
     * followed by the same subset and the same option labels the object branch applies - so an endpoint
     * called without an object offers the editor the list it offers with one.
     *
     * It is the type that answers for the value which implements it: a wrapper forwards the layout
     * enrichment to its delegate and has no object-less counterpart of its own.
     */
    private function enrichWithoutObject(
        Data $definition,
        string $fieldName,
        KeyGroupRelation $keyGroupRelation,
    ): void {
        $answering = KeyGroupRelationCache::getAnsweringDefinition($definition);

        if ($answering instanceof FieldDefinitionEnrichmentInterface) {
            $context = [
                'ownerType' => 'classificationstore',
                'ownerName' => $fieldName,
                // the purpose the object branch hands the provider, so the two ask the same question
                'purpose' => 'layout',
                'keyId' => $keyGroupRelation->getKeyId(),
                'groupId' => $keyGroupRelation->getGroupId(),
                'keyDefinition' => $definition,
            ];

            try {
                $answering->enrichFieldDefinition($context);
            } catch (Throwable $e) {
                // a provider that cannot answer leaves the list as it stands rather than failing the
                // request; logged because a swallowed Error is a bug, not an unresolvable key
                $this->logger->warning(sprintf(
                    'Classification store key %d could not enrich its options without an object: %s',
                    $keyGroupRelation->getKeyId(),
                    $e->getMessage()
                ));
            }
        }

        $this->providedOptionNarrower->narrow($definition, $keyGroupRelation);
        $this->optionLabelLocalizer->localize($definition, $keyGroupRelation);
    }

    /**
     * @throws Exception
     */
    public function getKeyLayout(
        LayoutParameter $layoutParameter,
        int $keyId,
        int $groupId
    ): KeyLayout {

        $object = null;
        // `!== null`, not truthiness: only an omitted objectId is served without an object in
        // context. An objectId of 0 was supplied and does not resolve, so it is still a 404.
        if ($layoutParameter->getObjectId() !== null) {
            $object = $this->concreteObjectResolver->getById($layoutParameter->getObjectId());

            if (!$object) {
                throw new NotFoundException('Object', $layoutParameter->getObjectId());
            }
        }

        $key = $this->keyRelationResolver->getByGroupAndKey($groupId, $keyId);
        $definition = $this->getLayoutDefinition($key, $layoutParameter->getFieldName(), $object);

        // one walk, so a value and whether a label row supplied it cannot drift apart
        $labels = $this->resolveKeyLabels($key, $definition);
        $title = $labels->getTitle();
        $description = $labels->getDescription();

        return new KeyLayout(
            id: $key->getKeyId(),
            name: $key->getName(),
            description: $description->getValue() ?? '',
            definition: $definition,
            title: $title->getValue(),
            subGroup: $key->getSubGroup(),
            localized: $this->getKeyLocalized($key->getKeyId()),
            variants: $this->getKeyVariants($key->getKeyId()),
            defaultVariant: $this->getKeyDefaultVariant($key->getKeyId()),
            defaultVariantLabel: $this->getKeyDefaultVariantLabel($key->getKeyId()),
            titleTranslated: $title->isFromLabelRow(),
            descriptionTranslated: $description->isFromLabelRow(),
            tooltipTranslated: $labels->isTooltipTranslated(),
        );
    }

    /**
     * {@inheritdoc}
     */
    /**
     * The key's configuration, from the batch the layout has already paid for where there is one.
     *
     * `KeyConfig::getById()` consults the runtime cache, which that batch never fills, so on the
     * object layout path it missed once per key and went to the shared item pool - one statement
     * per key, twice over, since the labels are composed and then read back. The definition cache
     * is the array `enrichLayoutDefinition()` fills for exactly these ids; off that path it is
     * empty and the resolver answers as it always did.
     */
    private function keyConfigFor(int $keyId): ?KeyConfig
    {
        return $this->definitionCacheResolver->get($keyId) ?? $this->keyConfigResolver->getById($keyId);
    }

    public function resolveKeyLabels(
        KeyGroupRelation $keyGroupRelation,
        EncryptedField|Data $definition
    ): KeyLabels {
        $language = $this->labelLanguageResolver->getLabelLanguage();
        // one key configuration read for both halves, so composing costs no lookup of its own
        $keyConfig = $this->keyConfigFor($keyGroupRelation->getKeyId());

        $title = $keyConfig instanceof KeyConfig
            ? $this->labelResolver->resolveTitle($keyConfig, $language)
            : ResolvedLabel::none();
        $description = $this->resolveKeyDescription($keyConfig, $keyGroupRelation, $language);

        // A label row is the only rung written in the requested language, so it is the only one the
        // composition may take: below it the title half stays the technical name this path has
        // always shown, which is what keeps an installation with no label row rendering unchanged.
        $tooltip = $title->isFromLabelRow() ? $title->getValue() : $definition->getName();
        $translated = $title->isFromLabelRow();

        $descriptionValue = $description->getValue();
        if ($descriptionValue !== null && $descriptionValue !== '') {
            $tooltip .= self::TOOLTIP_SEPARATOR . $descriptionValue;
            $translated = $translated && $description->isFromLabelRow();
        }

        return new KeyLabels(
            $title,
            $description,
            $tooltip,
            // a definition that brought its own tooltip keeps it, and that one still wants translating
            $translated && $definition->getTooltip() === $tooltip
        );
    }

    /**
     * {@inheritdoc}
     */
    public function preloadKeyTitles(array $keyIds, string $language): void
    {
        $this->labelResolver->preload(LabelEntityType::Key, $keyIds, $language);
    }

    /**
     * {@inheritdoc}
     */
    public function getKeyTitle(int $keyId, string $language): ?string
    {
        return $this->resolveKeyTitle($keyId, $language)->getValue();
    }

    /**
     * The key's description, which the label chain ends on the very column the assignment carries:
     * `classificationstore_relations` has no description of its own, so
     * {@see KeyGroupRelation::getDescription()} is `classificationstore_keys`.`description` arriving
     * through the join the assignment is read with - the same column
     * {@see ResolvedLabelProviderInterface::resolveDescription()} falls through to. There is nothing to
     * override and nothing to prefer: the resolution only adds the label rows above it.
     *
     * The assignment is still read back below the chain, for the two cases the chain cannot see: a
     * key whose configuration does not load, and an assignment handed a description in memory.
     */
    private function resolveKeyDescription(
        ?KeyConfig $keyConfig,
        KeyGroupRelation $keyGroupRelation,
        string $language
    ): ResolvedLabel {
        $resolved = $keyConfig instanceof KeyConfig
            ? $this->labelResolver->resolveDescription($keyConfig, $language)
            : ResolvedLabel::none();

        if ($resolved->getValue() !== null) {
            return $resolved;
        }

        // the chain ends on the same column the assignment carries, so this rung only answers where
        // the chain had no entity to walk or the assignment was handed one in memory
        $own = $keyGroupRelation->getDescription();

        return $own === '' ? ResolvedLabel::none() : ResolvedLabel::fromOwnColumn($own);
    }

    private function resolveKeyTitle(int $keyId, string $language): ResolvedLabel
    {
        $keyConfig = $this->keyConfigResolver->getById($keyId);

        if (!$keyConfig instanceof KeyConfig) {
            return ResolvedLabel::none();
        }

        return $this->labelResolver->resolveTitle($keyConfig, $language);
    }

    /**
     * {@inheritdoc}
     */
    public function getKeyLocalized(int $keyId): ?bool
    {
        $keyConfig = $this->keyConfigResolver->getById($keyId);

        if (!$keyConfig instanceof KeyConfig) {
            return null;
        }

        return $this->keyLocalizationResolver->getLocalized($keyConfig);
    }

    /**
     * {@inheritdoc}
     */
    public function getKeyQualifiers(KeyConfig $keyConfig): KeyQualifiers
    {
        $defaultVariant = $this->keyQualifierResolver->getDefaultVariant($keyConfig);

        return new KeyQualifiers(
            variants: $this->resolveVariants($keyConfig),
            defaultVariant: $defaultVariant?->isPermitted(),
            defaultVariantLabel: $defaultVariant?->getLabel(),
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getKeyVariants(int $keyId): ?array
    {
        return $this->resolveKeyQualifiers($keyId)?->getVariants();
    }

    /**
     * {@inheritdoc}
     */
    public function getKeyDefaultVariant(int $keyId): ?bool
    {
        return $this->resolveKeyQualifiers($keyId)?->getDefaultVariant();
    }

    /**
     * {@inheritdoc}
     */
    public function getKeyDefaultVariantLabel(int $keyId): ?string
    {
        return $this->resolveKeyQualifiers($keyId)?->getDefaultVariantLabel();
    }

    private function resolveKeyQualifiers(int $keyId): ?KeyQualifiers
    {
        $keyConfig = $this->keyConfigResolver->getById($keyId);

        if (!$keyConfig instanceof KeyConfig) {
            return null;
        }

        return $this->getKeyQualifiers($keyConfig);
    }

    /**
     * @return VariantLayout[]|null
     */
    private function resolveVariants(KeyConfig $keyConfig): ?array
    {
        $variants = $this->keyQualifierResolver->getVariantDeclarations($keyConfig);

        if ($variants === null) {
            return null;
        }

        return array_map(
            static fn (array $variant): VariantLayout => new VariantLayout($variant['name'], $variant['label'] ?? null),
            $variants
        );
    }
}
