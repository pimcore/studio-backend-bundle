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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Patcher\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnConfigurationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Patcher\Adapter\CustomMetadataAdapter;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Repository\MetadataRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataResolverServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\UserInterface;

/**
 * Adding a default metadata (title, alt, copyright) the asset does not have yet.
 *
 * @internal
 */
final class CustomMetadataAdapterDefaultEntryTest extends Unit
{
    private ?array $written = null;

    /**
     * @dataProvider unstorableValues
     *
     * @throws Exception
     */
    public function testRefusesAListOrObject(array $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('of metadata "title" cannot be stored');

        $this->addTitle($value);
    }

    public static function unstorableValues(): array
    {
        return [
            'list' => [['x']],
            'object' => [['x' => 'y']],
        ];
    }

    /**
     * @dataProvider storableValues
     *
     * @throws Exception
     */
    public function testStoresScalarAndEmptyValues(mixed $value, mixed $expected): void
    {
        $this->addTitle($value);

        $this->assertSame($expected, $this->written[0]['data']);
    }

    public static function storableValues(): array
    {
        return [
            'text' => ['Car', 'Car'],
            'null' => [null, null],
            'empty string' => ['', ''],
            'empty list' => [[], null],
        ];
    }

    /**
     * @throws Exception
     */
    private function addTitle(mixed $value): void
    {
        $adapter = new CustomMetadataAdapter(
            $this->makeEmpty(ColumnConfigurationServiceInterface::class),
            $this->makeEmpty(DataResolverServiceInterface::class, [
                'prepareData' => fn (array $metadata): array => $this->written = $metadata,
            ]),
            $this->makeEmpty(MetadataRepositoryInterface::class)
        );

        $adapter->patch(
            $this->makeEmpty(Asset::class, ['getMetadata' => []]),
            ['metadata' => [['name' => 'title', 'data' => $value]]],
            $this->makeEmpty(UserInterface::class)
        );
    }
}
