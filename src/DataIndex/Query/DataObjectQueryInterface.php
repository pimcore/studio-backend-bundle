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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Query;

use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\BooleanFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\IntegerFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\NumberFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\BooleanMultiSelectFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\DateFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\MultiSelectFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\NumberRangeFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\TimeFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\FullTextSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\WildcardSearch;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreGroupScope;

/**
 * The aliases below are the sub-modifiers a classification store key filter accepts, which PHP
 * has no type alias of its own for; they are split only to keep the lines readable.
 *
 * @phpstan-type ValueSubModifier BooleanFilter|IntegerFilter|NumberFilter|NumberRangeFilter|DateFilter|TimeFilter
 * @phpstan-type TextSubModifier FullTextSearch|WildcardSearch|MultiSelectFilter|BooleanMultiSelectFilter
 * @phpstan-type SubModifier ValueSubModifier|TextSubModifier
 *
 * @internal
 */
interface DataObjectQueryInterface extends QueryInterface
{
    /**
     * @throws Exception
     */
    public function setClassDefinitionName(string $classDefinitionId): self;

    /**
     * @throws Exception
     */
    public function setClassDefinition(string $classDefinitionId): self;

    public function setClassDefinitionIds(array $classDefinitionIds): self;

    public function classificationStoreFilter(
        string $fieldName,
        string $group,
        BooleanFilter|
        DateFilter|
        FullTextSearch|
        IntegerFilter|
        MultiSelectFilter|
        NumberRangeFilter|
        NumberFilter|
        TimeFilter|
        BooleanMultiSelectFilter|
        WildcardSearch $subModifier,
        ?string $locale
    ): self;

    /**
     * The counterpart of {@see self::classificationStoreFilter()} that asks the key of every group
     * it is assigned to. The key is addressed by its index segment, which the caller has already
     * resolved to build the sub-modifier, so no group is named and none is looked up.
     */
    /**
     * Every condition of one column filter, in one call: they are one question about one group,
     * so a group answers the filter by answering all of them and never by one group covering
     * what another missed.
     *
     * @param list<SubModifier> $subModifiers
     */
    public function classificationStoreKeyFilter(
        string $fieldName,
        string $keySegment,
        array $subModifiers,
        ?string $locale = null,
        ClassificationStoreGroupScope $groupScope = ClassificationStoreGroupScope::ANY
    ): self;

    public function excludeVariants(): self;

    /**
     * @param bool $matchMissingForEmptyValue an empty string value also matches objects where the field is missing
     */
    public function filterMultiSelect(
        string $fieldName,
        array $values,
        bool $enablePqlFieldNameResolution = true,
        bool $matchMissingForEmptyValue = false
    ): self;
}
