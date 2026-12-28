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
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\Filter\FieldType\MultiSelectFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore\SelectFilter;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ClassificationStoreFilterTestTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ColumnFilterMockTrait;

/**
 * @internal
 */
final class SelectFilterTest extends Unit
{
    use ClassificationStoreFilterTestTrait;
    use ColumnFilterMockTrait;

    public function testFilterIsBuiltOnTheResolvedKeyName(): void
    {
        $calls = $this->applySelectFilter(['a', 'b']);

        $this->assertCount(1, $calls);
        $this->assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        $this->assertSame(self::GROUP_SEGMENT, $calls[0]['group']);
        $this->assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        $filter = $calls[0]['filter'];
        $this->assertInstanceOf(MultiSelectFilter::class, $filter);
        $this->assertSame(self::KEY_SEGMENT, $filter->getField());
        $this->assertSame(['a', 'b'], $filter->getValues());
    }

    /**
     * The same key, asked of every group it is assigned to: the group segment is gone and the key
     * is addressed by its own segment, which is the one thing a group-less filter still knows.
     */
    public function testAGroupSpanningFilterAddressesTheKeyWithoutAGroup(): void
    {
        $calls = $this->applyFilter(
            SelectFilter::class,
            ColumnType::CLASSIFICATION_STORE_SELECT->value,
            ['a', 'b'],
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertArrayNotHasKey('group', $calls[0]);
        self::assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['keySegment']);
        self::assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        self::assertInstanceOf(MultiSelectFilter::class, $calls[0]['filter']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['filter']->getField());
    }

    public function testNonArrayValueThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->applyFilter(SelectFilter::class, ColumnType::CLASSIFICATION_STORE_SELECT->value, 'a');
    }

    private function applySelectFilter(array $value): array
    {
        return $this->applyFilter(SelectFilter::class, ColumnType::CLASSIFICATION_STORE_SELECT->value, $value);
    }
}
