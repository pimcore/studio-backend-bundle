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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataResolverServiceService;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\Data;
use Pimcore\Model\Asset\MetaData\ClassDefinition\Data\Input;
use Pimcore\Model\UserInterface;
use Pimcore\Normalizer\NormalizerInterface;
use function implode;
use function is_array;

/**
 * Types without a Studio adapter: the core stores scalar values only and silently drops the rest.
 *
 * @internal
 */
final class DataResolverServiceStorableValueTest extends Unit
{
    /**
     * @dataProvider unstorableValues
     *
     * @throws Exception
     */
    public function testRefusesAListOrObjectTheCoreWouldNotStore(?NormalizerInterface $definition, array $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('of metadata "title" cannot be stored');

        $this->denormalize($definition, $value);
    }

    public static function unstorableValues(): array
    {
        return [
            'list' => [new Input(), ['x']],
            'object' => [new Input(), ['x' => 'y']],
            'list for a type without a data definition' => [null, ['x']],
            // e.g. the user data type, whose denormalize() is declared to return an int
            'list the data definition cannot take' => [self::integerDefinition(), ['x']],
        ];
    }

    /**
     * @dataProvider emptyValues
     *
     * @throws Exception
     */
    public function testEmptyValuesClear(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, $this->denormalize(self::integerDefinition(), $value));
    }

    public static function emptyValues(): array
    {
        return [
            'null' => [null, null],
            'empty string' => ['', ''],
            'empty list' => [[], null],
        ];
    }

    /**
     * @dataProvider scalarValues
     *
     * @throws Exception
     */
    public function testScalarValuesAreHandedOnUnchanged(mixed $value): void
    {
        $this->assertSame($value, $this->denormalize(new Input(), $value));
        $this->assertSame($value, $this->denormalize(null, $value));
    }

    public static function scalarValues(): array
    {
        return [['text'], ['0'], [0], [false], [1.5]];
    }

    /**
     * @throws Exception
     */
    public function testKeepsAListTheDataDefinitionTurnsIntoAScalar(): void
    {
        $definition = new class() extends Data {
            public function getDataForResource(mixed $data, array $params = []): mixed
            {
                return is_array($data) ? implode(',', $data) : $data;
            }
        };

        $this->assertSame(['a', 'b'], $this->denormalize($definition, ['a', 'b']));
    }

    /**
     * @throws Exception
     */
    public function testKeepsAnObjectTheDataDefinitionTurnsIntoAScalarOnSet(): void
    {
        $definition = new class() extends Data {
            public function transformSetterData(mixed $data, array $params = []): mixed
            {
                return is_array($data) ? $data['id'] : $data;
            }
        };

        $this->assertSame(['id' => 5], $this->denormalize($definition, ['id' => 5]));
    }

    /**
     * @throws Exception
     */
    public function testRefusesAnObjectTheDataDefinitionTurnsIntoNothingOnSet(): void
    {
        $definition = new class() extends Data {
            public function transformSetterData(mixed $data, array $params = []): mixed
            {
                return null;
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('of metadata "title" cannot be stored');

        $this->denormalize($definition, ['id' => 5]);
    }

    /**
     * @throws Exception
     */
    public function testRefusesAListTheStorageConversionCannotTake(): void
    {
        $definition = new class() extends Data {
            public function getDataForResource(mixed $data, array $params = []): ?int
            {
                return $data;
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('of metadata "title" cannot be stored');

        $this->denormalize($definition, ['x']);
    }

    private static function integerDefinition(): Data
    {
        return new class() extends Data {
            public function denormalize(mixed $value, array $params = []): ?int
            {
                return $value;
            }
        };
    }

    /**
     * @throws Exception
     */
    private function denormalize(?NormalizerInterface $definition, mixed $value): mixed
    {
        $service = new DataResolverServiceService(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['getDenormalizerAdapter' => $definition])
        );

        return $service->denormalizeData(
            ['name' => 'title', 'data' => $value],
            $this->makeEmpty(UserInterface::class),
            'input'
        );
    }
}
