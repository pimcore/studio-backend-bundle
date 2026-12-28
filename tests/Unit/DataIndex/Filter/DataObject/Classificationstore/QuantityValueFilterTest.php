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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\DataObject\Classificationstore;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\NumberFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\NumberRangeFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\WildcardSearch;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore\QuantityValueFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreGroupScope;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ClassificationStoreFilterTestTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ColumnFilterMockTrait;

/**
 * @internal
 */
final class QuantityValueFilterTest extends Unit
{
    use ClassificationStoreFilterTestTrait;
    use ColumnFilterMockTrait;

    public function testIsSettingUsesKeyNameValueField(): void
    {
        $calls = $this->applyQuantityFilter(['setting' => 'is', 'is' => 5, 'unitId' => 'kg']);

        $this->assertCalls($calls);
        $filter = $calls[0]['filter'];
        $this->assertInstanceOf(NumberFilter::class, $filter);
        $this->assertSame(self::KEY_SEGMENT . '.value', $filter->getFieldName());
        $this->assertSame(5, $filter->getSearchTerm());
    }

    public function testLessSettingUsesKeyNameValueField(): void
    {
        $calls = $this->applyQuantityFilter(['setting' => 'less', 'to' => 10, 'unitId' => 'kg']);

        $this->assertCalls($calls);
        $filter = $this->assertRangeFilter($calls[0]['filter']);
        $this->assertNull($filter->getMin());
        $this->assertSame(10, $filter->getMax());
    }

    public function testMoreSettingUsesKeyNameValueField(): void
    {
        $calls = $this->applyQuantityFilter(['setting' => 'more', 'from' => 3, 'unitId' => 'kg']);

        $this->assertCalls($calls);
        $filter = $this->assertRangeFilter($calls[0]['filter']);
        $this->assertSame(3, $filter->getMin());
        $this->assertNull($filter->getMax());
    }

    public function testBetweenSettingUsesKeyNameValueField(): void
    {
        $calls = $this->applyQuantityFilter(['setting' => 'between', 'from' => 3, 'to' => 10, 'unitId' => 'kg']);

        $this->assertCalls($calls);
        $filter = $this->assertRangeFilter($calls[0]['filter']);
        $this->assertSame(3, $filter->getMin());
        $this->assertSame(10, $filter->getMax());
    }

    public function testNumericStringsAreCastToNumbers(): void
    {
        $calls = $this->applyQuantityFilter(
            ['setting' => 'between', 'from' => '3', 'to' => '10.5', 'unitId' => 'kg']
        );

        $filter = $this->assertRangeFilter($calls[0]['filter']);
        $this->assertSame(3, $filter->getMin());
        $this->assertSame(10.5, $filter->getMax());
    }

    public function testNumericStringIsCastForIsSetting(): void
    {
        $calls = $this->applyQuantityFilter(['setting' => 'is', 'is' => '7', 'unitId' => 'kg']);

        $this->assertSame(7, $calls[0]['filter']->getSearchTerm());
    }

    /**
     * The same key, asked of every group it is assigned to. The leaf stays on the sub-modifier:
     * the key node the filter is addressed by is the key itself, never one of its leaves.
     */
    public function testAGroupSpanningFilterAddressesTheKeyWithoutAGroup(): void
    {
        $calls = $this->applyFilter(
            QuantityValueFilter::class,
            ColumnType::CLASSIFICATION_STORE_QUANTITY_VALUE->value,
            ['setting' => 'is', 'is' => 5, 'unitId' => 'kg'],
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertArrayNotHasKey('group', $calls[0]);
        self::assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['keySegment']);
        self::assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);

