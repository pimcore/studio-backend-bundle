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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Bundle\CustomReport\Hydrator;

use Codeception\Test\Unit;
use Pimcore\Bundle\CustomReportsBundle\Tool\Adapter\CustomReportAdapterInterface;
use Pimcore\Bundle\CustomReportsBundle\Tool\Config;
use Pimcore\Bundle\CustomReportsBundle\Tool\Config\ColumnInformation;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Hydrator\ColumnHydrator;
use Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Service\AdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;

/**
 * @internal
 */
final class ColumnHydratorTest extends Unit
{
    private const COLUMN = [
        'name' => 'id',
        'display' => true,
        'export' => true,
        'order' => true,
        'label' => 'id',
        'action' => '',
        'id' => 'id',
    ];

    public function testAReportWithoutDataSourceDoesNotResolveAnAdapter(): void
    {
        // a report that was just created has no data source yet, so there is no adapter to ask for metadata
        $adapterService = $this->createMock(AdapterServiceInterface::class);
        $adapterService->expects($this->never())->method('getAdapter');

        $columns = (new ColumnHydrator($adapterService))->getCustomReportColumnConfiguration(
            $this->createReport([self::COLUMN])
        );

        $this->assertCount(1, $columns);
        $this->assertFalse($columns[0]->isDisableOrderBy());
    }

    public function testAColumnOfAReportWhoseAdapterIsNotAvailableIsStillListed(): void
    {
        // e.g. the adapter of the report is disabled in the configuration
        $adapterService = $this->createMock(AdapterServiceInterface::class);
        $adapterService->method('getAdapter')->willThrowException(new NotFoundException('Adapter', 'sql', 'type'));

        $columns = (new ColumnHydrator($adapterService))->getCustomReportColumnConfiguration(
            $this->createReport([self::COLUMN], [['type' => 'sql', 'sql' => 'id', 'from' => 'assets']])
        );

        $this->assertCount(1, $columns);
        $this->assertFalse($columns[0]->isDisableOrderBy());
    }

    public function testTheMetadataOfTheAdapterIsApplied(): void
    {
        $adapter = $this->createMock(CustomReportAdapterInterface::class);
        $adapter->method('getColumnsWithMetadata')->willReturn([
            new ColumnInformation('id', disableOrderBy: true),
        ]);
        $adapterService = $this->createMock(AdapterServiceInterface::class);
        $adapterService->method('getAdapter')->willReturn($adapter);

        $columns = (new ColumnHydrator($adapterService))->getCustomReportColumnConfiguration(
            $this->createReport([self::COLUMN], [['type' => 'sql', 'sql' => 'id', 'from' => 'assets']])
        );

        $this->assertTrue($columns[0]->isDisableOrderBy());
    }

    private function createReport(array $columnConfiguration, array $dataSourceConfig = []): Config
    {
        $config = new Config();
        $config->setName('report');
        $config->setColumnConfiguration($columnConfiguration);
        $config->setDataSourceConfig($dataSourceConfig);

        return $config;
    }
}
