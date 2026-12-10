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

use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\GroupConfigResolverInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Layout;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;
use function array_column;

/**
 * @internal
 */
final readonly class ActiveGroupTitleEnricher implements ActiveGroupTitleEnricherInterface
{
    // core's own fallback for a field definition whose store was never stored
    private const int DEFAULT_STORE_ID = 1;

    // what core joins a key's description onto its name with, when it fills an empty tooltip
    private const string TOOLTIP_SEPARATOR = ' - ';

    public function __construct(
        private ResolvedLabelProviderInterface $labelResolver,
        private DefinitionCacheResolverInterface $definitionCacheResolver,
        private LabelLanguageResolverInterface $labelLanguageResolver,
        private KeyRelationResolverInterface $keyRelationResolver,
        private KeyGroupLayoutServiceInterface $keyGroupLayoutService,
        private SubGroupLayoutResolverInterface $subGroupLayoutResolver,
        private GroupConfigResolverInterface $groupConfigResolver,
    ) {
    }

    public function enrich(Data|Layout|null $layout): void
    {
        if ($layout instanceof Classificationstore) {
            $this->fillGroups($layout);

            return;
        }

        if (!$layout instanceof Layout && !$layout instanceof Localizedfields) {
            return;
        }

        foreach ($layout->getChildren() as $child) {
            if ($child instanceof Data || $child instanceof Layout) {
                $this->enrich($child);
            }
        }
    }

    /**
     * Post-processes a payload core owns, which carries the group and its keys but nothing the
     * sub groups and the qualified values are rendered from; GroupLayoutPathAgreementTest fails
     * once this says anything the layout endpoint does not say about the same group.
     */
    private function fillGroups(Classificationstore $fieldDefinition): void
    {
        if ($fieldDefinition->activeGroupDefinitions === []) {
            return;
        }

        $language = $this->labelLanguageResolver->getLabelLanguage();
        $storeId = $this->resolveStoreId($fieldDefinition);
        $groupIds = array_column($fieldDefinition->activeGroupDefinitions, 'id');

        // One statement for every group of the field, instead of a relation query per group.
        $relations = $this->keyRelationResolver->getByGroups($groupIds);
        // and one for the labels of all of them, instead of a label query per group
        $this->labelResolver->preload(LabelEntityType::Group, $groupIds, $language);

        foreach ($fieldDefinition->activeGroupDefinitions as $index => $group) {
            /** @var array{name: string, id?: int, keys: array<int|string, array{name: string, id?: int}>} $group */
            $groupRelations = $relations[$group['id'] ?? 0] ?? [];
            $keys = $group['keys'];

            $groupTitle = $this->resolveGroupTitle($group, $language);
            $group['title'] = $groupTitle->getValue() ?? $group['name'];
            $group['titleTranslated'] = $groupTitle->isFromLabelRow();
            // the resolver the layout endpoint answers from, over the relations of the same group
            $group['subGroups'] = $this->subGroupLayoutResolver->resolve($groupRelations, $storeId);

            // One statement for the whole group, instead of a label query per key.
            $this->labelResolver->preload(LabelEntityType::Key, array_column($keys, 'id'), $language);

            foreach ($keys as $keyIndex => $key) {
                $keys[$keyIndex] = $this->fillKey($key, $groupRelations[$key['id'] ?? 0] ?? null, $language);
            }

            $group['keys'] = $keys;
            $fieldDefinition->activeGroupDefinitions[$index] = $group;
        }
    }

    /**
     * The group heading, resolved for the label language the same way the layout endpoint resolves
     * it; the group name where nothing is stored, which is what this payload carried before.
     *
     * The configuration is read through the resolver rather than off the payload, because the
     * chain needs the entity - GroupConfig::getById() is held in the runtime cache, so a group that
     * was already laid out costs no statement.
     *
     * @param array{name: string, id?: int} $group
     */
    private function resolveGroupTitle(array $group, string $language): ResolvedLabel
    {
        if (!isset($group['id'])) {
            return ResolvedLabel::none();
        }

        $groupConfig = $this->groupConfigResolver->getById($group['id']);
        if (!$groupConfig instanceof GroupConfig) {
            return ResolvedLabel::none();
        }

        return $this->labelResolver->resolveTitle($groupConfig, $language);
    }

    /**
     * @param array{name: string, id?: int} $key
     *
     * @return array<string, mixed>
     */
    private function fillKey(array $key, ?KeyGroupRelation $relation, string $language): array
    {
        // one read of the key configuration for the label and the three qualifier members alike
        $keyConfig = $this->resolveKeyConfig($key);
        $qualifiers = $keyConfig instanceof KeyConfig
            ? $this->keyGroupLayoutService->getKeyQualifiers($keyConfig)
            : null;

        // composed the way the layout endpoint composes them, so the two paths agree on the
        // provenance as well as on the strings
        $labels = $this->composeKeyLabels($key, $relation);

        $key['title'] = $labels?->getTitle()->getValue() ?? $this->resolveKeyTitle($key, $keyConfig, $language);
        $key['titleTranslated'] = $labels?->getTitle()->isFromLabelRow() ?? false;
        if ($labels instanceof KeyLabels) {
            // the chain ends on the very column core put here, so this only adds the label rows above it
            $key['description'] = $labels->getDescription()->getValue() ?? '';
        }
        $key['descriptionTranslated'] = $labels?->getDescription()->isFromLabelRow() ?? false;
        $key['tooltipTranslated'] = $labels?->isTooltipTranslated() ?? false;
        // the sub group belongs to the assignment rather than to the key, so it is read off the relation
        $key['subGroup'] = $relation?->getSubGroup();
        $key['variants'] = $qualifiers?->getVariants();
        $key['defaultVariant'] = $qualifiers?->getDefaultVariant();
        $key['defaultVariantLabel'] = $qualifiers?->getDefaultVariantLabel();

        return $key;
    }

    /**
     * The key's labels over the very definition core left in the payload.
     *
     * Core fills an empty tooltip with the technical name and the key's description before this
     * runs, so the composed tooltip has to replace that one for a key carrying a label row. A
     * tooltip the definition itself declares is not core's fallback and is left alone, which is
     * the same rule {@see KeyGroupLayoutServiceInterface::getLayoutDefinition()} applies.
     *
     * @param array{name: string, id?: int, definition?: mixed} $key
     */
    private function composeKeyLabels(array $key, ?KeyGroupRelation $relation): ?KeyLabels
    {
        $definition = $key['definition'] ?? null;
        if (!$relation instanceof KeyGroupRelation || !$definition instanceof Data) {
            return null;
        }

        // an empty one is core's own `?:` rung: a payload that never went through the fallback
        $tooltip = $definition->getTooltip();
        if ($tooltip === null || $tooltip === '' || $tooltip === $this->coreFallbackTooltip($definition, $relation)) {
            $definition->setTooltip(
                $this->keyGroupLayoutService->resolveKeyLabels($relation, $definition)->getTooltip()
                    ?? $definition->getTooltip()
            );
        }

        // read back over the definition as it now stands, so the tooltip flag answers for what ships
        return $this->keyGroupLayoutService->resolveKeyLabels($relation, $definition);
    }

    /**
     * What core fills an empty tooltip with, which is the only tooltip a label row may replace.
     */
    private function coreFallbackTooltip(Data $definition, KeyGroupRelation $relation): string
    {
        $description = $relation->getDescription();

        return $definition->getName()
            . ($description === '' ? '' : self::TOOLTIP_SEPARATOR . $description);
    }

    /**
     * @param array{name: string, id?: int} $key
     */
    private function resolveKeyConfig(array $key): ?KeyConfig
    {
        if (!isset($key['id'])) {
            return null;
        }

        // Reads the cache enrichLayoutDefinition() filled one line earlier in LayoutService;
        // KeyConfig::getById() checks RuntimeCache instead, which that batch never populates.
        $keyConfig = $this->definitionCacheResolver->get($key['id']);

        return $keyConfig instanceof KeyConfig ? $keyConfig : null;
    }

    /**
     * @param array{name: string, id?: int} $key
     */
    private function resolveKeyTitle(array $key, ?KeyConfig $keyConfig, string $language): string
    {
        if (!$keyConfig instanceof KeyConfig) {
            return $key['name'];
        }

        // Falls back to the name only on an unset title, so a resolved '0' survives.
        return $this->labelResolver->getTitle($keyConfig, $language) ?? $key['name'];
    }

    private function resolveStoreId(Classificationstore $fieldDefinition): int
    {
        // getStoreId() reads a typed property that a field definition built in memory leaves unset
        return isset($fieldDefinition->storeId)
            ? $fieldDefinition->getStoreId()
            : self::DEFAULT_STORE_ID;
    }
}
