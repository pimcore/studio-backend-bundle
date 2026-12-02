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

use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Multiselect;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelationCache;
use Pimcore\Model\DataObject\Classificationstore\OptionLabelResolverInterface;
use function in_array;
use function is_string;

/**
 * The option-label half of the classification store label vocabulary, applied where
 * {@see ProvidedOptionNarrower} applies the option subset - the same definition, the same two call
 * sites, so the editor and the grid's field-filter panel cannot disagree on an option's label.
 *
 * @internal
 */
final readonly class OptionLabelLocalizer implements OptionLabelLocalizerInterface
{
    private const string OPTIONS = 'options';

    private const string LABEL = 'key';

    private const string VALUE = 'value';

    /**
     * Whether a stored label answered for this option, rather than the authored one being shown.
     */
    private const string LOCALIZED = 'labelLocalized';

    public function __construct(
        private OptionLabelResolverInterface $optionLabelResolver,
        private LabelLanguageResolverInterface $labelLanguageResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function localize(Data $definition, KeyGroupRelation $relation): void
    {
        $answering = KeyGroupRelationCache::getAnsweringDefinition($definition);

        if (!$answering instanceof Select && !$answering instanceof Multiselect) {
            return;
        }

        $options = $answering->getOptions();

        if ($options === null || $options === [] || !self::isAuthoredList($answering)) {
            return;
        }

        $language = $this->labelLanguageResolver->getLabelLanguage();
        $keyId = $relation->getKeyId();

        foreach ($options as $index => $option) {
            $value = $option[self::VALUE] ?? null;

            if (!is_string($value)) {
                continue;
            }

            $resolved = $this->optionLabelResolver->resolveLabel($keyId, $value, $language);

            // the authored label is the render-time fallback, so an unanswered option keeps it
            $options[$index][self::LABEL] = $resolved->getValue() ?? $option[self::LABEL] ?? $value;
            $options[$index][self::LOCALIZED] = $resolved->isFromLabelRow();
        }

        $answering->setOptions($options);
    }

    /**
     * {@inheritdoc}
     */
    public function authorsOwnOptions(Data $definition): bool
    {
        $answering = KeyGroupRelationCache::getAnsweringDefinition($definition);

        return ($answering instanceof Select || $answering instanceof Multiselect)
            && self::isAuthoredList($answering);
    }

    /**
     * Whether the list is the key's own authored data, rather than one a provider fills or one a
     * type such as `country`, `language` or `gender` generates from locale data.
     *
     * `resolveBlockedVars()` is core's own answer to that question - it is what keeps a generated
     * list out of an exported definition - and it is the only one that covers all three: those
     * three types configure no options provider, so a provider check alone sweeps them in, and
     * they extend Select and Multiselect, so an instanceof check does too.
     */
    private static function isAuthoredList(Select|Multiselect $definition): bool
    {
        return !in_array(self::OPTIONS, $definition->resolveBlockedVars(), true);
    }
}
