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
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\BooleanMultiSelectFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore\BooleanFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreGroupScope;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ClassificationStoreFilterTestTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ColumnFilterMockTrait;

/**
 * @internal
 */
final class BooleanFilterTest extends Unit
{
    use ClassificationStoreFilterTestTrait;
    use ColumnFilterMockTrait;

    public function testFilterIsBuiltOnTheResolvedKeyName(): void
    {
        $calls = $this->applyBooleanFilter([true]);

        $this->assertCount(1, $calls);
        $this->assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        $this->assertSame(self::GROUP_SEGMENT, $calls[0]['group']);
        $this->assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        $filter = $calls[0]['filter'];
        $this->assertInstanceOf(BooleanMultiSelectFilter::class, $filter);
        $this->assertSame(self::KEY_SEGMENT, $filter->getField());
        $this->assertSame([true], $filter->getValues());
    }

    /**
     * The same key, asked of every group it is assigned to: the group segment is gone and the key
     * is addressed by its own segment, which is the one thing a group-less filter still knows.
     */
    public function testAGroupSpanningFilterAddressesTheKeyWithoutAGroup(): void
    {
        $calls = $this->applyFilter(
            BooleanFilter::class,
            ColumnType::CLASSIFICATION_STORE_BOOLEAN->value,
            [true],
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertArrayNotHasKey('group', $calls[0]);
        self::assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['keySegment']);
        self::assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        self::assertInstanceOf(BooleanMultiSelectFilter::class, $calls[0]['filter']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['filter']->getField());
    }

    /**
     * The driving case for the two readings: a key held true in one group and false in another
     * answers "= true" under ANY and must not under ALL. The filter's whole part in that is to
     * carry which reading was asked for; which rows each admits is the search index's half.
     *
     * @dataProvider groupScopeProvider
     */
    public function testTheGroupScopeAskedForReachesTheQuery(
        string $raw,
        ClassificationStoreGroupScope $expected
    ): void {
        $calls = $this->applyFilter(
            BooleanFilter::class,
            ColumnType::CLASSIFICATION_STORE_BOOLEAN->value,
            [true],
            groupScope: $raw
        );

        self::assertCount(1, $calls);
        self::assertSame($expected, $calls[0]['groupScope']);
        self::assertSame([true], $calls[0]['subModifiers'][0]->getValues());
    }

    public static function groupScopeProvider(): array
    {
        return [
            'any' => ['any', ClassificationStoreGroupScope::ANY],
            'all' => ['all', ClassificationStoreGroupScope::ALL],
        ];
    }

    /**
     * No scope at all is the column's own group, which is a different query and carries no scope.
     */
    public function testNoGroupScopeStaysOnTheAnchoredGroup(): void
    {
        $calls = $this->applyBooleanFilter([true]);

        self::assertCount(1, $calls);
        self::assertSame(self::GROUP_SEGMENT, $calls[0]['group']);
        self::assertArrayNotHasKey('groupScope', $calls[0]);
    }

    public function testNonArrayValueThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->applyFilter(BooleanFilter::class, ColumnType::CLASSIFICATION_STORE_BOOLEAN->value, 'true');
    }

    private function applyBooleanFilter(array $value): array
    {
        return $this->applyFilter(BooleanFilter::class, ColumnType::CLASSIFICATION_STORE_BOOLEAN->value, $value);
    }
}
