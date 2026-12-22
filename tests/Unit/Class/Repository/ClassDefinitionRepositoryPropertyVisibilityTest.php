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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Repository;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepository;
use ReflectionClass;

/**
 * @internal
 */
final class ClassDefinitionRepositoryPropertyVisibilityTest extends Unit
{
    /**
     * `propertyVisibility.grid.<key>` and `propertyVisibility.search.<key>` values become the
     * grid and search visibility of <key>, matched case-insensitively; other values are ignored.
     */
    public function testPropertyVisibilityIsSplitIntoGridAndSearch(): void
    {
        $this->assertSame(
            [
                'grid' => ['id' => true, 'key' => false],
                'search' => ['path' => true, 'modificationDate' => false],
            ],
            $this->extract([
                'propertyVisibility.grid.id' => 1,
                'PropertyVisibility.Grid.key' => 0,
                'propertyVisibility.search.path' => '1',
                'propertyvisibility.SEARCH.modificationDate' => '',
                'propertyVisibility.other.x' => true,
                'name' => 'car',
            ])
        );
    }

    private function extract(array $values): array
    {
        $class = new ReflectionClass(ClassDefinitionRepository::class);
        $method = $class->getMethod('extractPropertyVisibility');

        return $method->invoke($class->newInstanceWithoutConstructor(), $values);
    }
}
