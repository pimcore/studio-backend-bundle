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
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Modifier\FullTextSearch\WildcardSearch;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore\InputQuantityValueFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreGroupScope;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ClassificationStoreFilterTestTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ColumnFilterMockTrait;

/**
 * @internal
 */
final class InputQuantityValueFilterTest extends Unit
{
    use ClassificationStoreFilterTestTrait;
    use ColumnFilterMockTrait;

    public function testValueAndUnitAreFilteredOnTheResolvedKeyName(): void
    {
        $calls = $this->applyInputQuantityValueFilter(['value' => '5', 'unitId' => 'kg']);

        $this->assertCount(2, $calls);
        foreach ($calls as $call) {
            $this->assertSame(self::FIELD_NAME, $call['fieldName']);
            $this->assertSame(self::GROUP_SEGMENT, $call['group']);
            $this->assertSame(self::NON_LOCALIZED_NODE, $call['locale']);
            $this->assertInstanceOf(WildcardSearch::class, $call['filter']);
        }

        $this->assertSame(self::KEY_SEGMENT . '.value', $calls[0]['filter']->getFieldName());
        $this->assertSame('5', $calls[0]['filter']->getSearchTerm());
        $this->assertSame(self::KEY_SEGMENT . '.unitId', $calls[1]['filter']->getFieldName());
        $this->assertSame('kg', $calls[1]['filter']->getSearchTerm());
    }

    /**
     * The same key, asked of every group it is assigned to. The leaf stays on the sub-modifier:
     * the key node the filter is addressed by is the key itself, never one of its leaves.
     */
    public function testTheValueAndTheUnitTravelInOneGroupSpanningCall(): void
    {
        $calls = $this->applyFilter(
            InputQuantityValueFilter::class,
            ColumnType::CLASSIFICATION_STORE_INPUT_QUANTITY_VALUE->value,
            ['value' => '5', 'unitId' => 'kg'],
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertArrayNotHasKey('group', $calls[0]);
        self::assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['keySegment']);
        self::assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        self::assertSame(ClassificationStoreGroupScope::ANY, $calls[0]['groupScope']);
        self::assertCount(2, $calls[0]['subModifiers']);

        [$valueCondition, $unitCondition] = $calls[0]['subModifiers'];
        self::assertInstanceOf(WildcardSearch::class, $valueCondition);
        self::assertSame(self::KEY_SEGMENT . '.value', $valueCondition->getFieldName());
        self::assertInstanceOf(WildcardSearch::class, $unitCondition);
        self::assertSame(self::KEY_SEGMENT . '.unitId', $unitCondition->getFieldName());
    }

    public function testAMissingUnitThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->applyInputQuantityValueFilter(['value' => '5']);
    }

    private function applyInputQuantityValueFilter(array $value): array
    {
        return $this->applyFilter(
            InputQuantityValueFilter::class,
            ColumnType::CLASSIFICATION_STORE_INPUT_QUANTITY_VALUE->value,
            $value
        );
    }
}
