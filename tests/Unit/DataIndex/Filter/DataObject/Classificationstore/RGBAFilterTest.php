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
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\Classificationstore\RGBAFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils\ClassificationStoreGroupScope;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ClassificationStoreFilterTestTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\ColumnFilterMockTrait;

/**
 * @internal
 */
final class RGBAFilterTest extends Unit
{
    use ClassificationStoreFilterTestTrait;
    use ColumnFilterMockTrait;

    public function testOneFilterPerChannelIsBuiltOnTheResolvedKeyName(): void
    {
        $calls = $this->applyRGBAFilter(['r' => 1, 'g' => 2, 'b' => 3, 'a' => 0.5]);

        $this->assertCount(4, $calls);
        $fields = [];
        foreach ($calls as $call) {
            $this->assertSame(self::FIELD_NAME, $call['fieldName']);
            $this->assertSame(self::GROUP_SEGMENT, $call['group']);
            $this->assertSame(self::NON_LOCALIZED_NODE, $call['locale']);
            $this->assertInstanceOf(IntegerFilter::class, $call['filter']);
            $fields[$call['filter']->getFieldName()] = $call['filter']->getSearchTerm();
        }

        $this->assertSame(
            [
                self::KEY_SEGMENT . '.r' => 1,
                self::KEY_SEGMENT . '.g' => 2,
                self::KEY_SEGMENT . '.b' => 3,
                self::KEY_SEGMENT . '.a' => 127,
            ],
            $fields
        );
    }

    /**
     * The same key, asked of every group it is assigned to. The channel stays on the sub-modifier:
     * the key node the filter is addressed by is the key itself, never one of its leaves.
     */
    /**
     * Four channels are four conditions on one colour, so they travel in one call: sent apart,
     * each would be answered by whichever group happened to hold a matching channel.
     */
    public function testAllFourChannelsTravelInOneGroupSpanningCall(): void
    {
        $calls = $this->applyFilter(
            RGBAFilter::class,
            ColumnType::CLASSIFICATION_STORE_RGBA->value,
            ['r' => 1, 'g' => 2, 'b' => 3, 'a' => 0.5],
            groupScope: 'any'
        );

        self::assertCount(1, $calls);
        self::assertArrayNotHasKey('group', $calls[0]);
        self::assertSame(self::FIELD_NAME, $calls[0]['fieldName']);
        self::assertSame(self::KEY_SEGMENT, $calls[0]['keySegment']);
        self::assertSame(self::NON_LOCALIZED_NODE, $calls[0]['locale']);
        self::assertSame(ClassificationStoreGroupScope::ANY, $calls[0]['groupScope']);
        self::assertCount(4, $calls[0]['subModifiers']);

        $channels = [];
        foreach ($calls[0]['subModifiers'] as $subModifier) {
            self::assertInstanceOf(IntegerFilter::class, $subModifier);
            $channels[$subModifier->getFieldName()] = $subModifier->getSearchTerm();
        }

        self::assertSame(
            [
                self::KEY_SEGMENT . '.r' => 1,
                self::KEY_SEGMENT . '.g' => 2,
                self::KEY_SEGMENT . '.b' => 3,
                self::KEY_SEGMENT . '.a' => 127,
            ],
            $channels
        );
    }

    public function testAnIncompleteColourThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->applyRGBAFilter(['r' => 1, 'g' => 2, 'b' => 3]);
    }

    private function applyRGBAFilter(array $value): array
    {
        return $this->applyFilter(RGBAFilter::class, ColumnType::CLASSIFICATION_STORE_RGBA->value, $value);
    }

    public function testEveryChannelOfALocalizedKeyIsFilteredUnderTheColumnLanguage(): void
    {
        $calls = $this->applyFilter(
            RGBAFilter::class,
            ColumnType::CLASSIFICATION_STORE_RGBA->value,
            ['r' => 1, 'g' => 2, 'b' => 3, 'a' => 0.5],
            columnLocale: self::COLUMN_LANGUAGE,
            keyLocalized: true
        );

        $this->assertCount(4, $calls);
        foreach ($calls as $call) {
            $this->assertSame(self::COLUMN_LANGUAGE, $call['locale']);
        }
    }
}
