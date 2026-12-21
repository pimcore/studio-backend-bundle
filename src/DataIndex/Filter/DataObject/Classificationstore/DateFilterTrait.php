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

use Carbon\Carbon;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\DateFilter as GDIDateFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DateTimeTrait;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\QueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreFilterValue;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\ColumnFilter;

/**
 * The classification store half of the temporal filters: DateFilter and DateTimeFilter differ only
 * in whether they round to the day, so both read their bounds through here.
 *
 * It sits beside the filters rather than in DateTimeTrait so that the parsing the system filters
 * share stays free of any classification store notion, and the group dispatch stays in this namespace.
 *
 * @internal
 */
trait DateFilterTrait
{
    use GroupScopeDispatchTrait;
    use DateTimeTrait;

    private function applyClassificationStoreDateFilter(
        ColumnFilter $column,
        DataObjectQueryInterface $query,
        string $group,
        string $fieldName,
        string $locale,
        ClassificationStoreFilterValue $filterValue,
        bool $roundToDay
    ): QueryInterface {
        $this->setFilterValue($filterValue->getValue());

        $this->addClassificationStoreFilters(
            $query,
            $filterValue,
            $column->getKeyWithOutLocale(),
            $group,
            $fieldName,
            $this->buildDateConditions($fieldName, $roundToDay),
            $locale
        );

        return $query;
    }

    /**
     * A closed range is one condition; separate bounds are one each, and conjoin.
     *
     * @return list<GDIDateFilter>
     */
    private function buildDateConditions(string $fieldName, bool $roundToDay): array
    {
        if (isset($this->filterValue['from'], $this->filterValue['to'])) {
            return [
                $this->buildDateFilterModifier(
                    $fieldName,
                    $this->getFromAsCarbon(),
                    $this->getToAsCarbon(),
                    null,
                    $roundToDay
                ),
            ];
        }

        $conditions = [];

        if (isset($this->filterValue['on'])) {
            $conditions[] = $this->buildDateFilterModifier(
                $fieldName,
                null,
                null,
                $this->getOnAsCarbon(),
                $roundToDay
            );
        }

        if (isset($this->filterValue['to'])) {
            $conditions[] = $this->buildDateFilterModifier(
                $fieldName,
                null,
                $this->getToAsCarbon(),
                null,
                $roundToDay
            );
        }

        if (isset($this->filterValue['from'])) {
            $conditions[] = $this->buildDateFilterModifier(
                $fieldName,
                $this->getFromAsCarbon(),
                null,
                null,
                $roundToDay
            );
        }

        return $conditions;
    }

    private function buildDateFilterModifier(
        string $field,
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        ?Carbon $onDate = null,
        bool $roundToDay = true
    ): GDIDateFilter {
        return new GDIDateFilter($field, $startDate, $endDate, $onDate, $roundToDay);
    }
}
