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
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\DateFilter as GDIDateFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore\DateFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreGroupScope;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ClassificationStoreFilterTestTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ColumnFilterMockTrait;

/**
 * @internal
 */
final class DateFilterTest extends Unit
{
    use ClassificationStoreFilterTestTrait;
    use ColumnFilterMockTrait;

    public function testRangeFilterIsBuiltOnTheResolvedKeyNameAndRoundsToDay(): void
    {
        $calls = $this->applyFilter(
            DateFilter::class,
            ColumnType::CLASSIFICATION_STORE_DATE->value,
            ['from' => '2026-01-01T00:00:00+00:00', 'to' => '2026-01-31T00:00:00+00:00']
        );

        $this->assertCount(1, $calls);
        $this->assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        $this->assertSame(self::GROUP_SEGMENT, $calls[0]['group']);
        $this->assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        $filter = $calls[0]['filter'];
        $this->assertInstanceOf(GDIDateFilter::class, $filter);
        $this->assertSame(self::KEY_SEGMENT, $filter->getField());
        $this->assertTrue($filter->isRoundToDay());
    }

    /**
     * The same key, asked of every group it is assigned to: the group segment is gone and the key
     * is addressed by its own segment, which is the one thing a group-less filter still knows.
     *
     * Every bound is covered because each builds its own query call.
     *
     * @dataProvider groupSpanningBoundProvider
     */
    public function testAGroupSpanningFilterAddressesTheKeyWithoutAGroup(array $value): void
    {
        $calls = $this->applyFilter(
            DateFilter::class,
            ColumnType::CLASSIFICATION_STORE_DATE->value,
            $value,
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertArrayNotHasKey('group', $calls[0]);
        self::assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['keySegment']);
        self::assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        self::assertInstanceOf(GDIDateFilter::class, $calls[0]['filter']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['filter']->getField());
    }

    /**
     * The one shape that builds more than one condition: separate bounds are separate modifiers,
     * and they are one question about one group, so they travel together.
     */
    public function testSeparateBoundsTravelInOneGroupSpanningCall(): void
    {
        $calls = $this->applyFilter(
            DateFilter::class,
            ColumnType::CLASSIFICATION_STORE_DATE->value,
            ['on' => '2026-01-15T00:00:00+00:00', 'to' => '2026-01-31T00:00:00+00:00'],
            groupScope: 'all'
        );

        self::assertCount(1, $calls);
        self::assertCount(2, $calls[0]['subModifiers']);
        self::assertSame(ClassificationStoreGroupScope::ALL, $calls[0]['groupScope']);

        [$onCondition, $toCondition] = $calls[0]['subModifiers'];
        self::assertSame(self::KEY_SEGMENT, $onCondition->getField());
        self::assertNotNull($onCondition->getOnDate());
        self::assertNotNull($toCondition->getEndDate());
    }

    public static function groupSpanningBoundProvider(): array
    {
        return [
            'range' => [['from' => '2026-01-01T00:00:00+00:00', 'to' => '2026-01-31T00:00:00+00:00']],
            'on' => [['on' => '2026-01-01T00:00:00+00:00']],
            'to' => [['to' => '2026-01-31T00:00:00+00:00']],
            'from' => [['from' => '2026-01-01T00:00:00+00:00']],
        ];
    }

    public function testALocalizedKeyIsFilteredUnderTheColumnLanguage(): void
    {
        $calls = $this->applyFilter(
            DateFilter::class,
            ColumnType::CLASSIFICATION_STORE_DATE->value,
            ['on' => '2026-01-01T00:00:00+00:00'],
            columnLocale: self::COLUMN_LANGUAGE,
            keyLocalized: true
        );

        $this->assertCount(1, $calls);
        $this->assertSame(self::COLUMN_LANGUAGE, $calls[0]['locale']);
    }
}
