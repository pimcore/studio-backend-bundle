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
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\Basic\IntegerFilter;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\NumberRangeFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore\NumberFilter;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ClassificationStoreFilterTestTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ColumnFilterMockTrait;

/**
 * @internal
 */
final class NumberFilterTest extends Unit
{
    use ClassificationStoreFilterTestTrait;
    use ColumnFilterMockTrait;

    public function testIsSettingBuildsIntegerFilterOnKeyName(): void
    {
        $calls = $this->applyNumberFilter(['setting' => 'is', 'is' => 5]);

        $this->assertCount(1, $calls);
        $this->assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        $this->assertSame(self::GROUP_SEGMENT, $calls[0]['group']);
        $this->assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        $filter = $calls[0]['filter'];
        $this->assertInstanceOf(IntegerFilter::class, $filter);
        $this->assertSame(self::KEY_SEGMENT, $filter->getFieldName());
        $this->assertSame(5, $filter->getSearchTerm());
    }

    public function testLessSettingBuildsRangeFilterOnKeyName(): void
    {
        $filter = $this->applyAndGetRangeFilter(['setting' => 'less', 'to' => 10]);

        $this->assertNull($filter->getMin());
        $this->assertSame(10, $filter->getMax());
    }

    public function testMoreSettingBuildsRangeFilterOnKeyName(): void
    {
        $filter = $this->applyAndGetRangeFilter(['setting' => 'more', 'from' => 3]);

        $this->assertSame(3, $filter->getMin());
        $this->assertNull($filter->getMax());
    }

    public function testBetweenSettingBuildsRangeFilterOnKeyName(): void
    {
        $filter = $this->applyAndGetRangeFilter(['setting' => 'between', 'from' => 3, 'to' => 10]);

        $this->assertSame(3, $filter->getMin());
        $this->assertSame(10, $filter->getMax());
    }

    public function testNumericStringsAreCastToNumbers(): void
    {
        $filter = $this->applyAndGetRangeFilter(['setting' => 'between', 'from' => '3', 'to' => '10.5']);

        $this->assertSame(3, $filter->getMin());
        $this->assertSame(10.5, $filter->getMax());
    }

    public function testNumericStringIsCastForIsSetting(): void
    {
        $calls = $this->applyNumberFilter(['setting' => 'is', 'is' => '7']);

        $this->assertSame(7, $calls[0]['filter']->getSearchTerm());
    }

    /**
     * The same key, asked of every group it is assigned to: the group segment is gone and the key
     * is addressed by its own segment, which is the one thing a group-less filter still knows.
     *
     * Every setting is covered because each builds its own query call.
     *
     * @dataProvider groupSpanningSettingProvider
     */
    public function testAGroupSpanningFilterAddressesTheKeyWithoutAGroup(
        array $value,
        string $filterClass,
        string $fieldAccessor
    ): void {
        $calls = $this->applyFilter(
            NumberFilter::class,
            ColumnType::CLASSIFICATION_STORE_NUMBER->value,
            $value,
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertArrayNotHasKey('group', $calls[0]);
        self::assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['keySegment']);
        self::assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        self::assertInstanceOf($filterClass, $calls[0]['filter']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['filter']->{$fieldAccessor}());
    }

    public static function groupSpanningSettingProvider(): array
    {
        $range = [NumberRangeFilter::class, 'getField'];

        return [
            'is' => [['setting' => 'is', 'is' => 5], IntegerFilter::class, 'getFieldName'],
            'less' => [['setting' => 'less', 'to' => 10], ...$range],
            'more' => [['setting' => 'more', 'from' => 3], ...$range],
            'between' => [['setting' => 'between', 'from' => 3, 'to' => 10], ...$range],
        ];
    }

    /**
     * @dataProvider invalidValueProvider
     */
    public function testInvalidValuesThrow(array $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->applyNumberFilter($value);
    }

    public static function invalidValueProvider(): array
    {
        return [
            'less non numeric' => [['setting' => 'less', 'to' => 'abc']],
            'less missing' => [['setting' => 'less']],
            'more non numeric' => [['setting' => 'more', 'from' => 'abc']],
            'is non numeric' => [['setting' => 'is', 'is' => 'abc']],
            'between missing to' => [['setting' => 'between', 'from' => 3]],
            'unknown setting' => [['setting' => 'around', 'is' => 3]],
        ];
    }

    private function applyAndGetRangeFilter(array $value): NumberRangeFilter
    {
        $calls = $this->applyNumberFilter($value);

        $this->assertCount(1, $calls);
        $filter = $calls[0]['filter'];
        $this->assertInstanceOf(NumberRangeFilter::class, $filter);
        $this->assertSame(self::KEY_SEGMENT, $filter->getField());

        return $filter;
    }

    private function applyNumberFilter(array $value): array
    {
        return $this->applyFilter(NumberFilter::class, ColumnType::CLASSIFICATION_STORE_NUMBER->value, $value);
    }

    public function testALocalizedKeyIsFilteredUnderTheColumnLanguage(): void
    {
        $calls = $this->applyFilter(
            NumberFilter::class,
            ColumnType::CLASSIFICATION_STORE_NUMBER->value,
            ['setting' => 'is', 'is' => 5],
            columnLocale: self::COLUMN_LANGUAGE,
            keyLocalized: true
        );

        $this->assertSame(self::COLUMN_LANGUAGE, $calls[0]['locale']);
    }

    public function testANonLocalizedKeyIsFilteredUnderTheDefaultNodeDespiteTheColumnLanguage(): void
    {
        $calls = $this->applyFilter(
            NumberFilter::class,
            ColumnType::CLASSIFICATION_STORE_NUMBER->value,
            ['setting' => 'between', 'from' => 3, 'to' => 10],
            columnLocale: self::COLUMN_LANGUAGE
        );

        $this->assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
    }
}
