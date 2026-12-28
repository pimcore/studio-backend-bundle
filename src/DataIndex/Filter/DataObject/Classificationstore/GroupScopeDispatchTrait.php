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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore;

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
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreFilterValue;

/**
 * The one decision every classification store filter shares: whether the key is asked of the group
 * the column is anchored to, or of the groups it is assigned to.
 *
 * A column filter may carry several conditions - a quantity value's value and unit, an RGBA
 * colour's four channels, a date's two bounds - and they are one question. On the anchored group
 * that is implicit, because each query is already confined to that one group and they conjoin
 * there. Spanning the groups it is not: sent as separate filters, each would be ORed across the
 * groups on its own, and a key held in several groups could answer one condition from one group
 * and another from the next. So the group-spanning path takes every condition in a single call
 * and the anchored path keeps issuing one filter per condition, exactly as it always has.
 *
 * The aliases below are the accepted sub-modifiers, which PHP repeats in every signature because
 * it has no type alias of its own.
 *
 * @phpstan-type ValueSubModifier BooleanFilter|IntegerFilter|NumberFilter|NumberRangeFilter|DateFilter|TimeFilter
 * @phpstan-type TextSubModifier FullTextSearch|WildcardSearch|MultiSelectFilter|BooleanMultiSelectFilter
 * @phpstan-type SubModifier ValueSubModifier|TextSubModifier
 *
 * @internal
 */
trait GroupScopeDispatchTrait
{
    /**
     * @param list<SubModifier> $subModifiers every condition of this one column filter
     */
    private function addClassificationStoreFilters(
        DataObjectQueryInterface $query,
        ClassificationStoreFilterValue $filterValue,
        string $columnKey,
        string $group,
        string $keySegment,
        array $subModifiers,
        ?string $locale
    ): void {
        if ($subModifiers === []) {
            return;
        }

        $groupScope = $filterValue->getGroupScope();
        if ($groupScope !== null) {
            $query->classificationStoreKeyFilter($columnKey, $keySegment, $subModifiers, $locale, $groupScope);

            return;
        }

        foreach ($subModifiers as $subModifier) {
            $query->classificationStoreFilter($columnKey, $group, $subModifier, $locale);
        }
    }
}