        [$valueCondition, $unitCondition] = $calls[0]['subModifiers'];
        self::assertInstanceOf(NumberFilter::class, $valueCondition);
        self::assertSame(self::KEY_SEGMENT . '.value', $valueCondition->getFieldName());
        self::assertInstanceOf(WildcardSearch::class, $unitCondition);
        self::assertSame(self::KEY_SEGMENT . '.unitId', $unitCondition->getFieldName());
    }

    /**
     * The defect this collecting exists for. Sent as two group-spanning calls, the value and the
     * unit became two independent nested queries, and a key held in several groups could answer
     * one from each - a length of 467 mm in one group and 10 m in another passing "less than
     * 400 mm" because the number came from the second and the unit from the first.
     *
     * They are one question about one group, so they travel in one call. Which rows that admits
     * is the search index's half; what is asserted here is that it is given the chance to tell.
     */
    public function testTheValueAndTheUnitTravelInOneCallSoNoTwoGroupsCanSplitThem(): void
    {
        $calls = $this->applyFilter(
            QuantityValueFilter::class,
            ColumnType::CLASSIFICATION_STORE_QUANTITY_VALUE->value,
            ['setting' => 'less', 'to' => 400, 'unitId' => 'mm'],
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertCount(2, $calls[0]['subModifiers']);

        [$valueCondition, $unitCondition] = $calls[0]['subModifiers'];
        self::assertInstanceOf(NumberRangeFilter::class, $valueCondition);
        self::assertSame(self::KEY_SEGMENT . '.value', $valueCondition->getField());
        self::assertSame(400, $valueCondition->getMax());
        self::assertInstanceOf(WildcardSearch::class, $unitCondition);
        self::assertSame(self::KEY_SEGMENT . '.unitId', $unitCondition->getFieldName());
        self::assertSame('mm', $unitCondition->getSearchTerm());
        self::assertSame(ClassificationStoreGroupScope::ANY, $calls[0]['groupScope']);
    }

    /**
     * @dataProvider invalidValueProvider
     */
    public function testInvalidValuesThrow(array $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->applyQuantityFilter($value + ['unitId' => 'kg']);
    }

    public static function invalidValueProvider(): array
    {
        return [
            'unknown setting' => [['setting' => 'around', 'is' => 3]],
            'non string setting' => [['setting' => 5]],
            'missing setting' => [['is' => 3]],
            'is missing' => [['setting' => 'is']],
            'is non numeric' => [['setting' => 'is', 'is' => 'abc']],
            'less missing' => [['setting' => 'less']],
            'less non numeric' => [['setting' => 'less', 'to' => 'abc']],
            'more missing' => [['setting' => 'more']],
            'more non numeric' => [['setting' => 'more', 'from' => 'abc']],
            'between missing from' => [['setting' => 'between', 'to' => 10]],
            'between missing to' => [['setting' => 'between', 'from' => 3]],
            'between missing both' => [['setting' => 'between']],
        ];
    }

    private function assertCalls(array $calls): void
    {
        $this->assertCount(2, $calls);
        foreach ($calls as $call) {
            $this->assertSame(self::FIELD_NAME, $call['fieldName']);
            $this->assertSame(self::GROUP_SEGMENT, $call['group']);
            $this->assertSame(self::NON_LOCALIZED_NODE, $call['locale']);
        }

        $unitFilter = $calls[1]['filter'];
        $this->assertInstanceOf(WildcardSearch::class, $unitFilter);
        $this->assertSame(self::KEY_SEGMENT . '.unitId', $unitFilter->getFieldName());
        $this->assertSame('kg', $unitFilter->getSearchTerm());
    }

    private function assertRangeFilter(mixed $filter): NumberRangeFilter
    {
        $this->assertInstanceOf(NumberRangeFilter::class, $filter);
        $this->assertSame(self::KEY_SEGMENT . '.value', $filter->getField());

        return $filter;
    }

    private function applyQuantityFilter(array $value): array
    {
        return $this->applyFilter(
            QuantityValueFilter::class,
            ColumnType::CLASSIFICATION_STORE_QUANTITY_VALUE->value,
            $value
        );
    }
}
